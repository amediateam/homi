<?php

use App\Enums\Telegram\StartPayloadKind;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\User;
use App\Models\UserAttribution;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\SourceRef;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\FixtureStore;
use App\Services\Sources\Stub\StubListingSource;
use App\Services\Telegram\AttributionRecorder;
use App\Telegram\DeepLinks\StartPayloadParser;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 2 (BR-BOT-096, BR-BOT-098, SEC-REQ-022): one `user_attributions` row per `/start` with a storable
 * payload — an `Unknown` one with its raw value only; none for `/start` alone or a payload refused by the parser. The
 * first touch is the earliest row, the last the latest. At `bot.attribution.max_rows` rows the newest is overwritten.
 * A retry of the same update writes no second row. A listing payload fills the channel and post of the hand-off.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    Bus::fake([RefreshWelcomeCounters::class]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** Posts `/start <payload>` through the test's factory (the job runs on the sync queue). */
function startWith(string $payload): void
{
    $factory = test()->factory;
    $factory->post($factory->command(trim('/start '.$payload)))->assertOk();
}

/** @return array<string, mixed> the stored columns of a row, without its keys and time */
function attributionColumns(UserAttribution $row): array
{
    return array_diff_key($row->getAttributes(), array_flip(['id', 'user_id', 'touched_at']));
}

it('stores one row per storable payload, as parsed', function (string $payload, array $expected): void {
    startWith($payload);

    expect(attributionColumns(UserAttribution::query()->sole()))->toBe(array_replace([
        'kind' => null, 'raw_payload' => $payload, 'source' => null, 'tag' => null, 'seo_lang' => null, 'seo_slice' => null,
        'visit_id' => null, 'listing_number' => null, 'source_channel' => null, 'source_post_id' => null,
    ], $expected));
})->with([
    'web tag visit' => ['s_web_Insta--vabc123def4', ['kind' => 'web', 'source' => 'web', 'tag' => 'insta', 'visit_id' => 'abc123def4']],
    'seo' => ['s_seo_uz_kv_yunusobod-minor', ['kind' => 'seo', 'source' => 'seo', 'seo_lang' => 'uz', 'seo_slice' => 'kv_yunusobod-minor']],
    'friend' => ['s_friend', ['kind' => 'friend', 'source' => 'friend']],
    'another source' => ['s_share', ['kind' => 'source', 'source' => 'share']],
    'app listing' => ['l_51358', ['kind' => 'app_listing', 'listing_number' => 51358]],
    'unknown: the raw value only' => ['hello--vabcdefghij', ['kind' => 'unknown']],
]);

it('stores nothing for /start alone or a payload the parser refuses', function (string $text): void {
    $this->factory->post($this->factory->command($text))->assertOk();

    expect(UserAttribution::query()->count())->toBe(0)
        ->and($this->api->methods())->toContain('sendMessage');
})->with([
    'alone' => ['/start'],
    'too long' => ['/start '.str_repeat('a', 65)],
    'a wrong character' => ['/start s_web_insta!'],
    'a phone number' => ['/start 998901234567'],
]);

it('keeps every touch, the first the earliest and the last the latest', function (): void {
    $this->freezeTime();
    startWith('s_web_first');
    $this->travel(1)->minutes();
    startWith('s_friend');
    $this->travel(1)->minutes();
    startWith('s_web_last');

    $user = User::query()->sole();
    $rows = $user->attributions()->orderBy('touched_at')->orderBy('id')->get();

    expect($rows->pluck('raw_payload')->all())->toBe(['s_web_first', 's_friend', 's_web_last'])
        ->and($rows->first()?->kind)->toBe(StartPayloadKind::Web)
        ->and($rows->first()?->touched_at->lessThan($rows->last()->touched_at))->toBeTrue();
});

it('overwrites the newest row once the user has max_rows, so the first touch stays', function (): void {
    $this->freezeTime();
    config(['bot.attribution.max_rows' => 3]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $first = UserAttribution::factory()->for($user)->create(['raw_payload' => 's_web_first', 'touched_at' => now()->subDays(3)]);
    UserAttribution::factory()->for($user)->create(['raw_payload' => 's_web_middle', 'touched_at' => now()->subDays(2)]);
    $newest = UserAttribution::factory()->for($user)->create(['raw_payload' => 's_web_newest', 'touched_at' => now()->subDays(1)]);

    startWith('s_friend');

    $rows = $user->attributions()->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('raw_payload')->all())->toBe(['s_web_first', 's_web_middle', 's_friend'])
        ->and($rows->first()?->is($first))->toBeTrue()
        ->and($rows->last()?->id)->toBe($newest->id)
        ->and($rows->last()?->kind)->toBe(StartPayloadKind::Friend)
        ->and($rows->last()?->tag)->toBeNull()
        ->and($rows->last()?->touched_at->getTimestamp())->toBe(now()->getTimestamp());
});

it('caps at 100 rows by default', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    UserAttribution::factory()->for($user)->count(100)->create();

    startWith('s_friend');

    expect($user->attributions()->count())->toBe(100)
        ->and($user->attributions()->where('raw_payload', 's_friend')->count())->toBe(1);
});

it('writes no second row when the update is retried', function (): void {
    Queue::fake();
    $this->api->answer('sendMessage', FakeBotApi::error(500, 'Internal Server Error'));
    $update = $this->factory->command('/start s_web--l100001');
    $this->factory->post($update)->assertOk();

    foreach (range(1, 2) as $attempt) {
        try {
            app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);
        } catch (Throwable) {
        }
    }

    expect(UserAttribution::query()->count())->toBe(1)
        ->and(UserAttribution::query()->sole()->source_channel)->toBe('stub_channel_a')
        ->and($this->api->methods())->toContain('sendMessage');
});

it('fills the channel and post once the hand-off resolved the listing, and leaves them empty otherwise', function (string $payload, ?string $channel, ?int $post): void {
    startWith($payload);

    $row = UserAttribution::query()->sole();
    expect($row->listing_number)->toBe((int) substr($payload, strrpos($payload, 'l') + 1))
        ->and($row->source_channel)->toBe($channel)
        ->and($row->source_post_id)->toBe($post);
})->with([
    'active' => ['s_web--l100001', 'stub_channel_a', 4001],
    'merged' => ['s_web--l100016', 'stub_channel_a', 4001],
    'withdrawn' => ['s_web--l100015', null, null],
    'not found' => ['s_web--l999404', null, null],
    'unavailable' => ['s_web--l999503', null, null],
]);

it('records through the recorder once per ledger row', function (): void {
    $user = User::factory()->create();
    $recorder = app(AttributionRecorder::class);
    $payload = StartPayloadParser::parse('s_friend');

    $first = $recorder->record($user, $payload, ledgerRowId: 7);
    $again = $recorder->record($user, $payload, ledgerRowId: 7);
    $other = $recorder->record($user, $payload, ledgerRowId: 8);

    expect($again?->id)->toBe($first?->id)
        ->and($other?->id)->not->toBe($first?->id)
        ->and($user->attributions()->count())->toBe(2)
        ->and($recorder->record($user, StartPayloadParser::parse('s_web!'), ledgerRowId: 9))->toBeNull();
});

/** Answers every preview with the stub's listing 100001 under another source reference. */
function previewWithSource(string $channel, int $post): void
{
    $fake = FakeListingSource::bind();
    $stub = new StubListingSource(app(FixtureStore::class));
    $fake->preview = fn (int $number): ListingSummary => new ListingSummary(...array_replace(
        get_object_vars($stub->preview(100001, SourceContext::system())),
        ['sourceRef' => new SourceRef($channel, $post)],
    ));
}

it('fills only a channel name and a positive post', function (string $channel, int $post, bool $stored): void {
    previewWithSource($channel, $post);

    startWith('s_web--l100001');

    $row = UserAttribution::query()->sole();
    expect([$row->source_channel, $row->source_post_id])->toBe($stored ? [$channel, $post] : [null, null])
        ->and(array_count_values($this->api->methods())['sendMessage'] ?? 0)->toBe(2);
})->with([
    'a channel name' => ['Stub_channel_9', 4001, true],
    '64 characters' => [str_repeat('c', 64), 1, true],
    '65 characters' => [str_repeat('c', 65), 4001, false],
    'a dash' => ['stub-channel', 4001, false],
    'a space' => ['stub channel', 4001, false],
    'empty' => ['', 4001, false],
    'post 0' => ['stub_channel_a', 0, false],
    'a negative post' => ['stub_channel_a', -5, false],
]);

it('still sends the welcome and the hand-off when the attribution cannot be written, and logs the class only', function (): void {
    Schema::drop('user_attributions');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = [$event->level, $event->message, array_diff_key($event->context, ['request_id' => true])];
    });

    startWith('s_web_secret--l100001');

    expect(array_count_values($this->api->methods())['sendMessage'] ?? 0)->toBe(2)
        ->and(array_values(array_filter($logged, fn (array $entry): bool => $entry[1] === 'bot.attribution.write_failed')))
        ->toBe([['warning', 'bot.attribution.write_failed', ['class' => QueryException::class]]])
        ->and(json_encode($logged))->not->toContain('secret');
});
