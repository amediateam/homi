<?php

use App\Events\Telegram\ChatUnreachable;
use App\Features\LlmQueryParsing;
use App\Jobs\Telegram\ParseUserQuery;
use App\Models\LlmCall;
use App\Models\Radar;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Parsing\LlmAgent;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Telegram\Rendering\BotText;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-55 part B, "Tests" feature row 8 (BOT-054, BOT-055; BR-BOT-051 … BR-BOT-055): a typed query through the webhook,
 * the router's text handler, the `llm` job (the test run's sync queue) and the query parser on the laravel/ai fake,
 * with every stray HTTP request refused. The six-city reference of the wizard (`WizardHarness::installReview()`), a
 * flow of 21 a week, radars on (DEC-51, the `phpunit.xml` value) and the support contact configured.
 *
 * Understood → 👌 on the user's message, then a new message: the review titled TXT-BOT-040 with the notes block and
 * the review's keyboard, whose save creates the radar. Not understood, and every refusal of the gateway → TXT-BOT-043
 * with `➕ Новый радар` and `✉️ Написать в поддержку`, no reaction, never `bot.common.error`.
 */

beforeEach(function (): void {
    $this->reference = WizardHarness::installReview();
    Http::preventStrayRequests();
    config([
        'brand.support_username' => 'homi_support_test',
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.providers.openai.key' => 'test-key-a',
    ]);
    Feature::globally()->activate(LlmQueryParsing::class);
    $source = FakeListingSource::bind();
    $source->flow = static fn (SearchFilters $filters): FlowEstimate => new FlowEstimate(21, 7, []);
});

/** The model output of a golden phrase of `resources/fixtures/llm/phrases.json`. */
function freeTextOutput(string $id): array
{
    $phrases = json_decode((string) file_get_contents(resource_path('fixtures/llm/phrases.json')), true, flags: JSON_THROW_ON_ERROR)['phrases'];

    return collect($phrases)->firstWhere('id', $id)['model_output'];
}

const FREE_TEXT_FLOW = '📡 По последней неделе — ≈3 объявления в день (дубли из разных каналов — одной карточкой).';

const FREE_TEXT_RENT_LONG_EDITS = [
    ['bot.review.edit.deal', 'bot.review.edit.object'], ['bot.review.edit.rooms', 'bot.review.edit.area'],
    ['bot.review.edit.budget', 'bot.review.edit.owner'], ['bot.review.edit.tenant', 'bot.review.edit.pets'],
];

const FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD = [['bot.buttons.new_radar'], ['bot.buttons.write_support']];

/** The log lines of the bot's query outcome (`bot.query.answered`). */
function freeTextOutcomes(): array
{
    return test()->outcomes;
}

beforeEach(function (): void {
    $this->outcomes = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged): void {
        if ($logged->message === 'bot.query.answered') {
            $this->outcomes[] = Arr::except($logged->context, ['request_id']);
        }
    });
});

it('answers «двушка в Юнусабаде до 600$» with 👌 and the review titled TXT-BOT-040, with the deal note and the review\'s keyboard', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();

    $chat->send('двушка в Юнусабаде до 600$')
        ->expectReaction('👌')
        ->expectNew(
            ['parts' => ['TXT-BOT-040', '🏠 Аренда · квартира · 2 комн.', '📍 Ташкент · Юнусабад', '💰 до $600/мес', 'bot.summary.owner.any', 'TXT-BOT-041', FREE_TEXT_FLOW, 'bot.review.closing']],
            [...FREE_TEXT_RENT_LONG_EDITS, ['bot.review.save'], ['bot.wizard.cancel']],
        )
        ->expectNothing();

    $state = WizardHarness::state();
    expect($state?->step)->toBe('review')
        ->and($state?->mode)->toBe('create')
        ->and($state?->freeText)->toBeTrue()
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'city' => 'tashkent', 'districts' => ['yunusobod'], 'price_max' => 600])
        ->and(freeTextOutcomes())->toBe([['kind' => 'text', 'outcome' => 'understood', 'user_id' => WizardHarness::userId()]]);
});

it('puts the reaction on the user\'s own message', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();
    $chat->send('двушка в Юнусабаде до 600$');

    $reaction = collect($chat->api()->calls())->firstWhere(0, 'setMessageReaction')[1];
    $review = collect($chat->api()->calls())->firstWhere(0, 'sendMessage')[1];

    expect($reaction['message_id'])->toBe(TelegramUpdate::query()->sole()->payload['message']['message_id'])
        ->and($reaction['chat_id'])->toBe($review['chat_id'])
        ->and(WizardHarness::store()->current()?->messageId)->not->toBe($reaction['message_id']);
});

it('saves the free-text review as a radar through the review\'s save', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();
    $chat->send('двушка в Юнусабаде до 600$');
    WizardHarness::skip($chat);

    $chat->press('bot.review.save')->expectToast('bot.toasts.saved');
    WizardHarness::skip($chat);

    expect(Radar::query()->sole())
        ->entry->toBe('bot_wizard')
        ->user_id->toBe(WizardHarness::userId())
        ->and(Radar::query()->sole()->filters)->toMatchArray(['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'city' => 'tashkent', 'districts' => ['yunusobod'], 'price_max' => 600]);
});

it('answers «купить дом в Самарканде» with the whole fallback city and the note naming the place (legacy, dev028 off)', function (): void {
    LlmAgent::fake([freeTextOutput('ru-02')]);

    conversation()->send('купить дом в Самарканде')
        ->expectReaction('👌')
        ->expectNew(
            ['parts' => ['TXT-BOT-040', '🏠 Покупка · дом', '📍 Ташкент целиком', 'bot.summary.budget.any', 'bot.summary.owner.any', ['bot.freetext.note_unknown_place', ['place' => 'Самарканд']], FREE_TEXT_FLOW, 'bot.review.closing']],
        )
        ->expectNothing();

    expect(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'types' => ['house'], 'city' => 'tashkent', 'districts' => [], 'zones' => []]);
});

it('answers «привет» with TXT-BOT-043 and its two buttons, without a reaction and without a wizard', function (): void {
    LlmAgent::fake([freeTextOutput('ru-03')]);

    conversation()->send('привет')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    expect(WizardHarness::store()->current())->toBeNull()
        ->and(freeTextOutcomes())->toBe([['kind' => 'text', 'outcome' => 'not_understood', 'reason' => 'not_understood', 'user_id' => WizardHarness::userId()]]);
});

it('sends the provider the phrase with its phone and handle masked', function (): void {
    $prompts = [];
    LlmAgent::fake(function (string $prompt) use (&$prompts): array {
        $prompts[] = $prompt;

        return freeTextOutput('ru-09');
    });

    conversation()->send('двушка в Юнусабаде, звоните +998 00 765 43 21 или @homi_test_user')->expectReaction('👌');

    expect($prompts)->toHaveCount(1)
        ->and($prompts[0])->toContain('⟦PHONE_1⟧')->toContain('⟦HANDLE_1⟧')
        ->not->toContain('765 43 21')->not->toContain('homi_test_user');
});

it('answers the 31st phrase of an hour with one notice, and queues no job for it', function (): void {
    LlmAgent::fake(array_fill(0, 30, []));
    $chat = conversation();

    foreach (range(1, 30) as $ignored) {
        $chat->send('привет')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD);
    }

    $chat->send('привет')->expectNew('bot.common.slow_down')->expectNothing();
    $chat->send('привет')->expectNothing();

    LlmAgent::assertPromptedTimes(30);
    expect(LlmCall::query()->count())->toBe(30);
});

it('answers TXT-BOT-043 without calling the provider while the feature is off', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    Feature::globally()->deactivate(LlmQueryParsing::class);

    conversation()->send('двушка в Юнусабаде до 600$')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    LlmAgent::assertNeverPrompted();
    expect(freeTextOutcomes())->toBe([['kind' => 'text', 'outcome' => 'not_understood', 'reason' => 'feature_off', 'user_id' => WizardHarness::userId()]]);
});

it('answers TXT-BOT-043 with its two buttons, no call and no bot.common.error while no provider is configured', function (array $config): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    config($config);
    $chat = conversation();

    $chat->send('двушка в Юнусабаде до 600$')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    LlmAgent::assertNeverPrompted();
    expect(array_column(array_column($chat->api()->calls(), 1), 'text'))->not->toContain(BotText::get('common.error', [], 'ru'))
        ->and(LlmCall::query()->count())->toBe(0)
        ->and(freeTextOutcomes()[0]['reason'] ?? null)->toBe('not_configured');
})->with([
    'no provider' => [['ai.default' => null]],
    'no model' => [['ai.text_model' => '']],
    'no key' => [['ai.providers.openai.key' => null]],
]);

it('answers TXT-BOT-043 once, without a retry, when the provider fails or answers outside the schema', function (Closure|array $answer, string $reason): void {
    LlmAgent::fake($answer instanceof Closure ? $answer : [$answer]);

    conversation()->send('двушка в Юнусабаде до 600$')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    LlmAgent::assertPromptedTimes(1);
    expect(freeTextOutcomes()[0]['reason'] ?? null)->toBe($reason);
})->with([
    'provider error' => [fn (): Closure => static fn (): array => throw new RuntimeException('synthetic provider failure'), 'provider_error'],
    'invalid output' => [['deal' => 'bogus'], 'invalid_output'],
]);

it('answers bot.radar.soon while radars are off, and queues nothing and calls no model', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    config(['radar.creation_enabled' => false]);
    Queue::fake([ParseUserQuery::class]);

    conversation()->send('двушка в Юнусабаде до 600$')->expectNew('bot.radar.soon')->expectNothing();

    Queue::assertNotPushed(ParseUserQuery::class);
    LlmAgent::assertNeverPrompted();
});

it('answers a uz phrase with the review in uz', function (): void {
    LlmAgent::fake([freeTextOutput('uz-01')]);

    conversation('A', 'uz')->send('Yunusobodda 2 xonali kvartira ijaraga, 500 dollargacha')
        ->expectReaction('👌')
        ->expectNew(['parts' => ['TXT-BOT-040', '🏠 Ijara · kvartira · 2 xonali', '📍 Toshkent · Yunusobod', '💰 oyiga $500 gacha', 'bot.summary.owner.any', '📡 Oxirgi hafta boʻyicha — kuniga ≈3 ta eʼlon (turli kanallardagi takrorlar — bitta kartochka).', 'bot.review.closing']]);
});

it('starts a new review for a phrase sent while a wizard is open, and the older wizard message is outdated', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();
    $chat->send('/new');
    WizardHarness::skip($chat);
    $older = WizardHarness::store()->current()?->sid;

    $chat->send('двушка в Юнусабаде до 600$')->expectReaction('👌')->expectNew(['parts' => ['TXT-BOT-040', '🏠 Аренда · квартира · 2 комн.', '📍 Ташкент · Юнусабад', '💰 до $600/мес', 'bot.summary.owner.any', 'TXT-BOT-041', FREE_TEXT_FLOW, 'bot.review.closing']]);

    expect(WizardHarness::store()->current()?->sid)->not->toBe($older);
    $chat->pressOn(0, 'bot.wizard.deal.rent_long')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
});

it('parses a number typed while nothing is awaited as a phrase', function (): void {
    LlmAgent::fake([['price_max' => 650, 'price_currency' => 'USD']]);

    conversation()->send('650')->expectReaction('👌')->expectNew(['parts' => ['TXT-BOT-040', '🏠 Аренда · квартира', '📍 Ташкент целиком', '💰 до $650/мес', 'bot.summary.owner.any', 'TXT-BOT-041', FREE_TEXT_FLOW, 'bot.review.closing']]);
});

it('still sends the review when the reaction is refused', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();
    $chat->api()->answer('setMessageReaction', FakeBotApi::error(400, 'Bad Request: REACTION_INVALID'));

    $chat->send('двушка в Юнусабаде до 600$')->expectReaction('👌')->expectNew(['parts' => ['TXT-BOT-040', '🏠 Аренда · квартира · 2 комн.', '📍 Ташкент · Юнусабад', '💰 до $600/мес', 'bot.summary.owner.any', 'TXT-BOT-041', FREE_TEXT_FLOW, 'bot.review.closing']]);
});

it('says nothing for a text that starts with a slash, which is no query', function (string $text): void {
    LlmAgent::fake([]);

    conversation()->send($text)->expectNothing();

    LlmAgent::assertNeverPrompted();
})->with(['/start@OtherBot', '/start2', '/Start']);

it('does not parse an edited message again', function (): void {
    LlmAgent::fake([]);
    $api = FakeBotApi::install();
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'ru');

    $factory->post($factory->editedMessage('двушка в Юнусабаде до 600$'))->assertOk();

    LlmAgent::assertNeverPrompted();
    expect($api->calls())->toBe([]);
});

it('does nothing on a second dispatch of the same message', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $chat = conversation();
    $chat->send('двушка в Юнусабаде до 600$');
    $calls = count($chat->api()->calls());
    $user = User::query()->sole();
    $messageId = collect($chat->api()->calls())->firstWhere(0, 'setMessageReaction')[1]['message_id'];

    app()->call([new ParseUserQuery($user, (int) $user->telegram_user_id, $messageId, 'ru', 'двушка в Юнусабаде до 600$'), 'handle']);

    LlmAgent::assertPromptedTimes(1);
    expect(count($chat->api()->calls()))->toBe($calls);
});

it('answers TXT-BOT-043 when the reference data is down or the fallback city is not in it', function (string $case, string $reason): void {
    LlmAgent::fake([['price_max' => 650, 'price_currency' => 'USD']]);

    if ($case === 'down') {
        $this->reference->down = true;
    } else {
        config(['bot.freetext.fallback_city' => 'atlantis']);
    }

    $chat = conversation();
    $chat->send('650')->expectNew('TXT-BOT-043', FREE_TEXT_NOT_UNDERSTOOD_KEYBOARD)->expectNothing();

    expect(freeTextOutcomes()[0]['reason'] ?? null)->toBe($reason)
        ->and(array_column(array_column($chat->api()->calls(), 1), 'text'))->not->toContain(BotText::get('common.error', [], 'ru'))
        ->and(WizardHarness::store()->current())->toBeNull();
})->with([
    'reference down' => ['down', 'source_unavailable'],
    'fallback city unknown' => ['atlantis', 'filter_rejected'],
]);

it('answers bot.radar.soon to a text that starts with a slash while radars are off: the switch comes before the handler (WP-52 sent nothing)', function (): void {
    LlmAgent::fake([]);
    config(['radar.creation_enabled' => false]);

    conversation()->send('/start@OtherBot')->expectNew('bot.radar.soon')->expectNothing();

    LlmAgent::assertNeverPrompted();
});

it('sends nothing more, and raises ChatUnreachable, when the chat refuses the reaction', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    Event::fake([ChatUnreachable::class]);
    $chat = conversation();
    $chat->api()->answer('setMessageReaction', FakeBotApi::blocked());

    $chat->send('двушка в Юнусабаде до 600$')->expectReaction('👌')->expectNothing();

    Event::assertDispatched(ChatUnreachable::class, fn (ChatUnreachable $event): bool => $event->userId === WizardHarness::userId());
});

it('does nothing for a job queued before radars were switched off', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $api = FakeBotApi::install();
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    config(['radar.creation_enabled' => false]);

    app()->call([new ParseUserQuery($user, UpdateFactory::FIRST_USER_ID, 7, 'ru', 'двушка в Юнусабаде до 600$'), 'handle']);

    LlmAgent::assertNeverPrompted();
    expect($api->calls())->toBe([]);
});

it('opens the wizard at the area step with freetext.unsupported_city for an unsupported city while dev028 is on (DEV-028)')->todo('DEV-028 is not approved; bot.dev028 stays off');

it('does nothing but one line when the job\'s chat is not the user\'s own', function (): void {
    LlmAgent::fake([freeTextOutput('ru-01')]);
    $api = FakeBotApi::install();
    $user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$lines): void {
        $lines[] = [$logged->message, $logged->context];
    });

    app()->call([new ParseUserQuery($user, UpdateFactory::FIRST_USER_ID + 1, 7, 'ru', 'двушка в Юнусабаде до 600$'), 'handle']);

    LlmAgent::assertNeverPrompted();
    expect($api->calls())->toBe([])
        ->and($lines)->toBe([['bot.query.foreign_chat', ['job' => ParseUserQuery::class]]]);
});
