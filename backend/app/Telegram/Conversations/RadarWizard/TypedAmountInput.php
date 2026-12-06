<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Exceptions\Sources\SourceUnavailable;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Rendering\WizardFrame;
use App\Telegram\Rendering\WizardMessage;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The awaited input `amount` of the wizard (WP-54; BOT-042, BOT-043, BR-BOT-035, BR-BOT-051): while the budget step
 * waits for a typed amount, every message of the user comes here instead of the free-text parsing.
 *
 * - A number (`AmountParser`, at most `bot.amount.max_usd`): the prompt loses its keyboard, `price_max` is set through
 *   the normaliser, and the next step (in an edit mode the step the edit returns to) arrives as a **new** message,
 *   which the wizard edits from then on.
 * - Anything else — a text, a voice, a photo, a contact: a **new** message TXT-BOT-022 each time, and the wait goes on
 *   (legacy, LB-BOT-018). `bot.dev029` (off) widens the formats only: its single error message edited in place needs
 *   the id of the sent error, which the responder does not hand back, and its command and search-phrase exits need
 *   the router and the free text of WP-55.
 *
 * The text itself is never stored (BR-BOT-055). Once per ledger row: the row and its outcome are saved with the state,
 * so a retry answers what the first run decided (the router routes a retried row to the same input).
 */
final class TypedAmountInput implements MessageHandler
{
    public function __construct(private readonly Wizard $wizard) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        $conversation = $ctx->conversation()->current();
        $state = $conversation === null ? null : WizardState::fromConversation($conversation);

        if ($conversation === null || $state === null) {
            return [];
        }

        $run = $this->wizard->run($ctx, $conversation);

        if ($ctx->ledgerRowId !== null && $state->row !== null && $state->row >= $ctx->ledgerRowId) {
            return $state->row === $ctx->ledgerRowId ? $this->replay($run, $conversation, $state) : [];
        }

        if ($state->awaiting !== 'amount') {
            return [];
        }

        $text = $update->text();
        $amount = $text === null ? null : AmountParser::parse($text, Config::integer('bot.amount.max_usd'), $run->flag('dev029'));

        if ($amount === null) {
            return $this->refuse($run, $conversation, $state);
        }

        try {
            $run->change($state, static fn (array $draft): array => [...$draft, 'price_max' => $amount]);
            $state->answer('budget');
            $state->awaiting = null;
            $state->promptMessageId = $conversation->messageId;

            $message = $this->wizard->commit($run, $conversation, $state, Transition::newMessage());

            return $message === null ? [] : $this->send($conversation, $state, $message);
        } catch (SourceUnavailable) {
            Log::warning('bot.wizard.source_unavailable', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);

            return [new SendMessage(WizardFrame::text('common.source_unavailable', $ctx->locale))];
        }
    }

    /**
     * The prompt loses its keyboard and the step arrives as a new message, which the conversation edits from then on.
     *
     * @return list<Reply>
     */
    private function send(Conversation $conversation, WizardState $state, WizardMessage $message): array
    {
        $send = (new SendMessage($message->text, $message->keyboard))->forConversation($conversation);

        return $state->promptMessageId === null ? [$send] : [new EditKeyboard(null, $state->promptMessageId), $send];
    }

    /** @return list<Reply> */
    private function refuse(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $state->row = $run->ctx->ledgerRowId;
        $state->outcome = 'x';
        $state->writeTo($conversation);
        $run->ctx->conversation()->update($conversation);

        return [$this->error($run)];
    }

    /** @return list<Reply> */
    private function replay(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        if ($state->outcome === 'x') {
            return [$this->error($run)];
        }

        try {
            return $this->send($conversation, $state, $this->wizard->render($run, $state));
        } catch (SourceUnavailable) {
            return [new SendMessage(WizardFrame::text('common.source_unavailable', $run->locale))];
        }
    }

    /** TXT-BOT-022 as a new message, each time (legacy, LB-BOT-018). */
    private function error(WizardRun $run): Reply
    {
        return new SendMessage(WizardFrame::text('wizard.amount.invalid', $run->locale));
    }
}
