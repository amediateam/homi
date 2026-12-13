<?php

/*
|--------------------------------------------------------------------------
| Radar delivery (WP-46)
|--------------------------------------------------------------------------
| The delivery planner, the outbox and its delivery job (`App\Services\Delivery\*`, `App\Jobs\Radar\DeliverRadarItems`).
| No key has an env value: they are product rules, not server settings.
|
| - `default_digest_hours`: the digest hours (Asia/Tashkent) of a digest radar whose user has none.
| - `instant_cap_per_radar_per_hour`: a cap on instant cards per radar and hour (DEC-20, SEC-REQ-029). Undecided, so
|   `null` (no cap) and not applied; behaviour changes stay off (DEC-36).
| - `claim_timeout` (s): an outbox item claimed longer ago than this counts as unclaimed again, so another delivery run
|   may claim it (the run that claimed it died). It must exceed the delivery job's timeout.
| - `retry_minutes`: the back-off of a transient send failure, by attempt: 1, 5, then 15 minutes for every later one.
| - `max_attempts`: the failed attempt that makes a transient failure permanent (the fifth).
| - `outbox_retention_days`: `radar:prune` deletes outbox rows this many days after they were sent, failed or — when
|   still unsent — matched, and forgets the chat and message of deliveries as old (their numbers stay).
| - `sends_per_run`: the most sends (one card or one digest each) one run of the delivery job makes; with more due it
|   dispatches itself again a second later, as it does once a run is 30 s old, so a run stays inside its timeout as a
|   rule.
| - `digest_max_items`: the most items of one digest; the rest of its slot stay due and leave with the next run.
| - `digest_max_rows`: the most rows shown in one digest message.
| - `claim_lock_timeout_ms`: on PostgreSQL, how long a claim's transaction waits for a lock (`lock_timeout`) — a row, a
|   radar, the user's key — before it gives up: the claim rolls back, the send's claims are given back and the run ends
|   and runs again a few seconds later, so a blocked claim never outlives `claim_timeout` (DEC-114).
| - `recheck_*` (WP-57, `RecheckDeliveredListings`): the days of sent copies rechecked, the hours a live number is not
|   asked again, the batches of 50 per run, and the most withdrawals one run (`recheck_max_withdrawals`) and one Tashkent
|   day (`recheck_max_withdrawals_per_day`) may raise.
*/

return [
    'max_age_hours' => 36,
    'recheck_days' => 14,
    'recheck_interval_hours' => 6,
    'recheck_max_batches' => 10,
    'recheck_max_withdrawals' => 200,
    'recheck_max_withdrawals_per_day' => 1000,
    'show_radar_title' => false,
    'digest_max_rows' => 30,
    'broadcast_rate' => 10,
    'default_digest_hours' => [9],
    'instant_cap_per_radar_per_hour' => null,
    'claim_timeout' => 300,
    'retry_minutes' => [1, 5, 15],
    'max_attempts' => 5,
    'outbox_retention_days' => 30,
    'sends_per_run' => 20,
    'digest_max_items' => 50,
    'claim_lock_timeout_ms' => 10000,
];
