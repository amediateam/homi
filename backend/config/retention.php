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
| it is, `batch` rows at a time along the index of the age column (each batch reads the keys `key` of the oldest due
| rows); the others name the command that applies them, and
| `condition` says what else a row must meet. `column` may list several columns: the first that is not null counts
| (`author_marks`: the last mark, else the creation — a lock row a recount holds before it marks has no mark time), and
| `prefix` limits a rule to the rows whose column starts with the value. `scheduled_by` names the package that will
| schedule an executor not scheduled yet (`routes/console.php`; a test checks that every other executor is scheduled).
*/

$own = 'privacy:purge-operational';
$whileUser = 'Kept while the user exists: the user\'s own list or state; the erasure (config/erasure.php) removes it.';

return [
    'batch' => 10_000,

    'tables' => [
        // Rules applied by privacy:purge-operational.
        'listing_votes' => ['rule' => ['action' => 'null_columns', 'columns' => ['detail'], 'column' => 'created_at', 'days' => 180, 'key' => 'id', 'executor' => $own]],
        'listing_refs' => ['rule' => ['action' => 'delete', 'column' => 'gone_at', 'days' => 90, 'key' => 'listing_number', 'executor' => $own]],
        // WP-44's rule (AM-138): the audit of the vote crossings 3 years (rule 10 of the security review), and a phone
        // author's mark 3 years after its last mark (WP-84's realtor check reads it), its lock rows without a time by
        // their creation. An unmark clears the mark's time, so such a row then counts from its creation.
        'vote_decisions' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 1095, 'key' => 'id', 'executor' => $own]],
        'author_marks' => ['rule' => ['action' => 'delete', 'column' => ['realtor_marked_at', 'created_at'], 'days' => 1095, 'key' => 'author_key', 'prefix' => ['column' => 'author_key', 'value' => 'phone:'], 'executor' => $own, 'condition' => 'Only phone: keys; legacy: and source: keys are kept.']],
        // WP-55: the language-model gateway's call log (no text, no user link), 180 days.
        'llm_calls' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 180, 'key' => 'id', 'executor' => $own]],
        // WP-57 G18: a broadcast's delivery rows (data minimisation, ЗРУ-547), 90 days; `broadcasts` stays kept.
        'broadcast_recipients' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 90, 'key' => 'id', 'executor' => $own, 'condition' => 'Erasure deletes the user\'s rows earlier.']],

        'support_relays' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 90, 'key' => 'id', 'executor' => $own]],

        // Rules applied by another command.
        'support_threads' => ['rule' => ['action' => 'delete', 'column' => ['last_user_message_at', 'last_operator_message_at'], 'days' => 180, 'executor' => 'telegram:support-prune', 'condition' => 'Closed threads inactive for 30 days, or open threads inactive for 180 days. Blocked threads expire after 12 months without messages.']],
        'support_operators' => ['kept' => 'Staff configuration. telegram:support status --prune removes rows outside the configured operator list.'],
        'user_action_log' => ['rule' => ['action' => 'drop_partition', 'column' => 'created_at', 'days' => 180, 'executor' => 'partitions:drop-expired', 'condition' => 'The longest a row lives, as the privacy texts promise: its monthly partition goes 145 days after the month ended (config/partitions.php).']],
        'radar_outbox' => ['rule' => ['action' => 'delete', 'column' => 'sent_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'Sent or failed (`failed_at`) more than 30 days ago, or unsent and matched (`matched_at`) that long ago (delivery.outbox_retention_days).']],
        'radar_deliveries' => ['rule' => ['action' => 'null_columns', 'columns' => ['chat_id', 'message_id'], 'column' => 'delivered_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'The row itself is kept while the user exists (a listing is never sent twice); the erasure removes it.']],
        'bot_digest_snapshots' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'Same delivery.outbox_retention_days window as bot_listing_messages. Erasure also deletes the snapshot.']],
        'bot_listing_messages' => ['rule' => ['action' => 'null_columns', 'columns' => ['chat_id', 'message_id'], 'column' => 'sent_at', 'days' => 30, 'executor' => 'radar:prune', 'condition' => 'As radar_deliveries (delivery.outbox_retention_days): the row stays, ids only, while the user exists; radar:prune also deletes `failed` rows three days after their send; the erasure removes a user\'s rows.']],
        'radar_filter_sets' => ['rule' => ['action' => 'delete', 'column' => 'updated_at', 'days' => null, 'executor' => 'radar:prune', 'condition' => 'No active radar holds the set, an hour after its last write (FilterSetRegistry::prune()).']],
        'personal_access_tokens' => ['rule' => ['action' => 'delete', 'column' => 'expires_at', 'days' => 1, 'executor' => 'sanctum:prune-expired', 'condition' => 'A day after the token expired (routes/console.php, --hours=24).']],
        'telegram_updates' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 14, 'executor' => 'model:prune', 'condition' => 'TelegramUpdate::prunable() after telegram.updates_retention_days; model:prune --model=App\\Models\\TelegramUpdate daily at 03:30 Tashkent (routes/console.php, WP-50).', 'scheduled_by' => 'WP-50']],
        'ad_clicks' => ['rule' => ['action' => 'delete', 'column' => 'clicked_at', 'days' => 7, 'executor' => 'model:prune', 'condition' => 'AdClick::prunable() after meta_ads.retention_days; model:prune --model=App\\Models\\AdClick hourly (routes/console.php, WP-63), whatever META_ADS_ENABLED says. Erasure deletes a linked click earlier.']],
        'failed_jobs' => ['rule' => ['action' => 'delete', 'column' => 'failed_at', 'days' => 7, 'executor' => 'queue:prune-failed', 'condition' => 'Daily, --hours=168 (routes/console.php); Horizon trims its own failed list after 7 days too (config/horizon.php).']],
        'job_batches' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 7, 'executor' => 'queue:prune-batches', 'condition' => 'Daily, --hours=168 (routes/console.php); no batches are used yet.']],
        'password_reset_tokens' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => null, 'executor' => 'auth:clear-resets', 'condition' => 'Daily (routes/console.php): the tokens past auth.passwords.users.expire (60 minutes; the frozen web UI only).']],
        'telescope_entries' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 2, 'executor' => 'telescope:prune', 'condition' => 'Daily, --hours=48 (routes/console.php, KV-BE-049).']],
        'telescope_entries_tags' => ['rule' => ['action' => 'delete', 'column' => 'telescope_entries.created_at', 'days' => 2, 'executor' => 'telescope:prune', 'condition' => 'With their entries (foreign key, cascade).']],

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
        'user_attributions' => ['kept' => 'The user\'s own record of where they came to the bot from; the erasure (config/erasure.php) removes it.'],
        'owner_verifications' => ['kept' => 'The user\'s own record (WP-56): the keyed hash of his confirmed number and its date, removed by erasure (config/erasure.php) or by «🗑 Убрать номер».'],
        'radar_hide_rules' => ['kept' => 'Kept with its radar: deleted with it (foreign key, cascade).'],

        // Audit and aggregates without a user link.
        // The erasure ledger: no Telegram id. The row is kept — the record of the erasure and the blocks that survive it
        // (DEC-116 `blocked_at`, DEC-125 `requests_blocked_at`) — but the number of owners' marks it carries (DEC-125)
        // counts only within the several-owners warning's window after the erasure (owner.requests.agent_alert.days,
        // 30), so it is cleared then.
        'erasure_requests' => ['rule' => ['action' => 'null_columns', 'columns' => ['seeker_marks'], 'column' => 'db_erased_at', 'days' => 30, 'key' => 'id', 'executor' => $own, 'condition' => 'Only the carried number of marks; the row and its block marks are kept.']],
        'listing_marks' => ['kept' => 'An aggregate per listing number (rented or taken down), no user.'],
        'source_flag_changes' => ['kept' => 'Audit of the source driver switches: an operator name, no user data.'],
        'operator_actions' => ['kept' => 'The append-only operator audit (WP-57): takedowns, restores and broadcast actions with an operator name and reason, no user data.'],
        'broadcasts' => ['kept' => 'Audit of what was sent, with operator-written copy only.'],

        // Media (WP-00).
        'media_files' => ['kept' => 'Kept while a reference holds the file; the last reference\'s delete removes the row and its objects (WP-00).'],
        'media_file_references' => ['kept' => 'Kept while its holder keeps the file; the erasure removes a user\'s.'],

        // Owner cabinet (WP-84).
        'owner_listings' => ['rule' => ['action' => 'null_columns', 'columns' => ['phone', 'phone_author_key', 'phone_error', 'phone_window_until', 'phone_consented_at', 'phone_consent_version', 'description', 'landmark', 'location', 'shown_location', 'paused_edits', 'photo_token', 'photo_set'], 'column' => 'left_feed_at', 'days' => 90, 'executor' => 'owner:purge', 'condition' => 'Left the feed for good (owner.retention_days); the photos and the contact requests go too and purged_at is set, price, city, district, rooms and area stay. The same command deletes a draft or rejected listing unchanged for 180 days (owner.drafts.max_age_days). Each writes an owner_listing entry to the erasure ledger.']],
        'owner_waitlist' => ['kept' => $whileUser],
        'owner_check_results' => ['kept' => 'The evidence of an automatic hold, counts only: deleted with its listing (foreign key, cascade).'],
        'owner_moderation_actions' => ['kept' => 'The append-only audit of the cabinet\'s moderation (SEC-REQ-046): no user link, a PostgreSQL trigger refuses changes.'],
        'harvested_medians' => ['kept' => 'Aggregates of channel listings and legacy cards, no user data. New values replace old ones. Rows older than owner.medians.max_age_days are ignored.'],
        'owner_phone_denials' => ['rule' => ['action' => 'delete', 'column' => ['last_hit_at', 'created_at'], 'days' => 1095, 'executor' => 'owner:purge', 'condition' => 'Three years after the last hit, else the creation (owner.denials.max_age_days); author keys only, no number.']],
        'owner_listing_photos' => ['kept' => 'Kept with its owner listing: deleted with it (foreign key, cascade), by the delete of a photo and by owner:purge; the original goes with its last reference.'],
        'owner_listing_opens' => ['kept' => 'Opens per day of an owner listing, no user: kept for the statistics of a purged listing and deleted with the listing (foreign key, cascade).'],
        'geo_boundaries' => ['kept' => 'HOMI\'s boundaries (DEC-79): a public dataset, no user data; replaced by geo:load-boundaries.'],

        // HOMI's reference data (WP-96).
        'reference_cities' => ['kept' => 'HOMI\'s cities (DEC-155): public directory data, no user data; replaced by reference:load.'],
        'reference_areas' => ['kept' => 'Districts and zones of those cities, replaced with them by reference:load.'],
        'exchange_rates' => ['kept' => 'One row per currency, the Central Bank\'s rate of the day: a new rate overwrites it.'],

        // Contact requests (WP-85).
        'bot_notices' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 90, 'executor' => 'model:prune', 'condition' => 'Other notices expire after owner.notices.retention_days. Owner request notices expire when their request is gone or seven days after its texts were pruned. A row whose redaction started and has not landed (erasing tombstones) is never pruned here; notices:sweep-erasing gives it up 30 days after the redaction started (WP-89, P19, P20).']],
        'contact_requests' => ['rule' => ['action' => 'null_columns', 'columns' => ['seeker_first_name', 'message', 'move_in'], 'column' => ['closed_at', 'answered_at'], 'days' => 90, 'executor' => 'requests:prune-texts', 'condition' => 'A request that is not pending, 90 days after it closed, else after its answer (owner.requests.texts_retention_days); the row keeps its status and times, texts_erased_at is set. The rows themselves go with their owner listing: owner:purge deletes them when it purges the listing, and a deleted listing takes them (foreign key, cascade); every such path redacts the owner notices first (OwnerNoticeRedactor, WP-89 P17).']],
        'owner_seeker_blocks' => ['kept' => 'An owner\'s block of a seeker (DEC-85): kept while both users exist; the erasure of either removes it (the seeker\'s erasure keeps how many owners marked him in the ledger, DEC-125, and the block itself for a while in erased_seeker_limits).'],
        'erased_seeker_limits' => ['rule' => ['action' => 'delete', 'column' => 'expires_at', 'days' => 0, 'key' => 'id', 'executor' => $own, 'condition' => 'At its own end date, past which it no longer counts: the number of requests of the erasure\'s day at that Asia/Tashkent midnight, an owner\'s block erasure.seeker_block_days (30) days after the erasure. An owner\'s erasure deletes his rows earlier.']],
        'request_blocks' => ['kept' => 'Kept while the user exists; the erasure removes it, and the ledger keeps the block for a returning account (DEC-125).'],

        // Intake (WP-102).
        'sources' => ['kept' => 'The collectors\' registry: a handful of rows, no user data.'],
        'source_listings' => ['kept' => 'The ids and versions of a collector\'s listings: no text, no phone, no user data.'],
        'source_channels' => ['kept' => 'Public channels and whether their admins opted out: no user data.'],
        'channel_phone_denials' => ['rule' => ['action' => 'delete', 'column' => ['last_hit_at', 'created_at'], 'days' => 1095, 'executor' => 'intake:purge', 'condition' => 'Three years after the last hit or, if never hit, creation. Only the phone author key is stored.']],
        'channel_listings' => ['rule' => ['action' => 'null_columns', 'columns' => ['text', 'phone', 'contact_username', 'landmark', 'location', 'author_key', 'post_url', 'post_id'], 'column' => 'left_feed_at', 'days' => 90, 'executor' => 'intake:purge', 'condition' => 'After leaving the feed (intake.purge_after_days) or immediately on removal or opt-out. Photo rows go too, their files with the next photos:sweep. The number, price, city, district, rooms and area stay.']],
        'channel_listing_photos' => ['kept' => 'Kept with its listing: deleted with it (foreign key, cascade) and by intake:purge.'],
        'channel_listing_merges' => ['kept' => 'Rule and fact codes only. Kept with both listings to honour manual reversals, deleted with either listing by cascade.'],
        'intake_events' => ['rule' => ['action' => 'delete', 'column' => 'received_at', 'days' => 90, 'key' => 'id', 'executor' => $own, 'condition' => 'The payload as sent, with the authors\' phone numbers, encrypted: kept so that HOMI can process it again without the collector.']],
        'intake_requests' => ['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 7, 'key' => 'id', 'executor' => $own, 'condition' => 'The stored answers for a repeated Idempotency-Key: ids and statuses only.']],

        // Framework and dashboard tables: pruned by their own tool.
        'cache' => ['kept' => 'Pruned by its own tool: the cache store expires its entries (Redis in every environment, ADR-0005; the table is unused there).'],
        'cache_locks' => ['kept' => 'Pruned by its own tool: the database lock lottery of the cache store (unused with Redis, ADR-0005).'],
        'jobs' => ['kept' => 'Pruned by its own tool: the queue worker deletes a job when it ends (Redis queues in every environment, ADR-0005).'],
        'sessions' => ['kept' => 'Pruned by its own tool: the database session driver\'s lottery (config/session.php) removes expired sessions.'],
        'features' => ['kept' => 'Pennant\'s stored flags: a handful of global rows, no user data.'],
        'migrations' => ['kept' => 'The schema history.'],
        'pulse_entries' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'pulse_aggregates' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'pulse_values' => ['kept' => 'Pruned by its own tool: Pulse trims its storage after pulse.ingest.trim.keep (7 days).'],
        'telescope_monitoring' => ['kept' => 'Telescope\'s monitored tags: an operator\'s list, no user data.'],
    ],
];
