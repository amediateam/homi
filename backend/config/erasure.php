<?php

use App\Services\Privacy\Erasers\TelegramUpdatesEraser;

/*
|--------------------------------------------------------------------------
| Erasure (WP-47)
|--------------------------------------------------------------------------
| `App\Services\Privacy\ErasureService::erase()` deletes everything HOMI holds about one user in one transaction.
|
| - `subject_key` (`ERASURE_SUBJECT_KEY`): the HMAC key of the ledger's `subject_hash` (the Telegram id is never
|   stored). At least 32 bytes, its own per environment, never rotated without a plan: a new key makes every earlier
|   hash unmatchable, so the replay after a restore and the block that survives an erasure (DEC-116) stop finding their
|   subjects. Blank or shorter refuses an erasure and the replay outside `local` and `testing`, which fall back to a
|   fixed key that is no secret. Never logged.
| - `ledger_disk` (`ERASURE_LEDGER_DISK`, blank = `local`): the private disk of the ledger's copy outside the database
|   (`ErasureLedger`), which a restore of the database does not roll back; `privacy:replay-erasures --since=` repeats
|   its entries on a restored database. `ledger_path` is its directory there.
| - `tables`: the ordered registry. Each table names its strategy:
|   `delete` (rows where `column` is the user id), `recount` (`listing_votes` through `VoteService::forgetVoter()`, so a
|   mark that loses its majority goes), `tokens` (Sanctum tokens of the user's morph type), `references` (media
|   references of the user, reference-counted: a file no one else holds goes with its objects, WP-00), `custom` (the
|   `callback` class, a `Contracts\CustomEraser`) and `last` (the `users` row itself). The order is the lock order of
|   `erase()` after its first two locks (the user's outbox rows, then the user): `radar_outbox` first, as the radar
|   claim locks an outbox row before anything of the user. `radar_hide_rules` go with their radar (foreign key,
|   cascade). A table without a foreign key to `users` (`user_action_log`, `personal_access_tokens`,
|   `media_file_references`) is swept again by `PurgeLateActionRows`, `second_pass_seconds` after the erasure, for the
|   rows a write in flight added.
| - `allow`: the tables with a user link that the registry leaves alone, each with its reason.
|   `ErasureRegistryTest` fails when a table with `user_id`, `tokenable_id`, `owner_id` or a foreign key to `users` is
|   in neither list.
| - `transaction_attempts`: how often `erase()` runs its transaction when PostgreSQL aborts it for a deadlock (40P01)
|   or a serialization failure (40001).
| - `posthog_retry_days`: how long `RequestPostHogPersonDeletion` asks PostHog again before the status turns
|   `posthog_failed` and one operator alert is logged.
*/

$value = static function (string $key, mixed $default): mixed {
    $raw = env($key);

    return $raw === null || (is_string($raw) && trim($raw) === '') ? $default : $raw;
};

return [
    'subject_key' => (string) $value('ERASURE_SUBJECT_KEY', ''),

    'ledger_disk' => (string) $value('ERASURE_LEDGER_DISK', 'local'),
    'ledger_path' => 'erasure-ledger',

    'tables' => [
        'radar_outbox' => ['strategy' => 'delete', 'column' => 'user_id'],
        'radar_deliveries' => ['strategy' => 'delete', 'column' => 'user_id'],
        'radars' => ['strategy' => 'delete', 'column' => 'user_id'],
        'user_settings' => ['strategy' => 'delete', 'column' => 'user_id'],
        'access_grants' => ['strategy' => 'delete', 'column' => 'user_id'],
        'favorites' => ['strategy' => 'delete', 'column' => 'user_id'],
        'listing_views' => ['strategy' => 'delete', 'column' => 'user_id'],
        'hidden_listings' => ['strategy' => 'delete', 'column' => 'user_id'],
        'blocked_authors' => ['strategy' => 'delete', 'column' => 'user_id'],
        'listing_votes' => ['strategy' => 'recount'],
        'found_answers' => ['strategy' => 'delete', 'column' => 'user_id'],
        'user_action_log' => ['strategy' => 'delete', 'column' => 'user_id'],
        'personal_access_tokens' => ['strategy' => 'tokens'],
        'media_file_references' => ['strategy' => 'references'],
        'telegram_updates' => ['strategy' => 'custom', 'callback' => TelegramUpdatesEraser::class],
        'users' => ['strategy' => 'last'],
    ],

    'allow' => [
        'sessions' => 'Framework sessions of the frozen web UI (ADR-0002); a Telegram user has none, and `user_id` has no foreign key.',
        'media_files' => '`uploaded_by` is a foreign key with ON DELETE SET NULL: the row stays for its other holders without the user.',
    ],

    'second_pass_seconds' => 60,

    'transaction_attempts' => 3,

    'posthog_retry_days' => 7,
];
