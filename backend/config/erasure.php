<?php

use App\Services\Privacy\Erasers\BotNoticeEraser;
use App\Services\Privacy\Erasers\ContactRequestEraser;
use App\Services\Privacy\Erasers\OwnerListingEraser;
use App\Services\Privacy\Erasers\OwnerSeekerBlockEraser;
use App\Services\Privacy\Erasers\SupportThreadEraser;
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
|   rows a write in flight added, and once more `media.presign_minutes` + 1 minutes after it for the raw uploads of a
|   presigned PUT still in flight; both passes also delete Telescope's `Auth:<id>` tags of the user. `sessions` are the
|   framework sessions of the frozen web UI (no foreign key).
|   `contact_requests` (WP-85) go by `seeker_id` and by `owner_id`, before `owner_listings`; `owner_seeker_blocks` by
|   `owner_id` and by `seeker_id`. `bot_notices` (WP-89) come before them: the user's rows go, except the `erasing`
|   tombstones of the seekers' texts in owners' chats, which outlive both users until the edit lands (P18).
| - `allow`: the stores with a user link that the registry leaves alone, each with its reason and how it ages out
|   (`horizon` is Redis, not a table), and the tables without a user link that are exempt by name (`llm_calls`,
|   WP-55). `ErasureRegistryTest` fails when a table with `user_id`, `tokenable_id`, `owner_id`, `telegram_user_id`,
|   `telegram_id`, `chat_id`, `analytics_distinct_id`, `distinct_id` or a foreign key to `users` is in neither list.
| - `transaction_attempts`: how often `erase()` runs its transaction when PostgreSQL aborts it for a deadlock (40P01)
|   or a serialization failure (40001).
| - `seeker_block_days`: how long an owner's block of a seeker holds after the seeker's erasure (`ErasedSeekerLimits`),
|   the window DEC-125 gives the number of such marks (`owner.requests.agent_alert.days`).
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
        'user_attributions' => ['strategy' => 'delete', 'column' => 'user_id'],
        'ad_clicks' => ['strategy' => 'delete', 'column' => 'user_id'],
        'bot_digest_snapshots' => ['strategy' => 'delete', 'column' => 'user_id'],
        'broadcast_recipients' => ['strategy' => 'delete', 'column' => 'user_id'],
        'bot_listing_messages' => ['strategy' => 'delete', 'column' => 'user_id'],
        'user_settings' => ['strategy' => 'delete', 'column' => 'user_id'],
        'owner_verifications' => ['strategy' => 'delete', 'column' => 'user_id'],
        'access_grants' => ['strategy' => 'delete', 'column' => 'user_id'],
        'favorites' => ['strategy' => 'delete', 'column' => 'user_id'],
        'listing_views' => ['strategy' => 'delete', 'column' => 'user_id'],
        'hidden_listings' => ['strategy' => 'delete', 'column' => 'user_id'],
        'blocked_authors' => ['strategy' => 'delete', 'column' => 'user_id'],
        'listing_votes' => ['strategy' => 'recount'],
        'found_answers' => ['strategy' => 'delete', 'column' => 'user_id'],
        'sessions' => ['strategy' => 'delete', 'column' => 'user_id'],
        'user_action_log' => ['strategy' => 'delete', 'column' => 'user_id'],
        'personal_access_tokens' => ['strategy' => 'tokens'],
        'media_file_references' => ['strategy' => 'references'],
        'support_threads' => ['strategy' => 'custom', 'callback' => SupportThreadEraser::class],
        'telegram_updates' => ['strategy' => 'custom', 'callback' => TelegramUpdatesEraser::class],
        'owner_waitlist' => ['strategy' => 'delete', 'column' => 'user_id'],
        // BotNoticeEraser locks both sides of the user's requests, redacts their notices and keeps the tombstones.
        // ContactRequestEraser deletes those requests after the redaction.
        'bot_notices' => ['strategy' => 'custom', 'callback' => BotNoticeEraser::class],
        'contact_requests' => ['strategy' => 'custom', 'callback' => ContactRequestEraser::class],
        'owner_seeker_blocks' => ['strategy' => 'custom', 'callback' => OwnerSeekerBlockEraser::class],
        // Only the rows of the user as the blocking owner: those kept under his own hash as a seeker end by expires_at.
        'erased_seeker_limits' => ['strategy' => 'delete', 'column' => 'owner_id'],
        'request_blocks' => ['strategy' => 'delete', 'column' => 'user_id'],
        'owner_listings' => ['strategy' => 'custom', 'callback' => OwnerListingEraser::class],
        'users' => ['strategy' => 'last'],
    ],

    'allow' => [
        'support_relays' => 'Deleted with the thread by foreign-key cascade; the support eraser explicitly clears relays of a minimized blocked thread.',
        'support_operators' => 'Configured staff identities, separate from support users; telegram:support status --prune removes departures.',
        'media_files' => '`uploaded_by` is a foreign key with ON DELETE SET NULL: the row stays for its other holders without the user.',
        'pulse_entries' => 'Pulse\'s user cards (UserRequests, UserJobs) key rows by the internal user id only, which links to nothing once the user is gone; Pulse trims them after pulse.ingest.trim.keep (7 days).',
        'failed_jobs' => 'A failed job\'s payload may hold the internal user id (CapturePostHogEvents, PurgeLateActionRows), never a Telegram or an analytics id; queue:prune-failed deletes it after 7 days (routes/console.php).',
        'telescope_entries' => 'Telescope\'s entries (failed jobs, exceptions, scheduled tasks; everything only in local) may hold the internal user id only; telescope:prune deletes them after 48 hours (routes/console.php), and the later erasure passes delete their Auth:<id> tags.',
        'llm_calls' => 'Exempt: the language-model gateway\'s call log (WP-55) has no user link and no text — task, provider, model, a hash of the masked input, tokens, cost and outcome; privacy:purge-operational deletes it after 180 days (config/retention.php).',
        'horizon' => 'Not a table: Horizon\'s recent (1 hour) and failed (7 days) job payloads in Redis (config/horizon.php trim) may hold the internal user id only, and age out there.',
    ],

    'second_pass_seconds' => 60,

    'transaction_attempts' => 3,

    'seeker_block_days' => 30,

    'posthog_retry_days' => 7,
];
