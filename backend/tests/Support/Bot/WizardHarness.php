<?php

namespace Tests\Support\Bot;

use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Conversations\RadarWizard\Step;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\TypedAmountInput;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Handlers\NewRadarCommand;
use App\Telegram\Handlers\NonTextMessageHandler;
use App\Telegram\Handlers\StartCommand;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\UpdateFactory;

/**
 * The radar wizard as part A of WP-54 leaves it: built, and reachable only here (`new` stays in the interim list). The
 * harness registers `/start`, `/new` and `k1:nw` (`NewRadarCommand`), `wz` (`Wizard`) and the awaited `amount`
 * (`TypedAmountInput`) — the wizard's entries with the `radar` mark — plus the message fallback, binds the six-city
 * reference (`WizardReferenceFixture`) over the stub driver and gives the step graph the test-only end step
 * `WizardEndProbe`, which shows the draft once the last shown step is answered.
 */
final class WizardHarness
{
    public static function install(?StepGraph $graph = null): WizardReferenceFixture
    {
        config(['brand.bot_username' => 'homi_test_bot', 'radar.creation_enabled' => true]);
        Queue::fake([RefreshWelcomeCounters::class]);
        app()->instance(StepGraph::class, $graph ?? StepGraph::wizard(new WizardEndProbe));
        app()->instance(HandlerRegistry::class, (new HandlerRegistry)
            ->command('start', StartCommand::class)
            ->command('new', NewRadarCommand::class, radar: true)
            ->callback('nw', NewRadarCommand::class, radar: true)
            ->callback('wz', Wizard::class, radar: true)
            ->input(ConversationKind::WizardNew, 'amount', TypedAmountInput::class, radar: true)
            ->input(ConversationKind::WizardEdit, 'amount', TypedAmountInput::class, radar: true)
            ->messageFallback(NonTextMessageHandler::class));

        return WizardReferenceFixture::bind();
    }

    /** The store of the conversation of user `A` (`B` …). */
    public static function store(string $user = 'A'): ConversationStore
    {
        $id = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID + ord($user) - ord('A'))->value('id');

        return ConversationStore::for(is_int($id) ? $id : 0);
    }

    public static function state(string $user = 'A'): ?WizardState
    {
        $conversation = self::store($user)->current();

        return $conversation === null ? null : WizardState::fromConversation($conversation);
    }

    /** @return array<string, mixed>|null */
    public static function filters(string $user = 'A'): ?array
    {
        return self::state($user)?->filters?->toArray();
    }

    /** The end probe's text for the draft: `🏁` and the filters' JSON. */
    public static function endText(SearchFilters $filters): string
    {
        return '🏁 '.json_encode($filters->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Consumes what the bot sent so far without checking it (a step another test asserts); the number of calls made.
     */
    public static function skip(Conversation $chat): int
    {
        return (function (): int {
            return $this->cursor = count($this->api->calls());
        })->call($chat);
    }

    /** `/new`, then each press in order, their output consumed unchecked. */
    public static function drive(Conversation $chat, string|array ...$presses): Conversation
    {
        $chat->send('/new');
        self::skip($chat);

        foreach ($presses as $label) {
            $chat->press($label);
            self::skip($chat);
        }

        return $chat;
    }

    /**
     * A fake edit target (part B's review is not built): turns the user's wizard into `edit_step` mode on the step,
     * returning to the end step, as `✏️ <step>` of the review will.
     */
    public static function editAt(string $step, string $user = 'A'): void
    {
        $conversation = self::store($user)->current() ?? throw new \LogicException('No wizard to edit.');
        $state = WizardState::fromConversation($conversation) ?? throw new \LogicException('Not a wizard.');
        $state->mode = 'edit_step';
        $state->returnTo = StepGraph::END;
        $state->step = $step;
        $state->writeTo($conversation);
        self::store($user)->update($conversation);
    }

    /** Each press in order on the conversation, their output consumed unchecked. */
    public static function then(Conversation $chat, string|array ...$presses): Conversation
    {
        foreach ($presses as $label) {
            $chat->press($label);
            self::skip($chat);
        }

        return $chat;
    }

    /** The text of the bot's last sent or edited message, whitespace normalised. */
    public static function lastText(Conversation $chat): string
    {
        foreach (array_reverse($chat->api()->calls()) as [$method, $params]) {
            if (in_array($method, ['sendMessage', 'editMessageText'], true)) {
                return trim((string) preg_replace('/\s+/u', ' ', (string) ($params['text'] ?? '')));
            }
        }

        return '';
    }

    /**
     * The labels of the bot's last sent or edited keyboard, row by row.
     *
     * @return list<list<string>>
     */
    public static function lastKeyboard(Conversation $chat): array
    {
        foreach (array_reverse($chat->api()->calls()) as [$method, $params]) {
            if (in_array($method, ['sendMessage', 'editMessageText', 'editMessageReplyMarkup'], true)) {
                $rows = $params['reply_markup']['inline_keyboard'] ?? [];

                return array_map(static fn (array $row): array => array_map(static fn (array $button): string => (string) $button['text'], $row), is_array($rows) ? $rows : []);
            }
        }

        return [];
    }
}
