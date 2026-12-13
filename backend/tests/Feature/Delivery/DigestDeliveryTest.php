<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\RadarMode;
use App\Jobs\Radar\DeliverRadarItems;
use App\Jobs\Telegram\SyncChatCommands;
use App\Models\BotListingMessage;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\RadarSending;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->travelTo(RadarSending::at('18:00:00'));
    $this->bot = RadarSending::bot();
    $this->user = RadarSending::user();
    $this->radar = RadarSending::radar($this->user, RadarMode::Digest);
    RadarSending::settings($this->user, ['digest_hours' => [19]]);
});

it('sends one digest for several radars at 19:00 and files the displayed copies with the same message id', function (): void {
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    RadarSending::plan(RadarSending::radar($this->user, RadarMode::Digest), 100003);
    $this->travelTo(RadarSending::at('18:59:59'));
    RadarSending::deliver($this->user);
    $this->bot->assertNothingSent();

    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(BotListingMessage::query()->pluck('origin')->all())->toBe(array_fill(0, 3, CardOrigin::Digest))
        ->and(BotListingMessage::query()->pluck('message_id')->unique()->values()->all())->toBe([$this->bot->result(0)['message_id']])
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(3);
});

it('settles all 45 claims but shows 30 listings and links to the radar', function (): void {
    $source = FakeListingSource::bind()->withItems(array_fill_keys(range(100001, 100045), []));
    $source->previewsFromItems = true;

    foreach (range(100001, 100045) as $number) {
        RadarSending::plan($this->radar, $number);
    }

    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(45)
        ->and(BotListingMessage::query()->count())->toBe(30);
    $params = $this->bot->calls()[0][1];
    expect($params['text'])->toContain(BotText::get('digest.header', ['n' => 45]), BotText::get('digest.more', ['n' => 15]))
        ->and($params['reply_markup']['inline_keyboard'][6][0]['web_app']['url'])->toContain('radar='.$this->radar->id);
});

it('sends large localized slots in bounded digests on successive runs', function (string $locale): void {
    Queue::fake([SyncChatCommands::class, DeliverRadarItems::class]);
    RadarSending::settings($this->user, ['locale' => $locale, 'currency' => 'UZS', 'quiet_hours' => ['from' => 17, 'to' => 19]]);
    $source = FakeListingSource::bind()->withItems(array_fill_keys(range(100001, 100055), [
        'title' => str_repeat('🏠&', 55),
        'district' => ['code' => 'yunusobod', 'name' => str_repeat('<&', 20)],
        'price' => ['display' => '12 345 678 900 soʻm', 'period' => null, 'alt' => null, 'notes' => [], 'usd' => 600, 'kind' => null],
        'source_ref' => ['channel' => str_repeat('a', 31), 'post_id' => 1],
    ]));
    $source->previewsFromItems = true;
    $other = RadarSending::radar($this->user, RadarMode::Instant);

    foreach (range(100001, 100055) as $number) {
        RadarSending::plan($number % 2 === 0 ? $other : $this->radar, $number);
    }

    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(50);

    $this->travel(1)->seconds();
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage', 'sendMessage']);
    $this->bot->assertNoViolations();
    $params = $this->bot->calls()[0][1];
    $keyboard = $params['reply_markup']['inline_keyboard'];
    expect(Html::length($params['text']))->toBeLessThan(4096)
        ->and(mb_strlen($params['text']))->toBeLessThan(4096)
        ->and($params['text'])->toContain('soʻm', '&lt;', BotText::get('digest.header_morning', ['n' => 50], $locale))
        ->and($this->bot->calls()[1][1]['text'])->toContain(BotText::get('digest.header_morning', ['n' => 5], $locale))
        ->and($keyboard[array_key_last($keyboard)][0]['web_app']['url'])->toBe('https://app.homi.test/')
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(55);
})->with(['ru', 'uz', 'en']);

it('does not change the digest when the second button opens a new card', function (): void {
    $conversation = (new Conversation(api: $this->bot))
        ->planRadarDelivery('digest', [100002, 100001], '18:00:00', ['digest_hours' => [19]]);
    $this->travelTo(RadarSending::at('19:00:00'));
    $conversation->releaseRadarDelivery();

    $conversation->expectNew(null, [['1', '2']], [['bot.digest.header', ['n' => 2]]])->press('2');

    expect($conversation->api()->methods())->toBe(['sendMessage', 'sendPhoto', 'answerCallbackQuery']);
    expect(BotListingMessage::query()->where('origin', 'number')->sole()->listing_number)->toBe(100002);
});

it('sends the group once after a 429 and never retries inside the process', function (): void {
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    $this->bot->answer('sendMessage', FakeBotApi::tooManyRequests(3));
    $this->travelTo(RadarSending::at('19:00:00'));

    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and(RadarOutboxItem::query()->sum('attempts'))->toEqual(0);
    $this->travel(2)->seconds();
    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe(['sendMessage']);
    $this->travel(1)->seconds();
    RadarSending::deliver($this->user);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(2);
    Sleep::assertNeverSlept();
});

it('releases all claims on a digest 403', function (): void {
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    $this->bot->answer('sendMessage', FakeBotApi::blocked());
    $this->travelTo(RadarSending::at('19:00:00'));

    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendMessage'])
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and(RadarOutboxItem::query()->where('fail_reason', 'chat_unreachable')->count())->toBe(2);
});

it('sends nothing for an empty slot or one whose listings all went away', function (): void {
    $source = FakeListingSource::bind()->withItems([100001 => ['status_text' => 'withdrawn']]);
    $source->previewsFromItems = true;
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    $this->travelTo(RadarSending::at('19:00:00'));

    RadarSending::deliver($this->user);
    $this->travel(1)->day();
    RadarSending::deliver($this->user);

    $this->bot->assertNothingSent();
    expect(RadarOutboxItem::query()->where('fail_reason', 'listing_gone')->count())->toBe(2)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('fails missing and withdrawn items in a mixed digest before a deferred send', function (): void {
    $source = FakeListingSource::bind()->withItems([100001 => [], 100002 => ['status_text' => 'withdrawn']]);
    $source->previewsFromItems = true;
    $ready = RadarSending::plan($this->radar, 100001);
    $withdrawn = RadarSending::plan($this->radar, 100002);
    $missing = RadarSending::plan($this->radar, 100003);
    $this->bot->answer('sendMessage', FakeBotApi::tooManyRequests(3));
    $this->travelTo(RadarSending::at('19:00:00'));

    RadarSending::deliver($this->user);

    expect($withdrawn->fresh()->fail_reason)->toBe('listing_gone')
        ->and($missing->fresh()->fail_reason)->toBe('listing_gone')
        ->and($ready->fresh()->attempts)->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);

    $this->travel(3)->seconds();
    RadarSending::deliver($this->user);

    expect($ready->fresh()->sent_at)->not->toBeNull()
        ->and($withdrawn->fresh()->sent_at)->toBeNull()
        ->and($missing->fresh()->sent_at)->toBeNull()
        ->and(RadarDelivery::query()->sole()->listing_number)->toBe(100001)
        ->and($this->bot->calls()[1][1]['text'])->toContain(BotText::get('digest.header', ['n' => 1]));
});

it('expires a stale item while delivering its fresh slot mate', function (): void {
    $stale = RadarSending::plan($this->radar, 100001);
    $fresh = RadarSending::plan($this->radar, 100002);
    $stale->update(['matched_at' => RadarSending::at('19:00:00')->subHours(37)->utc()]);
    $this->travelTo(RadarSending::at('19:00:00'));

    RadarSending::deliver($this->user);

    expect($stale->fresh()->fail_reason)->toBe('expired')
        ->and($fresh->fresh()->sent_at)->not->toBeNull()
        ->and(RadarDelivery::query()->sole()->listing_number)->toBe(100002);
});
