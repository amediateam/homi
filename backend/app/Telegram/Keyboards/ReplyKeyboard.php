<?php

namespace App\Telegram\Keyboards;

use InvalidArgumentException;

/**
 * The reply keyboard (WP-51, BR-BOT-005): only `/owner` uses one (WP-56), to ask for the user's own number through
 * `request_contact`; every other button of the bot is inline. `TelegramArchTest` allows it to the `/owner` handlers
 * only. It shows once and is resized; `remove()` takes it away.
 */
final class ReplyKeyboard implements Keyboard
{
    /** @var list<list<array<string, mixed>>> the finished rows */
    private array $rows = [];

    /** @var list<array<string, mixed>> the row being filled */
    private array $current = [];

    private bool $remove = false;

    public static function make(): self
    {
        return new self;
    }

    public static function remove(): self
    {
        $keyboard = new self;
        $keyboard->remove = true;

        return $keyboard;
    }

    public function requestContact(string $label): self
    {
        return $this->add($label, ['request_contact' => true]);
    }

    public function text(string $label): self
    {
        return $this->add($label, []);
    }

    public function row(): self
    {
        if ($this->current !== []) {
            $this->rows[] = $this->current;
            $this->current = [];
        }

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->remove) {
            return ['remove_keyboard' => true];
        }

        return [
            'keyboard' => $this->current === [] ? $this->rows : [...$this->rows, $this->current],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ];
    }

    /** @param  array<string, mixed>  $action */
    private function add(string $label, array $action): self
    {
        if ($this->remove || trim($label) === '') {
            throw new InvalidArgumentException('A reply button needs a label, and a removal holds no button.');
        }

        $this->current[] = ['text' => $label] + $action;

        return $this;
    }
}
