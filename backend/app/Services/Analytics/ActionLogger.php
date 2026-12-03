<?php

namespace App\Services\Analytics;

use App\Enums\Analytics\ActionChannel;
use App\Models\ActionLogEntry;
use App\Models\User;
use App\Services\Listings\PhoneMasker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use stdClass;
use Throwable;

/**
 * The one writer of the action log `user_action_log` (WP-47), shared by the Mini App's `POST /events`
 * (`EventIngest`), the contact disclosures (`RecordContactDisclosure`) and the bot (WP-58). It records what was
 * pressed, never what was written, through the catalogue `config('analytics.events')`:
 *
 * - a name outside the catalogue stores nothing (`record()` answers `false`);
 * - only the catalogue's keys of the name are kept (a dotted key reads a nested object and is stored nested); a value
 *   of the wrong type (`int` is a JSON integer, `bool` a JSON boolean), outside its enum or `null` is dropped, and a
 *   string is cut to its cap in characters;
 * - a string value that holds a phone number, an e-mail address, Telegram's launch data (`tgWebAppData`, `auth_date=`,
 *   `query_id=`, `user=`, `hash=`, `signature=`), a Telegram username (`@` and 5 to 32 letters, digits or `_`; HOMI
 *   stores no username, SEC-REQ-004, so any is dropped), the user's own Telegram id, a JWT (`eyJ` and two more dot-separated parts) or a Sanctum
 *   token (`<digits>|<40 or more characters>`) is dropped whatever its key, judged on the whole value before it is cut.
 *   Phones are found by `PhoneMasker`: a value it would change holds a number (or a link with digits), which is enough
 *   to drop it. An integer whose decimal form `PhoneMasker` reads as a phone is dropped too (listing numbers of up to
 *   eight digits and durations are not); booleans are never judged;
 * - `app_error` never stores `error.message` or `error.source` (they are not in the catalogue): its row keeps
 *   `error_fingerprint`, the first 16 hex digits of SHA-256 over `kind|name|message` of the error as received.
 *
 * `created_at` is the server's receipt time in UTC. The write runs in a transaction of its own — a savepoint inside a
 * caller's transaction — so a refused insert (on PostgreSQL a month without a partition fails with SQLSTATE 23514,
 * and the logger never creates partitions) rolls back only itself and never aborts the caller's work. A refused
 * write is logged with ids only (user, event name, exception class and SQLSTATE) and answers `false` (`0` rows).
 * `props` is written as a JSON object, `{}` when empty, as the column's default.
 */
final class ActionLogger
{
    /** The properties of `app_error` that make its fingerprint, in order. */
    private const array FINGERPRINT = ['error.kind', 'error.name', 'error.message'];

    /** Telegram's launch data and the marks of its query, wherever they stand in a value. */
    private const string LAUNCH_DATA = '/tgWebAppData|auth_date=|query_id=|user=|hash=|signature=/i';

    /** A Telegram username, a JWT or a Sanctum token (`<token id>|<secret>`). */
    private const string SECRETS = '/(?<![\w.@])@[a-z0-9_]{5,32}\b|eyJ[\w-]*\.[\w-]*\.[\w-]*|\d+\|[a-z0-9_]{40,}/i';

    /** An e-mail address. */
    private const string EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    /**
     * @param  array<string, mixed>  $props
     * @return bool false when the name is not in the catalogue, or the write was refused
     */
    public function record(User $user, ActionChannel $channel, string $name, array $props = [], ?CarbonImmutable $at = null): bool
    {
        $clean = $this->clean($name, $props, $user);

        if ($clean === null) {
            return false;
        }

        return $this->insert($user, [$this->row($user, $channel, $name, $clean, $at)]) === 1;
    }

    /**
     * Several events of one user in one INSERT; the names outside the catalogue are left out.
     *
     * @param  list<array{name: string, props?: array<string, mixed>}>  $events
     * @return int the rows written
     */
    public function recordMany(User $user, ActionChannel $channel, array $events): int
    {
        $at = CarbonImmutable::now();
        $rows = [];

        foreach ($events as $event) {
            $clean = $this->clean($event['name'], $event['props'] ?? [], $user);

            if ($clean !== null) {
                $rows[] = $this->row($user, $channel, $event['name'], $clean, $at);
            }
        }

        return $rows === [] ? 0 : $this->insert($user, $rows);
    }

    /**
     * What the log keeps of an event: its allow-listed properties and, for `app_error`, the fingerprint; `null` for a
     * name outside the catalogue. `ServerEvents` forwards exactly this. With the user, a string holding his Telegram id
     * is dropped too.
     *
     * @param  array<string, mixed>  $props
     * @return array{props: array<string, mixed>, error_fingerprint: string|null}|null
     */
    public function clean(string $name, array $props, ?User $user = null): ?array
    {
        $telegramId = $user?->telegram_user_id !== null ? (string) $user->telegram_user_id : null;
        $spec = self::catalogue()[$name] ?? null;

        if (! is_array($spec)) {
            return null;
        }

        $kept = [];

        foreach ($spec as $key => $rule) {
            if (! is_string($key) || ! is_array($rule)) {
                continue;
            }

            $value = self::read($props, $key);
            $value = $value === null ? null : self::typed($value, $rule, $telegramId);

            if ($value !== null) {
                Arr::set($kept, $key, $value);
            }
        }

        return ['props' => $kept, 'error_fingerprint' => $name === 'app_error' ? self::fingerprint($props) : null];
    }

    /** @return array<array-key, mixed> */
    private static function catalogue(): array
    {
        $events = Config::get('analytics.events');

        return is_array($events) ? $events : [];
    }

    /**
     * The value at a dotted key, read only through nested objects (never through a list).
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function read(array $props, string $key): mixed
    {
        $value = $props;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || array_is_list($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * The value as its rule keeps it, or `null` when it is dropped.
     *
     * @param  array<array-key, mixed>  $rule
     */
    private static function typed(mixed $value, array $rule, ?string $telegramId): int|bool|string|null
    {
        return match ($rule['type'] ?? null) {
            'int' => is_int($value) && ! self::phone((string) $value) ? $value : null,
            'bool' => is_bool($value) ? $value : null,
            'enum' => is_string($value) && is_array($rule['values'] ?? null) && in_array($value, $rule['values'], true) ? $value : null,
            'string' => is_string($value) && is_int($rule['max'] ?? null) ? self::text($value, $rule['max'], $telegramId) : null,
            default => null,
        };
    }

    /** A string cut to its cap, or `null` when it is empty, not UTF-8 or holds personal data. */
    private static function text(#[\SensitiveParameter] string $value, int $max, #[\SensitiveParameter] ?string $telegramId): ?string
    {
        if ($value === '' || preg_match('//u', $value) !== 1 || self::personal($value) || ($telegramId !== null && str_contains($value, $telegramId))) {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    /** Whether the text holds a phone number, an e-mail address, Telegram's launch data, a username or a secret. */
    private static function personal(#[\SensitiveParameter] string $value): bool
    {
        return preg_match(self::LAUNCH_DATA, $value) === 1
            || preg_match(self::EMAIL, $value) === 1
            || preg_match(self::SECRETS, $value) === 1
            || self::phone($value);
    }

    /** Whether `PhoneMasker` would mask something in the text: it holds a phone number. */
    private static function phone(#[\SensitiveParameter] string $value): bool
    {
        return PhoneMasker::mask($value) !== PhoneMasker::asciiDigits($value);
    }

    /**
     * The first 16 hex digits of SHA-256 over `kind|name|message` of the error as received (LB-DATA-015); a part that
     * is not a string counts as empty.
     *
     * @param  array<array-key, mixed>  $props
     */
    private static function fingerprint(#[\SensitiveParameter] array $props): string
    {
        $parts = array_map(fn (string $key): string => is_string($value = self::read($props, $key)) ? $value : '', self::FINGERPRINT);

        return substr(hash('sha256', implode('|', $parts)), 0, 16);
    }

    /**
     * @param  array{props: array<string, mixed>, error_fingerprint: string|null}  $clean
     * @return array<string, mixed>
     */
    private function row(User $user, ActionChannel $channel, string $name, array $clean, ?CarbonImmutable $at): array
    {
        return [
            'user_id' => $user->getKey(),
            'channel' => $channel->value,
            'name' => $name,
            'props' => json_encode($clean['props'] === [] ? new stdClass : $clean['props'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'error_fingerprint' => $clean['error_fingerprint'],
            'created_at' => ($at ?? CarbonImmutable::now())->utc()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * One INSERT in a savepoint; a refusal is logged with ids only.
     *
     * @param  non-empty-list<array<string, mixed>>  $rows
     */
    private function insert(User $user, array $rows): int
    {
        try {
            DB::transaction(fn (): bool => ActionLogEntry::query()->insert($rows));

            return count($rows);
        } catch (Throwable $e) {
            Log::error('The action log refused a write.', [
                'user_id' => $user->getKey(),
                'names' => array_values(array_unique(array_column($rows, 'name'))),
                'exception' => $e::class,
                'sqlstate' => $e instanceof PDOException ? $e->getCode() : null,
            ]);

            return 0;
        }
    }
}
