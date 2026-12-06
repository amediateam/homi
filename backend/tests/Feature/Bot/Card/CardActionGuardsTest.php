<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\Personal\ReportReason;
use App\Models\BotListingMessage;
use App\Models\Favorite;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Handlers\Card\CardCopyGate;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 part B, the guards around the card actions:
 *
 * - DEC-127: `rt:1` and `ag:1` count towards the Mini App's daily report cap — the one bucket of the `v1-reports`
 *   limiter, `md5('v1-reports' . 'user:<id>')` — past it a toast and no vote; a withdrawal is free; a retry of a ledger
 *   row is not counted again.
 * - Security F1: a press that would redraw a copy the delivered-card log does not hold for this chat, message and
 *   number is a card open (DEC-126): past the daily cap, the toast `card.daily_limit`, no redraw and no write.
 * - Security F3: a retry of an older ledger row never undoes a newer press of the same operation.
 * - SEC-REQ-027: card presses count towards the router's per-user limits.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    ListingRef::factory()->ofAuthor('phone:'.str_repeat('c', 32))->create(['listing_number' => 100013]);
});

function guardPress(UpdateFactory $factory, int $number, string $op, ?string $value = null, int $messageId = 300): void
{
    $args = $value === null ? [$op] : [$op, $value];
    $factory->post($factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36($number), ...$args), $messageId))->assertOk();
}

/** Runs a press as the update job would for that ledger row; `bot:replies:<row>` is forgotten first, as after a crash. */
function guardRow(User $user, int $number, string $op, string $value, int $row, int $messageId = 300): void
{
    Cache::forget('bot:replies:'.$row);
    $data = (string) CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, $value);
    $payload = CallbackCodec::decode($data);
    expect($payload)->toBeInstanceOf(CallbackPayload::class);
    $ctx = new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, $messageId, $row, 'q-'.$row, IncomingUpdate::fromArray((new UpdateFactory)->callback($data, $messageId), 'homi_test_bot'), app(TelegramBot::class), $row);
    app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));
}

/** The bucket of the Mini App's `v1-reports` limiter for the user, as `ThrottleRequests` names it. */
function reportBucket(User $user): string
{
    return md5('v1-reports'.'user:'.$user->id);
}

function activeVotes(User $user, ReportReason $reason): int
{
    return ListingVote::query()->where('user_id', $user->id)->where('reason', $reason->value)->whereNull('withdrawn_at')->count();
}

function guardAnswers(FakeBotApi $api): array
{
    return array_values(array_map(static fn (array $call): ?string => $call[1]['text'] ?? null, array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'answerCallbackQuery')));
}

function logCopy(User $user, int $number, int $messageId): void
{
    BotListingMessage::factory()->create(['user_id' => $user->id, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => $messageId, 'listing_number' => $number, 'origin' => CardOrigin::Number]);
}

it('counts the bot\'s votes and the app\'s reports in one daily bucket (DEC-127)', function (): void {
    config(['rate_limits.reports.per_day' => 2]);
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);

    $this->postJson('/api/v1/listings/100012/reports', ['reason' => 'rented'])->assertOk();
    guardPress($this->factory, 100001, 'rt', '1');
    guardPress($this->factory, 100013, 'ag', '1', 301);

    expect(activeVotes($this->user, ReportReason::Rented))->toBe(2)
        ->and(activeVotes($this->user, ReportReason::Agent))->toBe(0)
        ->and(guardAnswers($this->api)[1])->toBe(BotText::plain('card.report_limit'))
        ->and(RateLimiter::attempts(reportBucket($this->user)))->toBe(2);
    $this->postJson('/api/v1/listings/100014/reports', ['reason' => 'rented'])->assertTooManyRequests();
});

it('refuses a rented vote past the cap with the toast, no vote and no redraw', function (): void {
    config(['rate_limits.reports.per_day' => 1]);
    RateLimiter::hit(reportBucket($this->user), 86400);

    guardPress($this->factory, 100001, 'rt', '1');

    expect(activeVotes($this->user, ReportReason::Rented))->toBe(0)
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and(guardAnswers($this->api))->toBe([BotText::plain('card.report_limit')]);
});

it('lets a withdrawal through past the cap and does not count it', function (): void {
    config(['rate_limits.reports.per_day' => 1]);
    guardPress($this->factory, 100001, 'rt', '1');
    guardPress($this->factory, 100001, 'rt', '0');

    expect(ListingVote::query()->where('reason', ReportReason::Rented->value)->sole()->withdrawn_at)->not->toBeNull()
        ->and(guardAnswers($this->api)[1])->toBe(BotText::plain('card.rented.undone'))
        ->and(RateLimiter::attempts(reportBucket($this->user)))->toBe(1);

    guardPress($this->factory, 100001, 'rt', '1');

    expect(activeVotes($this->user, ReportReason::Rented))->toBe(0)
        ->and(guardAnswers($this->api)[2])->toBe(BotText::plain('card.report_limit'));
});

it('counts a vote once when its ledger row is retried', function (): void {
    config(['rate_limits.reports.per_day' => 5]);

    guardRow($this->user, 100001, 'rt', '1', 81);
    guardRow($this->user, 100001, 'rt', '1', 81);
    guardRow($this->user, 100013, 'ag', '1', 82);
    guardRow($this->user, 100013, 'ag', '1', 82);

    expect(RateLimiter::attempts(reportBucket($this->user)))->toBe(2)
        ->and(activeVotes($this->user, ReportReason::Rented))->toBe(1)
        ->and(activeVotes($this->user, ReportReason::Agent))->toBe(1);
});

it('treats a redraw of a copy the log does not hold as a card open: past the cap no full card is drawn (F1)', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);

    guardPress($this->factory, 100001, 'fv', '0', 300);
    $drawn = count(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText'));
    guardPress($this->factory, 100012, 'fv', '0', 301);
    guardPress($this->factory, 100013, 'fv', '1', 302);
    guardPress($this->factory, 100014, 'rt', '1', 303);

    expect($drawn)->toBe(1)
        ->and(count(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText')))->toBe(1)
        ->and(array_slice(guardAnswers($this->api), 1))->toBe(array_fill(0, 3, BotText::plain('card.daily_limit')))
        ->and(Favorite::query()->count())->toBe(0)
        ->and(ListingVote::query()->count())->toBe(0);
});

it('redraws a copy the log holds for free, and the same listing again inside the window', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);
    logCopy($this->user, 100012, 301);

    guardPress($this->factory, 100012, 'fv', '1', 301);
    guardPress($this->factory, 100001, 'fv', '0', 302);

    expect(Favorite::query()->pluck('listing_number')->all())->toBe([100012])
        ->and(guardAnswers($this->api))->toBe([BotText::plain('card.fav.added'), BotText::plain('card.fav.added'), BotText::plain('card.fav.removed')]);
});

it('needs the log row of this chat, message and number: another message or number is not enough', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);
    logCopy($this->user, 100013, 301);
    logCopy($this->user, 100012, 399);

    guardPress($this->factory, 100012, 'fv', '1', 301);

    expect(Favorite::query()->pluck('listing_number')->all())->toBe([100001])
        ->and(guardAnswers($this->api)[1])->toBe(BotText::plain('card.daily_limit'));
});

it('gates the withdrawn re-render too', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);

    guardPress($this->factory, 100015, 'map', null, 301);

    expect(count(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText')))->toBe(1)
        ->and(guardAnswers($this->api)[1])->toBe(BotText::plain('card.daily_limit'));
});

it('gates the map press on a listing without a point, which redraws the copy without the button', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);

    guardPress($this->factory, 100007, 'map', null, 301);

    expect(count(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText')))->toBe(1)
        ->and(guardAnswers($this->api)[1])->toBe(BotText::plain('card.daily_limit'));
});

it('keeps the map press free on a listing with a point: it sends a venue and draws no card', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);

    guardPress($this->factory, 100012, 'map', null, 301);

    expect(count(array_filter($this->api->calls(), static fn (array $call): bool => $call[0] === 'sendVenue')))->toBe(1);
});

it('accepts the log row of the pressed number when the source answers a merged listing under another number', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    guardPress($this->factory, 100001, 'fv', '1', 300);
    logCopy($this->user, 100012, 301);
    $card = app(CardCopyGate::class);
    $ctx = new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 301, 9001, 'q-9001', IncomingUpdate::fromArray($this->factory->callback('x', 301), 'homi_test_bot'), app(TelegramBot::class), 9001);

    expect($card->allows($ctx, 100099, 100012))->toBeTrue()
        ->and($card->allows(new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 301, 9002, 'q-9002', IncomingUpdate::fromArray($this->factory->callback('x', 301), 'homi_test_bot'), app(TelegramBot::class), 9002), 100099, 100013))->toBeFalse();
});

it('never lets a delayed retry of an older row undo a newer press (F3)', function (): void {
    guardRow($this->user, 100001, 'rt', '1', 91);
    Cache::forget('bot:cd:row:91');
    guardRow($this->user, 100001, 'rt', '0', 92);
    $before = count($this->api->calls());
    guardRow($this->user, 100001, 'rt', '1', 91);

    expect(activeVotes($this->user, ReportReason::Rented))->toBe(0)
        ->and(array_map(static fn (array $call): string => $call[0], array_slice($this->api->calls(), $before)))->toBe(['answerCallbackQuery'])
        ->and(array_keys(array_slice($this->api->calls(), $before)[0][1]))->toBe(['callback_query_id']);

    guardRow($this->user, 100001, 'fv', '1', 93);
    Cache::forget('bot:cd:row:93');
    guardRow($this->user, 100001, 'fv', '0', 94);
    guardRow($this->user, 100001, 'fv', '1', 93);

    expect(Favorite::query()->count())->toBe(0);
});

it('counts card presses towards the router\'s per-user limits (SEC-REQ-027)', function (): void {
    config(['bot.limits.interactive_per_minute' => 2]);

    guardPress($this->factory, 100001, 'rt', '1');
    guardPress($this->factory, 100001, 'rt', '0');
    $before = count($this->api->calls());
    guardPress($this->factory, 100001, 'rt', '1');

    expect(activeVotes($this->user, ReportReason::Rented))->toBe(0)
        ->and(array_column(array_slice($this->api->calls(), $before), 0))->not->toContain('editMessageText')
        ->and(RateLimiter::attempts(reportBucket($this->user)))->toBe(1);
});
