<?php

namespace App\Telegram\Keyboards;

use App\Services\Sources\Legacy\LegacyListingSource;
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
 * - `callLink()` (WP-53, `📞 Позвонить`) takes what `url()` takes, an `https` address under `/call/` on the call
 *   page's origin, or one on a legacy call link origin, always with a plain path (`callLinkAllowed()`) — the one
 *   extension of the allow-list (SEC-REQ-019);
 * - `webApp()` takes the Mini App's own address (`brand.miniapp_url`) or a path under it — the same scheme, host,
 *   port and path, with any query (`MiniAppUrl::listing()`, WP-52) — without a user part, a dot segment, a backslash,
 *   a control character or an encoded dot, slash or percent sign.
 *
 * `primary()`, `danger()` (the Bot API field `style`, since Bot API 9.4; a client without it shows a default button;
 * one style per button, a second throws) and `selected()` (the prefix `✅ `) change the last button added. Labels are
 * plain text (`BotText::plain()`).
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

    public function callLink(string $label, string $url): self
    {
        if (! self::callLinkAllowed($url)) {
            throw new InvalidArgumentException('A call link button takes an https address on the allow-list, the call page or a legacy call link host only.');
        }

        return $this->add($label, ['url' => $url]);
    }

    /**
     * Whether a call link may go into a button: an address `url()` takes, or an `https` address with a plain path (no
     * dot segment, no encoded dot, slash or percent sign, no backslash or control character) and without a user part
     * that is either under `/call/` on the call page's origin (`contacts.call_page_base`, else `app.url`) or on an
     * origin of `LegacyListingSource::linkOrigins()` — the links of a source that has only a link (Q-API-062), which the
     * legacy driver already checked against the same origins. The port is part of the origin (443 when none is named).
     */
    public static function callLinkAllowed(string $url): bool
    {
        if (! self::plainPath($url, pathOnly: true)) {
            return false;
        }

        if (Html::allowed($url)) {
            return true;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || ($parts['host'] ?? '') === '') {
            return false;
        }

        $origin = strtolower($parts['host']).':'.($parts['port'] ?? 443);
        $base = config('contacts.call_page_base') ?? config('app.url');
        $page = is_string($base) && str_starts_with(strtolower($base), 'https://') ? parse_url($base) : null;
        $pageOrigin = is_array($page) && ($page['host'] ?? '') !== '' ? strtolower($page['host']).':'.($page['port'] ?? 443) : null;

        return ($origin === $pageOrigin && str_starts_with($parts['path'] ?? '', '/call/'))
            || in_array($origin, LegacyListingSource::linkOrigins(), true);
    }

    public function webApp(string $label, string $url): self
    {
        $miniApp = Brand::miniAppUrl();

        if ($miniApp === null || ! self::underMiniApp($url, $miniApp) || ! Html::allowed($url) || ! self::plainPath($url)) {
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

    /** Whether the address has the Mini App's scheme, host and port, no user part, and its path or a path under it. */
    private static function underMiniApp(string $url, string $miniApp): bool
    {
        $parts = parse_url($url);
        $base = parse_url($miniApp);

        if (! is_array($parts) || ! is_array($base) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        foreach (['scheme', 'host', 'port'] as $key) {
            if (strtolower((string) ($parts[$key] ?? '')) !== strtolower((string) ($base[$key] ?? ''))) {
                return false;
            }
        }

        $path = rtrim($parts['path'] ?? '', '/');
        $root = rtrim($base['path'] ?? '', '/');

        return $path === $root || str_starts_with($path, $root.'/');
    }

    /**
     * Whether the address has no dot segment (`.`, `..`), no backslash, no control character or space (a client may drop
     * one and join `.\t.` into `..`), no encoded dot or slash (`%2e`, `%2f`, any case) and no encoded percent sign (`%25`,
     * so `%252e` cannot decode twice into a dot) — any of which could step out of the Mini App's path once decoded. With
     * `$pathOnly` (a call link, whose query never becomes a path: `?text=a%2Fb`), the encodings are looked for in the
     * path only.
     */
    private static function plainPath(string $url, bool $pathOnly = false): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if (preg_match('~\\\\|[\x00-\x20\x7f]~', $url) === 1 || preg_match('~%2[ef5]~i', $pathOnly ? $path : $url) === 1) {
            return false;
        }

        $segments = explode('/', $path);

        return ! in_array('.', $segments, true) && ! in_array('..', $segments, true);
    }

    private function style(string $style): self
    {
        $this->modify(function (array $button) use ($style): array {
            if (isset($button['style'])) {
                throw new LogicException('A button takes one style.');
            }

            return $button + ['style' => $style];
        });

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
