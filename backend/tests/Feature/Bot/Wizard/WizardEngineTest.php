<?php

use App\Models\TelegramUpdate;
use App\Telegram\Conversations\RadarWizard\Step;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\StepView;
use App\Telegram\Conversations\RadarWizard\Transition;
use App\Telegram\Conversations\RadarWizard\WizardRun;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\Bot\WizardEndProbe;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-54, feature test 1 and step 3: the wizard's engine. First with two toy steps (a colour that starts the draft with
 * a deal, and a size that toggles in place): start in a new message, edit in place, Back, Cancel, an outdated `sid`,
 * expiry, a forged `sid`, Back on step 1, once per ledger row, no Bot API call inside a transaction. Then the cases of
 * the specification with the real steps: `/new`, the numbering, Back with the tick, Cancel, a second wizard, the TTL,
 * the welcome button and another user's `sid`.
 */

/** Toy step 1: `c1:<rd or bl>` starts the draft (deal rent_long) and goes on. */
final class EngineColourStep implements Step
{
    public function key(): string
    {
        return 'colour';
    }

    public function ops(): array
    {
        return ['c1'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $keyboard = InlineKeyboard::make();

        foreach (['rd' => 'Red', 'bl' => 'Blue'] as $code => $label) {
            $keyboard->callback($label, $run->data('c1', $code))->selected($state->isAnswered('colour') && $state->filters?->owner->value === ($code === 'rd' ? 'any' : 'owners'));
        }

        return new StepView(['Colour?'], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($op !== 'c1' || ! in_array($value, ['rd', 'bl'], true)) {
            return Transition::stale();
        }

        $run->change($state, static fn (array $draft): array => [...$draft, 'deal' => 'rent_long', 'owner' => $value === 'rd' ? 'any' : 'owners']);
        $state->answer('colour');

        return Transition::next();
    }
}

/** Toy step 2: `c2:sz` toggles `near_metro` in place, `c2:ok` goes on. */
final class EngineSizeStep implements Step
{
    public function key(): string
    {
        return 'size';
    }

    public function ops(): array
    {
        return ['c2'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        return new StepView(['Size?'], InlineKeyboard::make()->callback('Metro', $run->data('c2', 'sz'))->selected($state->filters()->nearMetro)->callback('OK', $run->data('c2', 'ok')));
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        return match ([$op, $value]) {
            ['c2', 'sz'] => (static function () use ($state, $run): Transition {
                $run->change($state, static fn (array $draft): array => [...$draft, 'near_metro' => $draft['near_metro'] !== true]);

                return Transition::stay();
            })(),
            ['c2', 'ok'] => Transition::next(),
            default => Transition::stale(),
        };
    }
}

/** The texts of the toy steps: the header (step 1, or N of M) and the context of the draft. */
function engineToyText(string $question, ?array $position): array
{
    if ($position === null) {
        return ['parts' => ['bot.wizard.frame.step_first', $question]];
    }

    return ['parts' => [
        ['bot.wizard.frame.step', ['n' => (string) $position[0], 'm' => (string) $position[1]]],
        ['bot.wizard.context.line', ['deal' => ['key' => 'bot.wizard.context.deal.rent_long'], 'object' => ['key' => 'bot.wizard.context.any_object']]],
        $question,
    ]];
}

/** Runs one update through the router as the job would for the ledger row (a retry: the same row again). */
function engineRow(array $update, int $row): void
{
    app(UpdateRouter::class)->process($update, (new TelegramUpdate)->forceFill(['id' => $row, 'update_id' => $update['update_id']]));
}

describe('with two toy steps', function (): void {
    beforeEach(function (): void {
        WizardHarness::install(new StepGraph([new EngineColourStep, new EngineSizeStep], new WizardEndProbe));
    });

    it('starts in a new message, edits it in place, goes back with the tick and ends at the end step', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null), [['Red', 'Blue'], ['bot.wizard.cancel']]);
        $chat->press('Blue')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]), [['Metro', 'OK'], ['bot.buttons.back', 'bot.wizard.cancel']]);
        $chat->press('Metro')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]), [['✅ Metro', 'OK'], ['bot.buttons.back', 'bot.wizard.cancel']]);
        $chat->press('bot.buttons.back')->expectSilent()->expectEdit(engineToyText('Colour?', [1, 2]), [['Red', '✅ Blue'], ['bot.wizard.cancel']]);
        $chat->press('✅ Blue')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $chat->press('OK')->expectSilent()->expectEdit(WizardHarness::endText(WizardHarness::state()->filters()), [['bot.wizard.cancel']]);
        $chat->expectNothing();

        expect(WizardHarness::state()?->step)->toBe(StepGraph::END)
            ->and(WizardHarness::filters()['owner'])->toBe('owners')
            ->and(WizardHarness::filters()['near_metro'])->toBeTrue();
    });

    it('cancels on any step: TXT-BOT-026, no keyboard, the conversation gone (BR-BOT-046)', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $chat->press('Red')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', []);

        expect(WizardHarness::store()->current())->toBeNull();
    });

    it('treats Back on step 1 as an outdated button: it has no Back, and nothing changes', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $sid = WizardHarness::store()->current()?->sid;
        $chat->pressData("k1:wz:{$sid}:bk")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

        expect(WizardHarness::state()?->step)->toBe('colour')
            ->and(WizardHarness::store()->current()?->sid)->toBe($sid);
    });

    it('answers the outdated alert to an older wizard and to an expired one, and keeps the newer one', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $newer = WizardHarness::store()->current()?->sid;
        $chat->pressOn(0, 'Red')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

        expect(WizardHarness::store()->current()?->sid)->toBe($newer)
            ->and(WizardHarness::state()?->filters)->toBeNull();

        $chat->wait(31)->pressOn(1, 'Red')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

        expect(WizardHarness::store()->current())->toBeNull();
    });

    it('refuses an operation the step does not know and a value outside its set', function (string $data): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $sid = WizardHarness::store()->current()?->sid;
        $chat->pressData(str_replace('<sid>', (string) $sid, $data))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

        expect(WizardHarness::state()?->filters)->toBeNull();
    })->with(['k1:wz:<sid>:c1:gr', 'k1:wz:<sid>:c1', 'k1:wz:<sid>:cx:x', 'k1:wz:<sid>:s1:rl:x', 'k1:wz:<sid>', 'k1:wz:<sid>:zz']);

    it('answers an operation of another shown step silently and re-renders the current step with its keyboard', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $before = WizardHarness::store()->current();
        $chat->pressData("k1:wz:{$before?->sid}:c2:sz")->expectSilent()->expectEdit(engineToyText('Colour?', null), [['Red', 'Blue'], ['bot.wizard.cancel']])->expectNothing();

        expect(WizardHarness::store()->current()?->toArray())->toBe($before?->toArray());
    });

    it('applies a ledger row once: its retry re-renders what it decided and toggles nothing again', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $chat->press('Red')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $conversation = WizardHarness::store()->current();
        $update = (new UpdateFactory(900_000_001))->callback("k1:wz:{$conversation?->sid}:c2:sz", $conversation?->messageId);
        $api = $chat->api();
        $before = count($api->calls());

        engineRow($update, 9001);
        Cache::forget('bot:replies:9001');
        engineRow($update, 9001);

        $edits = array_values(array_filter(array_slice($api->calls(), $before), static fn (array $call): bool => $call[0] === 'editMessageText'));
        expect(WizardHarness::filters()['near_metro'])->toBeTrue()
            ->and($edits)->toHaveCount(2)
            ->and($edits[0][1])->toBe($edits[1][1]);
    });

    it('lets a retry of an older row change nothing once a newer row applied', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $chat->press('Red')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $conversation = WizardHarness::store()->current();
        $factory = new UpdateFactory(900_000_001);
        $older = $factory->callback("k1:wz:{$conversation?->sid}:c2:sz", $conversation?->messageId);
        $newer = $factory->callback("k1:wz:{$conversation?->sid}:c2:sz", $conversation?->messageId);

        engineRow($newer, 9102);
        engineRow($older, 9101);

        expect(WizardHarness::filters()['near_metro'])->toBeTrue();
    });

    it('answers a retried /new with the same message: one conversation, the same sid', function (): void {
        $chat = conversation();
        $chat->send('/start');
        WizardHarness::skip($chat);
        $update = (new UpdateFactory(940_000_001))->command('/new');
        $from = count($chat->api()->calls());

        engineRow($update, 9601);
        $first = WizardHarness::store()->current();
        Cache::forget('bot:replies:9601');
        engineRow($update, 9601);
        $second = WizardHarness::store()->current();
        $sent = array_values(array_filter(array_slice($chat->api()->calls(), $from), static fn (array $call): bool => $call[0] === 'sendMessage'));

        expect($second?->sid)->toBe($first?->sid)
            ->and($sent)->toHaveCount(2)
            ->and($sent[1][1]['reply_markup'])->toBe($sent[0][1]['reply_markup'])
            ->and($sent[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toContain(':'.$first?->sid.':');

        WizardHarness::skip($chat);
    });

    it('answers a retried Cancel the same, though its first run forgot the conversation', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $conversation = WizardHarness::store()->current();
        $update = (new UpdateFactory(900_000_001))->callback("k1:wz:{$conversation?->sid}:cx", $conversation?->messageId);
        $api = $chat->api();
        $before = count($api->calls());

        engineRow($update, 9201);
        Cache::forget('bot:replies:9201');
        engineRow($update, 9201);

        $calls = array_slice($api->calls(), $before);
        expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageText', 'answerCallbackQuery', 'editMessageText'])
            ->and($calls[3][1]['text'])->toBe($calls[1][1]['text'])
            ->and($calls[1][1]['text'])->toBe(BotText::get('wizard.cancelled'));
    });

    it('calls the Bot API with no database transaction open', function (): void {
        $baseline = DB::transactionLevel();
        $levels = [];
        $chat = conversation();

        foreach (['sendMessage', 'editMessageText', 'answerCallbackQuery'] as $method) {
            $chat->api()->during($method, function () use (&$levels): void {
                $levels[] = DB::transactionLevel();
            });
        }

        $chat->send('/new')->expectNew(engineToyText('Colour?', null));
        $chat->press('Red')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $chat->press('Metro')->expectSilent()->expectEdit(engineToyText('Size?', [2, 2]));
        $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('TXT-BOT-026', []);

        expect($levels)->toHaveCount(7)
            ->and(array_unique($levels))->toBe([$baseline]);
    });
});

describe('with the real steps', function (): void {
    beforeEach(function (): void {
        WizardHarness::install();
    });

    it('starts with step 1 without a total, three deal buttons and Cancel, no Back (BOT-036, LB-BOT-015)', function (): void {
        conversation()->send('/new')->expectNew(
            ['parts' => ['📡 Новый радар · шаг 1', 'TXT-BOT-012']],
            [['bot.wizard.deal.rent_long'], ['bot.wizard.deal.rent_daily'], ['bot.wizard.deal.sale'], ['bot.wizard.cancel']],
        )->expectNothing();
    });

    it('numbers the branch: a deal edits the same message into «шаг 2 из 8», a room into «шаг 3 из 7» (LB-BOT-016)', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->press('bot.wizard.deal.rent_long')->expectSilent()->expectEdit(['parts' => [
            ['bot.wizard.frame.step', ['n' => '2', 'm' => '8']],
            '🏠 Аренда · любой объект',
            'TXT-BOT-013',
        ]], [
            ['bot.wizard.object.flat', 'bot.wizard.object.house'],
            ['bot.wizard.object.flat_or_house', 'bot.wizard.object.room'],
            ['bot.wizard.object.commercial'],
            ['bot.buttons.back', 'bot.wizard.cancel'],
        ]);
        $chat->press('bot.wizard.object.room');
        $chat->expectSilent();
        $params = $chat->api()->calls()[array_key_last($chat->api()->calls())][1];

        expect($params['text'])->toStartWith('📡 Новый радар · шаг 3 из 7'."\n".'🏠 Аренда · комната')
            ->and(WizardHarness::state()?->step)->toBe('area');

        $chat->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '7']], '🏠 Аренда · комната', 'TXT-BOT-015', 'bot.wizard.area.hint_tashkent']]);
    });

    it('goes back to the object step with the room ticked', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->press('bot.wizard.deal.rent_long')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '8']], '🏠 Аренда · любой объект', 'TXT-BOT-013']]);
        $chat->press('bot.wizard.object.room')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '7']], '🏠 Аренда · комната', 'TXT-BOT-015', 'bot.wizard.area.hint_tashkent']]);
        $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '7']], '🏠 Аренда · комната', 'TXT-BOT-013']], [
            ['bot.wizard.object.flat', 'bot.wizard.object.house'],
            ['bot.wizard.object.flat_or_house', '✅ Комната / подселение'],
            ['bot.wizard.object.commercial'],
            ['bot.buttons.back', 'bot.wizard.cancel'],
        ]);
    });

    it('cancels into TXT-BOT-026 without a keyboard and forgets the conversation', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->press('bot.wizard.cancel')->expectSilent()->expectEdit('Отменил. Новый радар — /new, список — /subs', []);

        expect(WizardHarness::store()->current())->toBeNull();
    });

    it('makes wizard A outdated once /new opened wizard B: a press on A gets the alert and A loses its keyboard, B stays', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->pressOn(0, 'bot.wizard.deal.sale')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
        $chat->pressOn(1, 'bot.wizard.deal.sale')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '6']], '🏠 Покупка · любой объект', 'TXT-BOT-013']]);
    });

    it('answers the alert after the conversation TTL', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->wait(31)->press('bot.wizard.deal.sale')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
    });

    it('starts from the welcome button in a new message and leaves the welcome as it was', function (): void {
        $chat = conversation();
        $chat->send('/start');
        $welcome = WizardHarness::skip($chat);

        $chat->pressOn(0, 'bot.buttons.radar_on')->expectSilent()->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']])->expectNothing();

        expect(array_column(array_slice($chat->api()->calls(), $welcome), 0))->toBe(['answerCallbackQuery', 'sendMessage']);
    });

    it('answers a second tap on a deal silently and keeps the object step live (double tap)', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->press('bot.wizard.deal.rent_long')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '8']], '🏠 Аренда · любой объект', 'TXT-BOT-013']]);
        $sid = WizardHarness::store()->current()?->sid;
        $before = WizardHarness::store()->current()?->toArray();
        $chat->pressData("k1:wz:{$sid}:s1:rl")->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '8']], '🏠 Аренда · любой объект', 'TXT-BOT-013']], [
            ['bot.wizard.object.flat', 'bot.wizard.object.house'],
            ['bot.wizard.object.flat_or_house', 'bot.wizard.object.room'],
            ['bot.wizard.object.commercial'],
            ['bot.buttons.back', 'bot.wizard.cancel'],
        ])->expectNothing();

        expect(WizardHarness::store()->current()?->toArray())->toBe($before);

        $chat->press('bot.wizard.object.flat')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-014']]);
    });

    it('answers a second tap on Готово silently and keeps the budget step live (double tap)', function (): void {
        $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
        $sid = WizardHarness::store()->current()?->sid;
        $chat->press('Готово (0)')->expectSilent();
        WizardHarness::skip($chat);
        $before = WizardHarness::store()->current()?->toArray();
        $chat->pressData("k1:wz:{$sid}:dn")->expectSilent()->expectEdit(['parts' => [
            ['bot.wizard.frame.step', ['n' => '5', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-018',
            ['bot.wizard.budget.median_month', ['city' => 'Ташкент', 'price' => '$700']], 'TXT-BOT-020',
        ]])->expectNothing();

        expect(WizardHarness::store()->current()?->toArray())->toBe($before)
            ->and(WizardHarness::lastKeyboard($chat))->not->toBe([]);

        $chat->press('✅ Не важно')->expectSilent();
        WizardHarness::skip($chat);

        expect(WizardHarness::state()?->step)->toBe('owner');
    });

    it('answers a press of a step the branch does not show with the alert', function (): void {
        $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.sale');
        $sid = WizardHarness::store()->current()?->sid;
        $chat->pressData("k1:wz:{$sid}:s8:al")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();
    });

    it('sends nothing for a retried /new whose reply cache is gone once a newer press applied', function (): void {
        $chat = conversation();
        $update = (new UpdateFactory(950_000_001))->command('/new');
        engineRow($update, 9701);
        WizardHarness::skip($chat);
        $conversation = WizardHarness::store()->current();
        $press = (new UpdateFactory(950_000_101))->callback("k1:wz:{$conversation?->sid}:s1:rl", $conversation?->messageId);
        engineRow($press, 9702);
        $after = WizardHarness::store()->current()?->toArray();
        $from = WizardHarness::skip($chat);

        Cache::forget('bot:replies:9701');
        engineRow($update, 9701);

        expect(array_slice($chat->api()->calls(), $from))->toBe([])
            ->and(WizardHarness::store()->current()?->toArray())->toBe($after);
    });

    it('answers the alert to a forged sid of another user and changes nothing', function (): void {
        $chat = conversation();
        $chat->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $theirs = WizardHarness::store('A')->current()?->sid;
        $chat->as('B')->send('/new')->expectNew(['parts' => ['bot.wizard.frame.step_first', 'TXT-BOT-012']]);
        $chat->pressData("k1:wz:{$theirs}:s1:rl")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

        expect(WizardHarness::state('A')?->filters)->toBeNull()
            ->and(WizardHarness::state('B')?->filters)->toBeNull();
    });
});
