<?php

use App\Jobs\Ads\SendMetaConversion;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\AdClick;
use App\Models\User;
use App\Models\UserAttribution;
use App\Services\Ads\MetaEvent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdFixtures;
use Tests\Support\DatabaseScan;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-63, "Tests" row 2 (DEC-122): `/start go_<code>--c<click>` through the webhook links the click to the user and
 * queues `CompleteRegistration` once; what outlives the click never holds its token.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-24 10:00:00');
    AdFixtures::on();
    Bus::fake([RefreshWelcomeCounters::class]);
    Queue::fake([SendMetaConversion::class]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** Posts `/start <payload>` as the factory's current user; the update is processed on the sync queue. */
function adStart(string $payload): void
{
    $factory = test()->factory;
    $factory->post($factory->command('/start', $payload))->assertOk();
}

/** The state of a click that the start changes. */
function adClickState(AdClick $click): array
{
    $row = $click->fresh();

    return [$row?->user_id, $row?->start_sent_at?->toDateTimeString(), $row?->radar_sent_at?->toDateTimeString()];
}

it('links the click and queues one CompleteRegistration for a user the bot has not seen', function (): void {
    $click = AdClick::factory()->create();

    adStart('go_test_campaign--c'.$click->token);

    expect(adClickState($click))->toBe([User::query()->sole()->id, '2026-12-24 10:00:00', null]);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
    Queue::assertPushedOn('default', SendMetaConversion::class, fn (SendMetaConversion $job): bool => $job->clickId === $click->id && $job->event === MetaEvent::Start && $job->afterCommit === true);
});

it('links the click and queues one CompleteRegistration for a user known from the Mini App', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'created_at' => now()->subMonth()]);
    $click = AdClick::factory()->create();

    adStart('go_test_campaign--c'.$click->token);

    expect(User::query()->count())->toBe(1)
        ->and(adClickState($click))->toBe([$user->id, '2026-12-24 10:00:00', null]);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('answers the ordinary welcome, the same with a click and without', function (): void {
    adStart('go_test_campaign--c'.AdClick::factory()->create()->token);
    $withClick = $this->api->calls();
    $this->factory->fromUser(UpdateFactory::FIRST_USER_ID + 1);
    $from = count($withClick);
    $this->factory->post($this->factory->command('/start'))->assertOk();
    $texts = fn (array $calls): array => array_values(array_filter(array_map(fn (array $call): ?string => $call[0] === 'sendMessage' ? $call[1]['text'] : null, $calls)));

    expect($texts($withClick))->not->toBeEmpty()
        ->and($texts($withClick))->toBe($texts(array_slice($this->api->calls(), $from)));
});

it('stores the attribution as kind `ad` with the campaign only, so no lasting row holds the token', function (): void {
    $click = AdClick::factory()->create();

    adStart('go_test_campaign--c'.$click->token);

    $row = UserAttribution::query()->sole();
    expect($row->only(['raw_payload', 'source', 'tag', 'seo_lang', 'seo_slice', 'visit_id', 'listing_number']))->toBe([
        'raw_payload' => 'go_test_campaign', 'source' => null, 'tag' => null, 'seo_lang' => null, 'seo_slice' => null, 'visit_id' => null, 'listing_number' => null,
    ])
        ->and($row->kind->value)->toBe('ad')
        ->and(DatabaseScan::find([$click->token]))->toBe(["ad_clicks.token = {$click->token}"]);
});

it('stores the campaign of a link without a click and queues nothing', function (): void {
    $click = AdClick::factory()->create();

    adStart('go_test_campaign');

    expect(UserAttribution::query()->sole()->raw_payload)->toBe('go_test_campaign')
        ->and(adClickState($click))->toBe([null, null, null]);
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('links a second click of the same user within seven days without a second event', function (): void {
    $first = AdClick::factory()->create();
    adStart('go_test_campaign--c'.$first->token);
    $this->travel(6)->days();
    $second = AdClick::factory()->create();

    adStart('go_test_campaign--c'.$second->token);

    $user = User::query()->sole();
    expect(adClickState($first))->toBe([$user->id, '2026-12-24 10:00:00', null])
        ->and(adClickState($second))->toBe([$user->id, null, null]);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('counts a new click again once the user\'s earlier clicks are purged', function (): void {
    adStart('go_test_campaign--c'.AdClick::factory()->create()->token);
    $this->travel(8)->days();
    $this->artisan('model:prune', ['--model' => [AdClick::class]])->assertSuccessful();
    $again = AdClick::factory()->create();

    adStart('go_test_campaign--c'.$again->token);

    expect(adClickState($again))->toBe([User::query()->sole()->id, '2027-01-01 10:00:00', null]);
    Queue::assertPushedTimes(SendMetaConversion::class, 2);
});

it('changes nothing on a second start with the same token', function (): void {
    $click = AdClick::factory()->create();
    adStart('go_test_campaign--c'.$click->token);
    $before = adClickState($click);
    $this->travel(5)->minutes();

    adStart('go_test_campaign--c'.$click->token);

    expect(adClickState($click))->toBe($before);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('leaves the click of another user alone', function (): void {
    $owner = User::factory()->telegram()->create();
    $click = AdClick::factory()->started($owner)->create();
    $before = adClickState($click);
    $this->travel(5)->minutes();

    adStart('go_test_campaign--c'.$click->token);

    expect(User::query()->count())->toBe(2)
        ->and(adClickState($click))->toBe($before);
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('takes a click younger than one day only, although the row stays for seven', function (int $seconds, bool $linked): void {
    $click = AdClick::factory()->create(['clicked_at' => now()->subDay()->addSeconds($seconds)]);

    adStart('go_test_campaign--c'.$click->token);

    expect(adClickState($click)[0])->toBe($linked ? User::query()->sole()->id : null);
    Queue::assertPushedTimes(SendMetaConversion::class, $linked ? 1 : 0);
})->with([
    'one second short of a day' => [1, true],
    'a day' => [0, false],
    'over a day' => [-60, false],
]);

it('links within the configured days, never past the retention, and within one day for a value it cannot use', function (array $config, int $days): void {
    config($config);
    $late = AdClick::factory()->create(['clicked_at' => now()->subDays($days)]);
    $inTime = AdClick::factory()->create(['clicked_at' => now()->subDays($days)->addSecond()]);

    adStart('go_test_campaign--c'.$late->token);
    adStart('go_test_campaign--c'.$inTime->token);

    expect(adClickState($late))->toBe([null, null, null])
        ->and(adClickState($inTime)[0])->toBe(User::query()->sole()->id);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
})->with([
    'three days' => [['meta_ads.link_days' => 3], 3],
    'more than the seven days a click is kept' => [['meta_ads.link_days' => 30], 7],
    'more than a shorter retention' => [['meta_ads.link_days' => 5, 'meta_ads.retention_days' => 2], 2],
    'zero' => [['meta_ads.link_days' => 0], 1],
    'negative' => [['meta_ads.link_days' => -1], 1],
    'missing' => [['meta_ads.link_days' => null], 1],
    'text' => [['meta_ads.link_days' => '3'], 1],
]);

it('changes nothing for a token no click has', function (): void {
    $click = AdClick::factory()->create(['token' => str_repeat('a', 16)]);

    adStart('go_test_campaign--c'.str_repeat('b', 16));

    expect(adClickState($click))->toBe([null, null, null])
        ->and(UserAttribution::query()->sole()->raw_payload)->toBe('go_test_campaign');
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('links nothing and queues nothing while Meta ads are off or a key is missing', function (array $config): void {
    $click = AdClick::factory()->create();
    config($config);

    adStart('go_test_campaign--c'.$click->token);

    expect(adClickState($click))->toBe([null, null, null])
        ->and(UserAttribution::query()->sole()->raw_payload)->toBe('go_test_campaign');
    Queue::assertNotPushed(SendMetaConversion::class);
})->with([
    'the switch off' => [['meta_ads.enabled' => false]],
    'no pixel id' => [['meta_ads.pixel_id' => null]],
    'no access token' => [['meta_ads.access_token' => null]],
]);

it('neither stores nor links a payload that holds a click part and does not fit', function (string $before, string $after): void {
    $click = AdClick::factory()->create();

    adStart($before.'--c'.$click->token.$after);

    expect(UserAttribution::query()->count())->toBe(0)
        ->and(adClickState($click))->toBe([null, null, null])
        ->and($this->api->methods())->toContain('sendMessage')
        ->and(DatabaseScan::find([$click->token]))->toBe(["ad_clicks.token = {$click->token}"]);
    Queue::assertNotPushed(SendMetaConversion::class);
})->with([
    'a visit after it' => ['go_test_campaign', '--vabc123def4'],
    'a listing after it' => ['go_test_campaign', '--l100001'],
    'a wrong character in the code' => ['go_test-campaign', ''],
    'a code of 33 characters' => ['go_'.str_repeat('a', 33), ''],
    'no code' => ['go_', ''],
]);

it('takes the click part in lower case only', function (): void {
    $click = AdClick::factory()->create(['token' => 'abcdefgh12345678']);

    adStart('go_test_campaign--cABCDEFGH12345678');

    expect(adClickState($click))->toBe([null, null, null])
        ->and(UserAttribution::query()->count())->toBe(0);
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('links the click of a code with nine digits in a row but stores no attribution', function (): void {
    $click = AdClick::factory()->create();

    adStart('go_90_177_1681_1--c'.$click->token);

    expect(UserAttribution::query()->count())->toBe(0)
        ->and(adClickState($click)[0])->toBe(User::query()->sole()->id);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('still sends the welcome when the click cannot be linked, and queues nothing', function (): void {
    $click = AdClick::factory()->create();
    $failed = AdFixtures::failQueries('update "ad_clicks"');

    adStart('go_test_campaign--c'.$click->token);

    expect($failed())->toBe(1)
        ->and($this->api->methods())->toContain('sendMessage')
        ->and(adClickState($click))->toBe([null, null, null])
        ->and(UserAttribution::query()->sole()->raw_payload)->toBe('go_test_campaign');
    Queue::assertNotPushed(SendMetaConversion::class);
});
