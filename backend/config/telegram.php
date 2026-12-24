<?php

/*
|--------------------------------------------------------------------------
| Telegram Bot (master prompt §8, module Bot)
|--------------------------------------------------------------------------
|
| One bot per environment (dev / staging / production — ADR-0011). The token and
| the webhook secret come from the environment only and are never logged.
| Webhook flow: Telegram → hook.* vhost → verify secret → dedup (bot_id, update_id)
| → durable `telegram` queue (the support bot: `telegram-support`) → ProcessTelegramUpdateJob.
|
*/

$webhookUrl = env('TELEGRAM_WEBHOOK_URL');
$webhookHost = is_string($webhookUrl) ? parse_url(trim($webhookUrl), PHP_URL_HOST) : null;
$maxConnections = env('TELEGRAM_WEBHOOK_MAX_CONNECTIONS');
$maxConnections = is_string($maxConnections)
    ? filter_var($maxConnections, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]])
    : false;
$maxConnections = is_int($maxConnections) ? $maxConnections : 40;
$globalSendRate = env('TELEGRAM_SEND_RATE_GLOBAL');
$globalSendRate = is_string($globalSendRate) && preg_match('/^[+-]?\d+$/D', trim($globalSendRate)) === 1
    ? max(1, min(28, (int) $globalSendRate))
    : 25;
/**
 * Parses a comma-separated list of positive Telegram ids, dropping anything invalid and deduplicating.
 *
 * @return list<int>
 */
$positiveIdList = static function (mixed $raw): array {
    $ids = [];

    foreach (explode(',', is_string($raw) ? $raw : '') as $part) {
        if (preg_match('/^\s*([1-9]\d{0,18})\s*$/D', $part, $match) === 1 && filter_var($match[1], FILTER_VALIDATE_INT) !== false) {
            $ids[] = (int) $match[1];
        }
    }

    return array_values(array_unique($ids));
};

return [
    'profile_sync_allowed' => env('TELEGRAM_PROFILE_SYNC_ALLOWED', false) === true,

    'profile_protected_usernames' => [],

    'bot' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'username' => env('TELEGRAM_BOT_USERNAME'),
    ],

    // The Mini App's launch data (WP-40, SEC-REQ-001 … 003): `max_age` is the window in seconds in which a signed
    // `initData` is accepted (a blank or non-positive value means the default); `max_exchanges` is how many times one
    // value may be exchanged for a token inside that window.
    'initdata' => [
        'max_age' => max(0, (int) env('TELEGRAM_INITDATA_MAX_AGE')) ?: 3600,
        'max_exchanges' => 20,
    ],

    // The public name of HOMI's support account, shown by the Mini App (`GET /api/v1/reference`, WP-11).
    'support' => [
        'username' => env('TELEGRAM_SUPPORT_USERNAME'),
        'token' => env('TELEGRAM_SUPPORT_BOT_TOKEN'),
        'webhook_url' => env('TELEGRAM_SUPPORT_WEBHOOK_URL'),
        'webhook_secret' => env('TELEGRAM_SUPPORT_WEBHOOK_SECRET'),
        'webhook_secret_previous' => env('TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS'),
        'secret_rotated_at' => env('TELEGRAM_SUPPORT_WEBHOOK_SECRET_ROTATED_AT'),
        'operator_ids' => $positiveIdList(env('TELEGRAM_SUPPORT_OPERATOR_IDS')),
        'operator_locale' => 'ru',
        'limits' => ['user_messages_per_hour' => 20],
        'header_gap_minutes' => 30,
        'receipt_gap_hours' => 12,
        // The support bot's updates have their own queue and supervisor (WP-59, Y15), so they neither wait behind the
        // main bot's updates nor hold them up. No env name.
        'queue' => 'telegram-support',
    ],

    'webhook' => [
        'url' => env('TELEGRAM_WEBHOOK_URL'),
        // The route `hooks.telegram` is bound to this host when the routes are registered (WP-50, SEC-031): the host of
        // TELEGRAM_WEBHOOK_URL, lower-cased; `hook.invalid` when the URL is blank or has no host, so an unconfigured
        // environment answers 404 on every host. A later `route:cache` needs the env present at cache time.
        'host' => is_string($webhookHost) && $webhookHost !== '' ? strtolower($webhookHost) : 'hook.invalid',
        // The `X-Telegram-Bot-Api-Secret-Token` of `setWebhook`. Blank refuses every request (403).
        'secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        // Secret rotation: the previous secret is accepted for 300 s from TELEGRAM_WEBHOOK_SECRET_ROTATED_AT (ISO 8601,
        // UTC), and never when that time is blank, unreadable or in the future.
        'secret_previous' => env('TELEGRAM_WEBHOOK_SECRET_PREVIOUS'),
        'secret_rotated_at' => env('TELEGRAM_WEBHOOK_SECRET_ROTATED_AT'),
        'secret_rotation_window' => 300,
        // The `max_connections` of `setWebhook`: 1 to 100 (the Bot API's range); blank, not a whole number or outside it
        // means Telegram's default, 40.
        'max_connections' => $maxConnections,
        // The update types the bot subscribes to with `setWebhook`; the ledger ignores any other type (SEC-030).
        'allowed_updates' => [
            'message',
            'callback_query',
            'my_chat_member',
        ],
        // Requests per minute per bot and client address (the `telegram-webhook` limiter).
        'rate_limit' => 3000,
        // Server hosts a developer's `telegram:webhook set` must never point a bot at.
        'protected_hosts' => [
            'hook.homi.uz',
            'hook.staging.homi.uz',
        ],
        // Telegram caps updates at 1 MB; nginx enforces client_max_body_size as well (413 above it).
        'max_body_bytes' => 1024 * 1024,
    ],

    'http' => [
        // A bare origin (WP-43, `TelegramClient`): `https` (plain `http` only in local and testing), a host and an
        // optional port, no user, path, query or fragment; anything else fails closed before the token is sent.
        'base_url' => env('TELEGRAM_API_BASE_URL', 'https://api.telegram.org'),
        // One request's timeout; the client never lets it exceed `retry_budget`.
        'timeout' => (int) env('TELEGRAM_HTTP_TIMEOUT', 15),
        'connect_timeout' => (int) env('TELEGRAM_HTTP_CONNECT_TIMEOUT', 5),
        // Attempts after the first: on a connection error or a 5xx for a method safe to repeat (`TelegramClient::
        // repeatable()`), on a 429 for any method when its wait fits; always within `retry_budget`.
        'retries' => 2,
        // The longest `retry_after` of a 429 the client (and an interactive reply) waits for; bulk senders send once and
        // release their job instead.
        'max_retry_after' => 5,
        // Seconds a call may take with its retries: a retry happens only when the time so far, its wait and a whole
        // request timeout fit, so a call ends within the 25 s of a job. 22 lets a 429 of 5 s be waited out after a
        // first attempt of up to 2 s (2 + 5 + 15).
        'retry_budget' => 22,
    ],

    'pacing' => [
        'global_per_second' => $globalSendRate,
        // The private-chat limit is one message per rolling second. Ignore other requested rates.
        'per_chat_per_second' => filter_var(env('TELEGRAM_SEND_RATE_PER_CHAT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1]]) ?: 1,
        'breaker_threshold' => 20,
        'breaker_open_seconds' => 60,
        'max_release_seconds' => 60,
    ],

    'broadcast_enabled' => filter_var(env('TELEGRAM_BROADCAST_ENABLED', false), FILTER_VALIDATE_BOOL),

    'queue' => 'telegram',

    // The update ledger `telegram_updates` (WP-50). `encryption_key` is its own key (`base64:` + 32 random bytes, never
    // APP_KEY): the stored payload is the redacted update encrypted with it, and a blank key refuses every store (5xx).
    // `processing_timeout` (seconds) is when a row left `processing` by a killed worker may be claimed again: above the
    // job's timeout (25 s), below the queue's retry_after (90 s).
    'updates' => [
        'encryption_key' => env('TELEGRAM_UPDATES_ENCRYPTION_KEY'),
        'processing_timeout' => 60,
    ],

    // Ledger rows are pruned this many days after they were received (model:prune, daily at 03:30 Tashkent). A blank,
    // zero, negative or anything but whole days (`7days`, `1e3`, `true`) means the default 14: a retention of 0 days
    // would prune rows before their job.
    'updates_retention_days' => (static function (mixed $raw): int {
        return is_string($raw) && preg_match('/^\s*0*[1-9]\d{0,4}\s*$/D', $raw) === 1 ? (int) trim($raw) : 14;
    })(env('TELEGRAM_UPDATES_RETENTION_DAYS')),

    // The pepper of `PhoneHmac` (WP-50, SEC-REQ-036): a shared contact's number is stored only as its HMAC-SHA-256 with
    // this value. At least 32 bytes, its own per environment; blank or shorter refuses every update (5xx).
    'phone_hmac_pepper' => env('PHONE_HMAC_PEPPER'),

    // The bot's counters and gauges (WP-50, KV-TG-059): `redis` keeps one hash per metric, `ops:metrics:<metric>` on
    // the default connection, for the endpoint of WP-70 and the checks of `homi-metrics`; `array` keeps them in memory
    // and is the driver of the test runs. No env name: the driver follows APP_ENV.
    'metrics' => [
        'driver' => env('APP_ENV') === 'testing' ? 'array' : 'redis',
    ],

    // The Telegram ids of the people who see the details of `/ping` (WP-52, SEC-REQ-011), from TELEGRAM_ADMIN_USER_IDS
    // (comma-separated; blank = nobody). Anything but a positive whole number is dropped, a repeat is kept once. Never
    // echoed or logged.
    'admin_user_ids' => $positiveIdList(env('TELEGRAM_ADMIN_USER_IDS')),

    // The bot's conversation state (WP-51): one conversation per user and bot under `bot:conv:{bot_id}:{user_id}`
    // in this cache store (`redis`; `array` in the test runs, no env name). `ttl` (seconds) is how long a conversation
    // lives after its last update, from TELEGRAM_CONVERSATION_TTL, at most a day (86 400); a blank, zero, negative,
    // larger or anything but whole seconds (`30m`, `1e3`) means the default 1 800.
    'conversation' => [
        'store' => env('APP_ENV') === 'testing' ? 'array' : 'redis',
        'ttl' => (static function (mixed $raw): int {
            return is_string($raw) && preg_match('/^\s*0*[1-9]\d{0,4}\s*$/D', $raw) === 1 && (int) trim($raw) <= 86400 ? (int) trim($raw) : 1800;
        })(env('TELEGRAM_CONVERSATION_TTL')),
    ],

    // The bot's artwork (WP-51, BOT-009, BOT-010). A sticker is `['set' => <public sticker set>, 'index' => <n>]`,
    // `['file' => 'resources/telegram/stickers/<name>.webp']` or null (none: the bot sends text only). Until HOMI's
    // artwork exists (Q-BOT-022) both stickers come from TELEGRAM_STICKER_SET when it is set — its first and second
    // sticker — and are null otherwise. The profile pictures are repository paths for the BotFather checklist of WP-58;
    // no Bot API call sets them.
    'assets' => (static function (mixed $set): array {
        $set = is_string($set) && trim($set) !== '' ? trim($set) : null;

        return [
            'stickers' => [
                'welcome' => $set === null ? null : ['set' => $set, 'index' => 0],
                'radar_saved' => $set === null ? null : ['set' => $set, 'index' => 1],
            ],
            'photos' => [
                'withdrawn' => ['file' => 'resources/telegram/photos/withdrawn.jpg'],
            ],
            'profile' => [
                'avatar' => null,
                'description_picture' => null,
            ],
        ];
    })(env('TELEGRAM_STICKER_SET')),

    // Listing photos of the bot's cards (WP-53, "Photos"). `upload` false (staging, production): Telegram is handed the
    // HOMI media address and fetches it itself. True (local machines, tests, CI, where Telegram cannot reach `*.homi.loc`):
    // the backend reads the bytes from the same address and uploads them. From TELEGRAM_MEDIA_UPLOAD; anything but a
    // true boolean word means false.
    'media' => [
        'upload' => filter_var(env('TELEGRAM_MEDIA_UPLOAD', false), FILTER_VALIDATE_BOOL),
    ],

];
