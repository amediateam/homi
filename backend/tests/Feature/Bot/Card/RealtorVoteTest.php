<?php

use App\Enums\Personal\ReportReason;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\AuthorMark;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Listings\ListingPointer;
use App\Services\Personal\VoteService;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 10, section 7: `Это риелтор` (`k1:cd:<n>:ag:1`) is one weighted `agent` vote of `VoteService`; the bot
 * never marks anybody itself, and while `bot.dev010` is off the label stays and there is no undo. The DEV-010 cases
 * (undo, wording, visibility) are written as tests too: the code behind the flag exists, so it is checked.
 */

const REALTOR_AUTHOR = 'phone:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    ListingRef::factory()->ofAuthor(REALTOR_AUTHOR)->create(['listing_number' => 100001]);
});

function pressRealtor(UpdateFactory $factory, string $value = '1', int $messageId = 300): void
{
    $factory->post($factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'ag', $value), $messageId))->assertOk();
}

it('casts one agent vote on the first press, answers TXT-BOT-053 and leaves the card as it is', function (): void {
    pressRealtor($this->factory);

    expect(ListingVote::query()->where('user_id', $this->user->id)->where('reason', ReportReason::Agent->value)->count())->toBe(1)
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.agent.voted'));
});

it('answers «Уже отмечено» on a repeat and keeps one vote, also over ten copies, and marks nobody', function (): void {
    pressRealtor($this->factory);
    pressRealtor($this->factory);

    expect($this->api->calls()[1][1]['text'])->toBe(BotText::plain('card.agent.already'));

    foreach (range(301, 310) as $copy) {
        pressRealtor($this->factory, messageId: $copy);
    }

    expect(ListingVote::query()->count())->toBe(1)
        ->and(AuthorMark::query()->whereNotNull('realtor_marked_at')->count())->toBe(0)
        ->and(array_unique($this->api->methods()))->toBe(['answerCallbackQuery']);
});

it('leaves the mark to the service: the press that crosses the threshold marks the author and the bot sends nothing more', function (): void {
    foreach (User::factory()->count(2)->create(['is_premium' => true, 'has_username' => true, 'has_photo' => true]) as $voter) {
        app(VoteService::class)->report($voter, new ListingPointer(100001, null, null), ReportReason::Agent);
    }

    pressRealtor($this->factory);

    expect(AuthorMark::query()->where('author_key', REALTOR_AUTHOR)->value('realtor_marked_at'))->not->toBeNull()
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.agent.voted'));
});

it('treats the undo as an outdated button while bot.dev010 is off', function (): void {
    pressRealtor($this->factory);
    pressRealtor($this->factory, '0');

    expect(ListingVote::query()->sole()->withdrawn_at)->toBeNull()
        ->and(array_slice($this->api->methods(), 1))->toBe(['answerCallbackQuery', 'editMessageReplyMarkup']);
});

it('decides the first press once per ledger row: its retry answers TXT-BOT-053 again and casts nothing more', function (): void {
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'ag', '1');
    $payload = CallbackCodec::decode($data);
    assert($payload instanceof CallbackPayload);
    $run = function () use ($data, $payload): void {
        $ctx = new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 61, 'q-61', IncomingUpdate::fromArray((new UpdateFactory)->callback($data, 300), 'homi_test_bot'), app(TelegramBot::class), 61);
        app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));
    };

    $run();
    Cache::forget('bot:replies:61');
    $run();

    expect(ListingVote::query()->count())->toBe(1)
        ->and(array_column(array_map(static fn (array $call): array => $call[1], $this->api->calls()), 'text'))->toBe([BotText::plain('card.agent.voted'), BotText::plain('card.agent.voted')]);
});

it('answers the source toast and votes nothing while the source is down', function (): void {
    $this->factory->post($this->factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(StubListingSource::UNAVAILABLE), 'ag', '1'), 300))->assertOk();

    expect(ListingVote::query()->count())->toBe(0)
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('common.source_unavailable'));
});

/** @return list<string> the labels of row 3 of the last edited copy */
function realtorRow(FakeBotApi $api): array
{
    $edits = array_values(array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'editMessageText'));
    $markup = $edits === [] ? [] : $edits[count($edits) - 1][1]['reply_markup']['inline_keyboard'][2];

    return array_map(static fn (array $button): string => $button['text'].' '.$button['callback_data'], $markup);
}

it('with bot.dev010 on, words the first press «Спасибо, проверим» and swaps the label for ↩️ Не риелтор', function (): void {
    config(['bot.dev010' => true]);

    pressRealtor($this->factory);

    expect(ListingVote::query()->where('user_id', $this->user->id)->where('reason', ReportReason::Agent->value)->whereNull('withdrawn_at')->count())->toBe(1)
        ->and($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and($this->api->calls()[1][1]['text'])->toBe(BotText::plain('card.agent.dev010_voted'))
        ->and(realtorRow($this->api)[1])->toBe(BotText::plain('card.agent.undo').' k1:cd:255t:ag:0');
});

it('with bot.dev010 on, withdraws the vote with ag:0 and restores the label', function (): void {
    config(['bot.dev010' => true]);
    pressRealtor($this->factory);

    pressRealtor($this->factory, '0');

    expect(ListingVote::query()->where('user_id', $this->user->id)->where('reason', ReportReason::Agent->value)->sole()->withdrawn_at)->not->toBeNull()
        ->and($this->api->calls()[3][1]['text'])->toBe(BotText::plain('card.agent.withdrawn'))
        ->and(realtorRow($this->api)[1])->toBe('Это риелтор k1:cd:255t:ag:1');
});

it('with bot.dev010 on, hides the button where isOwner is false or ownerVerified is true, and answers a stale press «Уже отмечено» without a vote', function (array $flags): void {
    config(['bot.dev010' => true]);
    FakeListingSource::bind()->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number, ...$flags]));

    pressRealtor($this->factory);

    expect(ListingVote::query()->count())->toBe(0)
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::plain('card.agent.already'));
})->with([
    'not an owner' => [['is_owner' => false]],
    'a verified owner' => [['owner_verified' => true]],
]);

it('answers the outdated alert, keyboard kept, when the source no longer knows the listing while filing its author', function (): void {
    ListingRef::query()->delete();
    $reads = 0;
    FakeListingSource::bind()->details = static function (int $number) use (&$reads): ListingDetails {
        if (++$reads > 1) {
            throw new SourceNotFound;
        }

        return ListingDetails::fromArray(ListingArrays::details(['number' => $number]));
    };

    pressRealtor($this->factory);

    expect(ListingVote::query()->count())->toBe(0)
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true]);
});

it('with bot.dev010 on, answers ag:0 quietly when there is no vote to withdraw', function (): void {
    config(['bot.dev010' => true]);

    pressRealtor($this->factory, '0');

    expect($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id']);
});

it('casts no realtor vote on a withdrawn listing and re-renders the copy silently', function (): void {
    ListingRef::factory()->ofAuthor(REALTOR_AUTHOR)->create(['listing_number' => 100015]);

    $this->factory->post($this->factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(100015), 'ag', '1'), 300))->assertOk();

    expect(ListingVote::query()->count())->toBe(0)
        ->and($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id']);
});
