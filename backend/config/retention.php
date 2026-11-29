<?php

/*
|--------------------------------------------------------------------------
| Retention registry (WP-47)
|--------------------------------------------------------------------------
| Every table of the schema says how long its rows live: a `rule`, or `kept` with the reason. `RetentionRegistryTest`
| fails on a table in neither form (a monthly partition `<table>_y2026m11` of `config/partitions.php` counts as its
| parent). The periods are the proposals of task KV-BE-049 (DEC-12 open); changing one is a configuration change, and
| the public privacy texts rely on them.
|
| A rule: `action` — `delete` (the row), `null_columns` (its `columns` set to null, the row kept) or `drop_partition`;
| `column` and `days` — the age that triggers it (older than `days` days, by `column`); `executor` — the command that
| applies it. `privacy:purge-operational` (daily 04:30 Asia/Tashkent, one server) applies only the rules whose executor
| it is, `batch` rows at a time by the table's primary key `key` (the age columns of these rules have no index of their
| own: each batch walks the primary key from the last one); the others name the command that applies them, and
| `condition` says what else a row must meet.
*/

$own = 'privacy:purge-operational';
$whileUser = 'Kept while the user exists: the user\'s own list or state; the erasure (config/erasure.php) removes it.';

return [
    'batch' => 10_000,

    'tables' => [
        // Rules applied by privacy:purge-operational.
        'listing_votes' => ['rule' => ['action' => 'null_columns', 'columns' => ['detail'], 'column' => 'created_at', 'days' => 180, 'key' => 'id', 'executor' => $own]],
        'listing_refs' => ['rule' => ['action' => 'delete', 'column' => 'gone_at', 'days' => 90, 'key' => 'listing_number', 'executor' => $own]],

        // Rules applied by another command.
        'user_action_log' => ['rule' => ['action' => 'drop_partition', 'column' => 'created_at', 'days' => 180, 'executor' => 'partitions:drop-expired', 'condition' => 'A monthly partition goes once wholly older (config/partitions.php).']],
        'radar_outbox' => ['rule' => ['action' => 'delete', 'column' => 'sent_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'Sent or failed (`failed_at`) more than 30 days ago, or unsent and matched (`matched_at`) that long ago (delivery.outbox_retention_days).']],
        'radar_deliveries' => ['rule' => ['action' => 'null_columns', 'columns' => ['chat_id', 'message_id'], 'column' => 'delivered_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'The row itself is kept while the user exists (a listing is never sent twice); the erasure removes it.']],
        'radar_filter_sets' => ['rule' => ['action' => 'delete', 'column' => 'updated_at', 'days' => null, 'executor' => 'radar:prune', 'condition' => 'No active radar holds the set, an hour after its last write (FilterSetRegistry::prune()).']],
        'personal_access_tokens' => ['rule' => ['action' => 'delete', 'column' => 'expires_at', 'days' => 1, 'executor' => 'sanctum:prune-expired', 'condition' => 'A day after the token expired (routes/console.php, --hours=24).']],
        'telegram_updates' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 14, 'executor' => 'model:prune', 'condition' => 'TelegramUpdate::prunable() after telegram.updates_retention_days; nothing schedules model:prune yet, WP-50 adds it with the webhook.']],

        // The user's own data.
        'users' => ['kept' => $whileUser],
        'user_settings' => ['kept' => $whileUser],
        'access_grants' => ['kept' => $whileUser],
        'favorites' => ['kept' => $whileUser],
        'listing_views' => ['kept' => $whileUser],
        'hidden_listings' => ['kept' => $whileUser],
        'blocked_authors' => ['kept' => $whileUser],
        'found_answers' => ['kept' => $whileUser],
        'radars' => ['kept' => $whileUser],
        'radar_hide_rules' => ['kept' => 'Kept with its radar: deleted with it (foreign key, cascade).'],

        // Audit and aggregates without a user link.
        'erasure_requests' => ['kept' => 'The erasure ledger: no Telegram id; it keeps the block that survives an erasure (DEC-116) and the record of the erasure.'],
        'vote_decisions' => ['kept' => 'Audit of the vote crossings: counts and a listing number or pseudonymous author key, no user.'],
        'listing_marks' => ['kept' => 'An aggregate per listing number (rented), no user.'],
        'author_marks' => ['kept' => 'An aggregate per pseudonymous author key (realtor), no user.'],
        'source_flag_changes' => ['kept' => 'Audit of the source driver switches: an operator name, no user data.'],

        // Media (WP-00).
        'media_files' => ['kept' => 'Kept while a reference holds the file; the last reference\'s delete removes the row and its objects (WP-00).'],
        'media_file_references' => ['kept' => 'Kept while its holder keeps the file; the erasure removes a user\'s.'],

        // Intake (Phase 3, paused WIP).
        'sources' => ['kept' => 'The collectors\' registry: a handful of rows, no user data.'],
        'source_listings' => ['kept' => 'Intake WIP (Phase 3, ADR-0009): the listing pipeline that resumes the intake sets its retention with the listing PII rules of KV-BE-049.'],
        'intake_events' => ['kept' => 'Intake WIP (Phase 3, ADR-0009 keeps raw payloads): the package that resumes the intake sets its retention.'],
        'intake_requests' => ['kept' => 'Intake WIP (Phase 3): idempotency rows of collector pushes; the package that resumes the intake sets their retention.'],

        // Framework and dashboard tables: pruned by their own tool.
        'cache' => ['kept' => 'Pruned by its own tool: the cache store expires its entries (Redis in every environment, ADR-0005; the table is unused there).'],
        'cache_locks' => ['kept' => 'Pruned by its own tool: the database lock lottery of the cache store (unused with Redis, ADR-0005).'],
        'jobs' => ['kept' => 'Pruned by its own tool: the queue worker deletes a job when it ends (Redis queues in every environment, ADR-0005).'],
        'job_batches' => ['kept' => 'Pruned by its own tool: queue:prune-batches (no batches are used yet).'],
        'failed_jobs' => ['kept' => 'Pruned by its own tool: queue:prune-failed (Horizon trims its own failed list after 7 days, config/horizon.php).'],
        'sessions' => ['kept' => 'Pruned by its own tool: the database session driver\'s lottery (config/session.php) removes expired sessions.'],
        'password_reset_tokens' => ['kept' => 'Pruned by its own tool: auth:clear-resets (the frozen web UI only).'],
        'features' => ['kept' => 'Pennant\'s stored flags: a handful of global rows, no user data.'],
        'migrations' => ['kept' => 'The schema history.'],
        'pulse_entries' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'pulse_aggregates' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'pulse_values' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'telescope_entries' => ['kept' => 'Pruned by its own tool: telescope:prune (48 h where Telescope records, KV-BE-049).'],
        'telescope_entries_tags' => ['kept' => 'Pruned by its own tool: telescope:prune, with its entries.'],
        'telescope_monitoring' => ['kept' => 'Telescope\'s monitored tags: an operator\'s list, no user data.'],
    ],
];
