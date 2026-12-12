<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Telegram\ConversationKind;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\Radar;
use App\Services\Identity\SettingsService;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\WizardFrame;
use App\Telegram\Rendering\WizardMessage;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The radar wizard's engine (WP-54, "Engine"; BOT-036 … BOT-050), the handler of the callback action `wz`:
 * `k1:wz:<sid>:<op>[:<value>]`.
 *
 * - `start()` begins a `WizardNew` conversation (`ConversationStore::begin()`, replacing any other) and sends step 1
 *   as a **new** message (BR-BOT-016); the message that held the button is not touched. The buttons of an older
 *   wizard carry another `sid`, so `accepts()` is false for them and the router answers the outdated alert
 *   (TXT-BOT-039, WP-51) — as for an expired conversation, one of another kind, or a forged `sid`.
 * - Every other press edits the wizard message and is answered silently (`04` §4.3). Engine operations: `bk` (Back to
 *   the previous shown step, the earlier choice ticked; from the typed-amount prompt back to the budget; in an edit
 *   mode back to the step the edit returns to) and `cx` (Cancel: TXT-BOT-026, keyboard removed, nothing kept,
 *   BR-BOT-046). Step 1 has no Back: a `bk` there is outdated, like any operation the step does not know.
 * - Once per ledger row: the row that applied the last change is stored with it in the conversation, in the same
 *   write. A retry of that row re-renders what it decided; a retry of an older row changes nothing; a retried Cancel is
 *   recognised by a per-row memo, because the conversation is gone. No database write happens here: the replies are
 *   run by the responder after the handler returned, outside any transaction.
 * - A source that is down answers the toast `common.source_unavailable` and keeps the state (`25` §4.1); a value the
 *   normaliser refuses (a district that left the reference data) is outdated.
 * - The review (`ReviewStep`, the graph's end step) is part of the same message; its `sv` goes to `SaveRadar` for a new
 *   radar's review only (a `WizardNew` in the `create` mode): an `sv` of an edit is outdated, never a new radar. Every
 *   press of a review that was saved is taken here (`SaveRadar::wasSaved()`): the saving row's retry gets its replies
 *   again, any other press a silent answer, so the saved message keeps its keyboard.
 * - A `✏️` edit from the review returns to it: when a transition lands on the step an edit returns to, the snapshot is
 *   dropped and an `edit_step` becomes `create` again; Back from the edited step restores the snapshot first.
 *
 * WP-55 adds the edit of a saved radar (`edit_radar`, a `WizardEdit` seeded by `RadarEdit::begin()`): its screen
 * (`EditScreenStep`, a screen of the graph) is drawn like the end step, without frame and engine buttons; its `sv`
 * saves through `SaveRadar` (which hands it to `RadarEdit::save()`) only from that screen; its Cancel answers
 * TXT-BOT-026 as legacy, or with `bot.dev030` on the radar's card in the same message (LB-BOT-020).
 */
final class Wizard implements CallbackHandler
{
    /** How long the decision of a ledger row is kept: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    private const string SID = '/^[a-z0-9]{6}$/D';

    private const string OP = '/^[a-z][a-z0-9]$/D';

    public function __construct(private readonly StepGraph $graph, private readonly SearchFiltersNormaliser $normaliser, private readonly SaveRadar $saver) {}

    /**
     * A new wizard in a new message (BR-BOT-016). A retry of the same update gets the same conversation back
     * (`ConversationStore::begin()` per ledger row), so the message it sends carries the same `sid`; once a newer row
     * applied a press to that message, the retry sends nothing (its message was delivered).
     *
     * @return list<Reply>
     */
    public function start(BotContext $ctx): array
    {
        $state = WizardState::begin('create');
        $state->row = $ctx->ledgerRowId;
        $state->outcome = 'n';
        $conversation = $ctx->conversation()->begin(ConversationKind::WizardNew, null, $state->toData());
        $state = WizardState::fromConversation($conversation) ?? $state;
        $state->step = $conversation->step ?? $this->graph->first()->key();

        if ($ctx->ledgerRowId !== null && $state->row !== null && $state->row > $ctx->ledgerRowId) {
            return [];
        }

        $run = $this->run($ctx, $conversation);
        $message = $this->render($run, $state);
        $state->writeTo($conversation);
        $ctx->conversation()->update($conversation);

        return [(new SendMessage($message->text, $message->keyboard))->forConversation($conversation)];
    }

    /**
     * A new wizard in a new message that opens on a prepared state (WP-55: the review of a typed or spoken query, or with
     * `bot.dev028` its area step): a `WizardNew` conversation replacing any other, so the buttons of an older wizard
     * message are outdated. Called by the query jobs outside the ledger's order, with a context without a ledger row,
     * so every call begins a new conversation.
     *
     * @return list<Reply>
     *
     * @throws SourceUnavailable
     */
    public function open(BotContext $ctx, WizardState $state): array
    {
        $conversation = $ctx->conversation()->begin(ConversationKind::WizardNew, null, $state->toData());
        $run = $this->run($ctx, $conversation);
        $message = $this->render($run, $state);
        $state->writeTo($conversation);
        $ctx->conversation()->update($conversation);

        return [(new SendMessage($message->text, $message->keyboard))->forConversation($conversation)];
    }

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;

        if ($payload->action !== 'wz' || count($args) < 2 || count($args) > 3 || preg_match(self::SID, $args[0]) !== 1 || preg_match(self::OP, $args[1]) !== 1) {
            return false;
        }

        if ($this->cancelledBy($ctx) === $args[0] || SaveRadar::wasSaved($ctx, $args[0])) {
            return true;
        }

        $conversation = $ctx->conversation()->current();

        return $conversation !== null
            && in_array($conversation->kind, [ConversationKind::WizardNew, ConversationKind::WizardEdit], true)
            && hash_equals($conversation->sid, $args[0]);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        [$sid, $op] = $payload->args;
        $value = $payload->args[2] ?? null;

        if ($this->cancelledBy($ctx) === $sid) {
            return $this->cancel($ctx, $sid);
        }

        if (SaveRadar::wasSaved($ctx, $sid)) {
            return SaveRadar::afterSave($ctx, $sid);
        }

        $conversation = $ctx->conversation()->current();
        $state = $conversation === null ? null : WizardState::fromConversation($conversation);

        if ($conversation === null || $state === null) {
            return StaleCallbackHandler::replies($ctx->locale);
        }

        $run = $this->run($ctx, $conversation);

        if ($ctx->ledgerRowId !== null && $state->row !== null && $state->row >= $ctx->ledgerRowId) {
            return $state->row === $ctx->ledgerRowId ? $this->replay($run, $conversation, $state) : [new SilentAnswer];
        }

        if ($op === 'cx' && $value === null) {
            return $this->cancel($ctx, $sid);
        }

        try {
            if ($op !== 'bk' && ! in_array($op, $this->step($state)->ops(), true)) {
                return $this->ofShownStep($state, $op) ? $this->rerender($run, $conversation, $state) : StaleCallbackHandler::replies($ctx->locale);
            }

            if ($op === 'sv') {
                return $value === null && $this->saves($conversation, $state)
                    ? $this->saver->save($run, $conversation, $state)
                    : StaleCallbackHandler::replies($ctx->locale);
            }

            $transition = $op === 'bk' && $value === null ? $this->back($state) : $this->step($state)->handle($op, $value, $state, $run);

            return $this->apply($run, $conversation, $state, $transition);
        } catch (FilterRejected) {
            return StaleCallbackHandler::replies($ctx->locale);
        } catch (SourceUnavailable) {
            Log::warning('bot.wizard.source_unavailable', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);

            return [new Toast(BotText::plain('common.source_unavailable', [], $ctx->locale))];
        }
    }

    /**
     * Applies a transition of a press and answers it: the target step rendered into the wizard message, silently.
     *
     * @return list<Reply>
     */
    public function apply(WizardRun $run, Conversation $conversation, WizardState $state, Transition $transition): array
    {
        $message = $transition->kind === Transition::STALE ? null : $this->commit($run, $conversation, $state, $transition);

        return $message === null ? StaleCallbackHandler::replies($run->locale) : $this->edit($run, $conversation, $message);
    }

    /**
     * Moves the state to the transition's step, renders it and saves state and ledger row in one write; null when
     * another conversation replaced this one meanwhile. The caller sends the result (an edit, or for `newMessage()` a
     * new message).
     *
     * @throws SourceUnavailable
     */
    public function commit(WizardRun $run, Conversation $conversation, WizardState $state, Transition $transition): ?WizardMessage
    {
        $state->step = match ($transition->kind) {
            Transition::STAY => $state->step,
            Transition::TO => $transition->target ?? $state->step,
            default => $this->after($state),
        };

        if ($state->returnTo !== null && $state->step === $state->returnTo) {
            $state->snapshot = null;

            if ($state->mode === 'edit_step') {
                $state->mode = 'create';
                $state->returnTo = null;
            }
        }

        $state->note = $transition->note;
        $state->row = $run->ctx->ledgerRowId;
        $state->outcome = $transition->kind === Transition::NEW_MESSAGE ? 'n' : 'e';
        $rendered = $this->render($run, $state);
        $state->writeTo($conversation);

        return $run->ctx->conversation()->update($conversation) ? $rendered : null;
    }

    /**
     * The step's message: the frame and the step's own view with Back · Cancel, or the end step's view. Records the
     * lists a press of it is resolved against.
     *
     * @throws SourceUnavailable
     */
    public function render(WizardRun $run, WizardState $state): WizardMessage
    {
        if ($state->step === StepGraph::END || $this->graph->screen($state->step) !== null) {
            $end = $this->graph->screen($state->step) ?? $this->graph->end() ?? throw new LogicException('The wizard has no end step: the review lands with WP-54 part B.');
            $view = $end->render($state, $run);

            return new WizardMessage(WizardFrame::paragraphs($view->lines), $view->keyboard);
        }

        $view = $this->step($state)->render($state, $run);
        $keyboard = $view->keyboard->row();

        if ($state->awaiting !== null || $state->mode !== 'create' || $this->graph->previous($state, $state->step) !== null) {
            $keyboard->callback(BotText::plain('buttons.back', [], $run->locale), $run->data('bk'));
        }

        $keyboard->callback(BotText::plain('wizard.cancel', [], $run->locale), $run->data('cx'));
        $lines = $state->note === null ? $view->lines : [...$view->lines, BotText::get($state->note, [], $run->locale)];
        $lines = [...$lines, ...$state->notes];

        if (! $view->framed) {
            return new WizardMessage(WizardFrame::paragraphs($lines), $keyboard);
        }

        $context = $state->filters === null ? null : WizardFrame::context($state->filters, $state->isAnswered('object'), $run->locale);

        return new WizardMessage(WizardFrame::message($this->graph->position($state, $state->step), $state->mode === 'edit_radar', $context, $lines, $run->locale), $keyboard);
    }

    public function run(BotContext $ctx, Conversation $conversation): WizardRun
    {
        $context = new SourceContext($ctx->locale, app(SettingsService::class)->get($ctx->user)->currency->value, $ctx->user);

        return new WizardRun($ctx, $conversation->sid, WizardReference::for($context), $this->graph, $this->normaliser, $context);
    }

    public function graph(): StepGraph
    {
        return $this->graph;
    }

    /** The step that follows the current one: the next shown step, or in an edit mode the step the edit returns to. */
    public function after(WizardState $state): string
    {
        if ($state->mode !== 'create' && $state->returnTo !== null) {
            return $state->returnTo;
        }

        return $this->graph->next($state, $state->step);
    }

    /**
     * A press answered silently and the wizard message edited (`04` §4.3).
     *
     * @return list<Reply>
     */
    private function edit(WizardRun $run, Conversation $conversation, WizardMessage $message): array
    {
        return [new SilentAnswer, new EditMessage($message->text, $message->keyboard, $conversation->messageId ?? $run->ctx->messageId)];
    }

    /**
     * What a retried ledger row answers: the state it left, rendered again.
     *
     * @return list<Reply>
     */
    private function replay(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        try {
            return $this->rerender($run, $conversation, $state);
        } catch (SourceUnavailable) {
            return [new Toast(BotText::plain('common.source_unavailable', [], $run->locale))];
        }
    }

    /**
     * The current step rendered again into the wizard message, silently, its state unchanged but for what the render
     * records (the lists a press is resolved against, the review's offered relax codes), which is saved with it — only
     * when the render changed it, so a re-render neither moves the conversation's time nor extends its life.
     *
     * @return list<Reply>
     *
     * @throws SourceUnavailable
     */
    private function rerender(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $message = $this->render($run, $state);
        $before = $conversation->toArray();
        $state->writeTo($conversation);

        if ($conversation->toArray() !== $before) {
            $run->ctx->conversation()->update($conversation);
        }

        return $this->edit($run, $conversation, $message);
    }

    /** Whether the operation belongs to a step the branch shows: a second tap on a button the wizard already left. */
    private function ofShownStep(WizardState $state, string $op): bool
    {
        foreach ([...$this->graph->shown($state), ...($this->graph->end() === null ? [] : [$this->graph->end()]), ...$this->graph->screens()] as $step) {
            if (in_array($op, $step->ops(), true)) {
                return true;
            }
        }

        return false;
    }

    private function back(WizardState $state): Transition
    {
        if ($state->awaiting !== null) {
            $state->awaiting = null;

            return Transition::stay();
        }

        if ($state->mode !== 'create' && $state->returnTo !== null) {
            $state->restoreSnapshot();

            return Transition::to($state->returnTo);
        }

        $previous = $this->graph->previous($state, $state->step);

        return $previous === null ? Transition::stale() : Transition::to($previous);
    }

    /**
     * Cancel (BOT-050): the conversation is forgotten and the message becomes TXT-BOT-026 without a keyboard. The row is
     * remembered first, so a retry of it — the conversation already gone — answers the same.
     *
     * @return list<Reply>
     */
    private function cancel(BotContext $ctx, string $sid): array
    {
        $conversation = $ctx->conversation()->current();

        if ($ctx->ledgerRowId !== null) {
            Cache::put('bot:wz:cx:'.$ctx->ledgerRowId, $sid, self::ROW_SECONDS);
        }

        $own = $conversation !== null && hash_equals($conversation->sid, $sid);

        if ($own) {
            $ctx->conversation()->forget();
        }

        $messageId = $own ? $conversation->messageId : null;
        $radar = $own && $conversation->kind === ConversationKind::WizardEdit && $conversation->editRadar !== null && Config::get('bot.dev030') === true
            ? $ctx->user->radars()->find($conversation->editRadar)
            : null;

        if ($radar instanceof Radar) {
            return [new SilentAnswer, SubsCommand::card($ctx, $radar, $messageId ?? $ctx->messageId)];
        }

        return [new SilentAnswer, new EditMessage(WizardFrame::text('wizard.cancelled', $ctx->locale), null, $messageId ?? $ctx->messageId)];
    }

    /** The `sid` this ledger row cancelled, if it did. */
    private function cancelledBy(BotContext $ctx): ?string
    {
        $sid = $ctx->ledgerRowId === null ? null : Cache::get('bot:wz:cx:'.$ctx->ledgerRowId);

        return is_string($sid) ? $sid : null;
    }

    private function step(WizardState $state): Step
    {
        return $this->graph->step($state->step) ?? ($state->step === StepGraph::END ? $this->graph->end() : null) ?? $this->graph->screen($state->step)
            ?? throw new LogicException("The wizard has no step {$state->step}.");
    }

    /**
     * Whether `sv` saves this conversation: a new radar's review (`WizardNew` in `create`), or the edit screen of a saved
     * radar (`WizardEdit` in `edit_radar`, WP-55). Anything else is an outdated button, never a new radar.
     */
    private function saves(Conversation $conversation, WizardState $state): bool
    {
        return ($conversation->kind === ConversationKind::WizardNew && $state->mode === 'create')
            || ($conversation->kind === ConversationKind::WizardEdit && $state->mode === 'edit_radar' && $state->step === EditScreenStep::KEY);
    }
}
