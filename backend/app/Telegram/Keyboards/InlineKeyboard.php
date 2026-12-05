<?php

namespace App\Telegram\Keyboards;

use App\Support\Brand;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\Html;
use InvalidArgumentException;
use LogicException;

/**
 * The builder of the bot's inline keyboards (WP-51, BR-BOT-003, BR-BOT-004). Each button is checked as it is added:
 *
 * - `callback()` takes data of the codec's grammar only (`k1:…`, at most 64 bytes), so every button the bot sends can
 *   be decoded when it is pressed;
 * - `url()` takes an `https` address on `Html`'s allow-list only (`t.me`, the Mini App's host, the site's host), never
 *   `http`, `tg://` or another host;
 * - `webApp()` takes the Mini App's own address (`brand.miniapp_url`) or a path under it.
 *
 * `primary()`, `danger()` (the Bot API field `style`, since Bot API 9.4; a client without it shows a default button)
 * and `selected()` (the prefix `✅ `) change the last button added. Labels are plain text (`BotText::plain()`).
 */
final class InlineKeyboard implements Keyboard
{
    public const string SELECTED = '✅ ';

    /** @var list<list<array<string, mixed>>> the finished rows */
    private array $rows = [];

    /** @var list<array<string, mixed>> the row being filled */
    private array $current = [];

    private ?int $maxPerRow = null;

    public static function make(): self
    {
        return new self;
    }

    public function row(): self
    {
        if ($this->current !== []) {
            $this->rows[] = $this->current;
            $this->current = [];
        }

        return $this;
    }

    public function maxPerRow(int $buttons): self
    {
        if ($buttons < 1) {
            throw new InvalidArgumentException('A row holds at least one button.');
        }

        $this->maxPerRow = $buttons;

        return $this;
    }

    public function callback(string $label, string $data): self
    {
        if (CallbackCodec::decode($data) === null) {
            throw new InvalidArgumentException('The callback data of a button is not the grammar k1 or is longer than 64 bytes.');
        }

        return $this->add($label, ['callback_data' => $data]);
    }

    public function url(string $label, string $url): self
    {
        if (! Html::allowed($url)) {
            throw new InvalidArgumentException('A link button takes an https address on the allow-list only.');
        }

        return $this->add($label, ['url' => $url]);
    }

    public function webApp(string $label, string $url): self
    {
        $miniApp = Brand::miniAppUrl();
        $base = $miniApp === null ? null : rtrim($miniApp, '/').'/';

        if ($base === null || ($url !== rtrim($base, '/') && ! str_starts_with($url, $base)) || ! Html::allowed($url)) {
            throw new InvalidArgumentException('A web app button takes the Mini App address only.');
        }

        return $this->add($label, ['web_app' => ['url' => $url]]);
    }

    public function primary(): self
    {
        return $this->style('primary');
    }

    public function danger(): self
    {
        return $this->style('danger');
    }

    /** Prefixes the last button with `✅ ` when the option it offers is the current one. */
    public function selected(bool $selected = true): self
    {
        $this->modify(fn (array $button): array => $selected ? ['text' => self::SELECTED.$button['text']] + $button : $button);

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->rows === [] && $this->current === [];
    }

    /** @return array{inline_keyboard: list<list<array<string, mixed>>>} */
    public function toArray(): array
    {
        return ['inline_keyboard' => $this->current === [] ? $this->rows : [...$this->rows, $this->current]];
    }

    /** @param  array<string, mixed>  $action */
    private function add(string $label, array $action): self
    {
        if (trim($label) === '') {
            throw new InvalidArgumentException('A button needs a label.');
        }

        if ($this->maxPerRow !== null && count($this->current) >= $this->maxPerRow) {
            $this->row();
        }

        $this->current[] = ['text' => $label] + $action;

        return $this;
    }

    private function style(string $style): self
    {
        $this->modify(fn (array $button): array => $button + ['style' => $style]);

        return $this;
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private function modify(callable $change): void
    {
        $row = $this->current !== [] ? $this->current : (array_pop($this->rows) ?? []);
        $button = array_pop($row);

        if ($button === null) {
            throw new LogicException('A modifier needs a button before it.');
        }

        $row[] = $change($button);

        if ($this->current !== []) {
            $this->current = $row;
        } else {
            $this->rows[] = $row;
        }
    }
}
