<?php

namespace App\Telegram\Replies;

use App\Telegram\Conversations\Conversation;
use App\Telegram\Keyboards\Keyboard;
use Closure;
use Illuminate\Support\HtmlString;

/**
 * A new message in the chat: `sendMessage` with `parse_mode` HTML; `silent` sends it without a notification, `replyTo`
 * as a reply to that message of the chat (sent anyway when that message is gone).
 *
 * `forConversation()` marks the message that starts a conversation: a command that begins one does not know the id of
 * the message it is about to send, so it calls `begin()` with a null message id (its buttons need the `sid` first), and
 * the responder writes the sent `message_id` into the current conversation while its `sid` is still this one.
 *
 * `whenSent()` adds a callback the responder calls with the sent `message_id` right after this message is sent — never
 * for a send a retry of the ledger row skips (WP-55: the poll «Нашли жильё?» records which message is its open poll).
 */
final readonly class SendMessage implements Reply
{
    public function __construct(
        public string|HtmlString $text,
        public ?Keyboard $keyboard = null,
        public bool $silent = false,
        public ?string $conversationSid = null,
        public ?int $replyTo = null,
        public ?Closure $sent = null,
    ) {}

    public function forConversation(Conversation $conversation): self
    {
        return new self($this->text, $this->keyboard, $this->silent, $conversation->sid, $this->replyTo, $this->sent);
    }

    /** @param  Closure(int): void  $callback  called with the sent message's id */
    public function whenSent(Closure $callback): self
    {
        return new self($this->text, $this->keyboard, $this->silent, $this->conversationSid, $this->replyTo, $callback);
    }
}
