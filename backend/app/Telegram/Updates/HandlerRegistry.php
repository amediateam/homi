<?php

namespace App\Telegram\Updates;

use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Handlers\Contracts\NonPrivateHandler;
use LogicException;

/**
 * Which class handles which update (WP-51), filled by `TelegramServiceProvider` and the packages that own the handlers
 * (WP-52 … WP-56). One command, one callback action and one message kind belong to exactly one handler: a second
 * registration throws, so a clash fails at boot. A registration marked `radar: true` is an entry into the radar wizard
 * or a radar screen; while `radar.creation_enabled` is off the router answers `bot.radar.soon` instead of calling it
 * (DEC-51); the two fallbacks take the mark too. `input()` takes the free-form input a conversation waits for (its
 * `awaiting`, for example `amount` of the wizard): a text, a voice, a contact or another message (WP-54) goes there
 * before the message handler of its kind.
 *
 * `blockFree: true` on a command or a callback action lets an operator-blocked user reach it (WP-56, security review
 * S2: the policy and the self-erasure — the rights to information and deletion do not depend on a block, and the block
 * survives the erasure, DEC-116); the per-user limits still apply. `label()` routes a text equal to a catalogue label
 * in any bot locale to a handler when no conversation input takes it, before the message handler of `Text` and before
 * the radar switch (WP-56 R1: `Отмена` of the `/owner` reply keyboard after the conversation expired).
 *
 * @phpstan-type Registration array{class: class-string, radar: bool}
 */
final class HandlerRegistry
{
    /** @var array<string, Registration> */
    private array $commands = [];

    /** @var array<string, Registration> */
    private array $callbacks = [];

    /** @var array<string, Registration> */
    private array $messages = [];

    /** @var array<string, Registration> by `<conversation kind>:<awaiting>` */
    private array $inputs = [];

    /** @var Registration|null */
    private ?array $commandFallback = null;

    /** @var Registration|null */
    private ?array $messageFallback = null;

    /** @var class-string<NonPrivateHandler>|null */
    private ?string $nonPrivate = null;

    /** @var array<string, true> by `command:<name>` and `callback:<action>` */
    private array $blockFree = [];

    /** @var array<string, class-string> by catalogue key */
    private array $labels = [];

    /** @param  class-string<CommandHandler>  $class */
    public function command(string $name, string $class, bool $radar = false, bool $blockFree = false): self
    {
        $this->guard(preg_match('/^[a-z_]{1,32}$/D', $name) === 1, "The command name {$name} is not [a-z_]{1,32}.");
        $this->guard(! isset($this->commands[$name]), "The command {$name} is registered twice.");
        $this->guard(! ($radar && $blockFree), "The command {$name} cannot be a radar entry and free of the block.");
        $this->commands[$name] = ['class' => $class, 'radar' => $radar];

        if ($blockFree) {
            $this->blockFree['command:'.$name] = true;
        }

        return $this;
    }

    /** @param  class-string<CommandHandler>  $class */
    public function commandFallback(string $class, bool $radar = false): self
    {
        $this->guard($this->commandFallback === null, 'The command fallback is registered twice.');
        $this->commandFallback = ['class' => $class, 'radar' => $radar];

        return $this;
    }

    /** @param  class-string<CallbackHandler>  $class */
    public function callback(string $action, string $class, bool $radar = false, bool $blockFree = false): self
    {
        $this->guard(preg_match('/^[a-z]{2,4}$/D', $action) === 1, "The callback action {$action} is not [a-z]{2,4}.");
        $this->guard(! isset($this->callbacks[$action]), "The callback action {$action} is registered twice.");
        $this->guard(! ($radar && $blockFree), "The callback action {$action} cannot be a radar entry and free of the block.");
        $this->callbacks[$action] = ['class' => $class, 'radar' => $radar];

        if ($blockFree) {
            $this->blockFree['callback:'.$action] = true;
        }

        return $this;
    }

    /** @param  class-string<MessageHandler>  $class */
    public function message(UpdateKind $kind, string $class, bool $radar = false): self
    {
        $this->guard(in_array($kind, [UpdateKind::Text, UpdateKind::Voice, UpdateKind::Contact, UpdateKind::OtherMessage, UpdateKind::ChatMember], true), "No message handler is taken for the kind {$kind->value}.");
        $this->guard(! isset($this->messages[$kind->value]), "The message kind {$kind->value} is registered twice.");
        $this->messages[$kind->value] = ['class' => $class, 'radar' => $radar];

        return $this;
    }

    /** @param  class-string<MessageHandler>  $class */
    public function input(ConversationKind $kind, string $awaiting, string $class, bool $radar = false): self
    {
        $this->guard(preg_match(Conversation::AWAITING, $awaiting) === 1, "The awaited input {$awaiting} is not [a-z_]{1,32}.");
        $this->guard(! isset($this->inputs[$kind->value.':'.$awaiting]), "The input {$awaiting} of {$kind->value} is registered twice.");
        $this->inputs[$kind->value.':'.$awaiting] = ['class' => $class, 'radar' => $radar];

        return $this;
    }

    /** @param  class-string<MessageHandler>  $class */
    public function messageFallback(string $class, bool $radar = false): self
    {
        $this->guard($this->messageFallback === null, 'The message fallback is registered twice.');
        $this->messageFallback = ['class' => $class, 'radar' => $radar];

        return $this;
    }

    /**
     * A text equal to the label `bot.<key>` in any bot locale goes to `$class` when no conversation input takes it.
     *
     * @param  class-string<MessageHandler>  $class
     */
    public function label(string $key, string $class): self
    {
        $this->guard(! isset($this->labels[$key]), "The label {$key} is registered twice.");
        $this->labels[$key] = $class;

        return $this;
    }

    /** @param  class-string<NonPrivateHandler>  $class */
    public function nonPrivate(string $class): self
    {
        $this->guard($this->nonPrivate === null, 'The non-private handler is registered twice.');
        $this->nonPrivate = $class;

        return $this;
    }

    /** @return Registration|null */
    public function commandFor(string $name): ?array
    {
        return $this->commands[$name] ?? null;
    }

    /** @return Registration|null */
    public function commandFallbackFor(): ?array
    {
        return $this->commandFallback;
    }

    /** @return Registration|null */
    public function callbackFor(string $action): ?array
    {
        return $this->callbacks[$action] ?? null;
    }

    /** @return list<string> */
    public function callbackActions(): array
    {
        return array_keys($this->callbacks);
    }

    /**
     * Registrations marked `radar: true` (DEC-51), as `<slot>:<key>`.
     *
     * @return list<string>
     */
    public function radarMarked(): array
    {
        $marked = [];

        foreach ($this->commands as $name => $registration) {
            if ($registration['radar']) {
                $marked[] = 'command:'.$name;
            }
        }

        if (($this->commandFallback['radar'] ?? false) === true) {
            $marked[] = 'command_fallback';
        }

        foreach ($this->callbacks as $action => $registration) {
            if ($registration['radar']) {
                $marked[] = 'callback:'.$action;
            }
        }

        foreach ($this->inputs as $key => $registration) {
            if ($registration['radar']) {
                $marked[] = 'input:'.$key;
            }
        }

        foreach ($this->messages as $kind => $registration) {
            if ($registration['radar']) {
                $marked[] = 'message:'.$kind;
            }
        }

        if (($this->messageFallback['radar'] ?? false) === true) {
            $marked[] = 'message_fallback';
        }

        return $marked;
    }

    /** @return Registration|null */
    public function messageFor(UpdateKind $kind): ?array
    {
        return $this->messages[$kind->value] ?? null;
    }

    /** @return Registration|null */
    public function inputFor(ConversationKind $kind, string $awaiting): ?array
    {
        return $this->inputs[$kind->value.':'.$awaiting] ?? null;
    }

    /** @return Registration|null */
    public function messageFallbackFor(): ?array
    {
        return $this->messageFallback;
    }

    /** Whether an operator-blocked user reaches the command (`blockFree`). */
    public function commandIsBlockFree(string $name): bool
    {
        return isset($this->blockFree['command:'.$name]);
    }

    /** Whether an operator-blocked user reaches the callback action (`blockFree`). */
    public function callbackIsBlockFree(string $action): bool
    {
        return isset($this->blockFree['callback:'.$action]);
    }

    /** @return array<string, class-string> the label routes by catalogue key */
    public function labels(): array
    {
        return $this->labels;
    }

    /** @return class-string<NonPrivateHandler>|null */
    public function nonPrivateClass(): ?string
    {
        return $this->nonPrivate;
    }

    /**
     * Whether no handler at all is registered — the state of the bot at the end of WP-51, in which the router sends no
     * message of its own (no `slow_down`, no failure notice, no outdated-button alert), so the bot stays silent until a
     * package registers its handlers.
     */
    public function isEmpty(): bool
    {
        return $this->commands === [] && $this->callbacks === [] && $this->messages === [] && $this->inputs === []
            && $this->commandFallback === null && $this->messageFallback === null && $this->nonPrivate === null
            && $this->labels === [];
    }

    private function guard(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new LogicException($message);
        }
    }
}
