<?php

/*
|--------------------------------------------------------------------------
| Monthly partitions (WP-47)
|--------------------------------------------------------------------------
| The tables `App\Services\Analytics\PartitionManager` keeps, each partitioned by `RANGE (created_at)` on PostgreSQL
| into one partition per UTC month, named `<table>_y2026m11`. Only the names listed here ever reach its SQL; a name
| must match `^[a-z_]+$`.
|
| - `months_ahead`: `partitions:ensure` (the table's migration, then daily at 03:50 Asia/Tashkent) keeps the current
|   UTC month and this many after it. There is no DEFAULT partition: a row whose month has none fails its insert
|   (SQLSTATE 23514), so three months ahead is the time the daily command may fail before any write is refused.
| - `retention_days`: `partitions:drop-expired` (daily at 04:20 Asia/Tashkent) drops a partition once its upper bound
|   is older than now minus this many days; on SQLite (the tests) it deletes the rows older than that instead. A month
|   goes whole, so its oldest row is up to 31 days older than its newest one, and the drop can come a day late.
|
| The privacy texts promise that no row of the action log is older than 180 days. 145 days keep that promise:
| 31 (the longest month) + 145 + 1 (until the next daily run) = 177, and three failed runs in a row still fit. A row
| therefore lives between 145 and 180 days; nothing in HOMI reads the log further back.
*/

return [
    'tables' => [
        'user_action_log' => [
            'months_ahead' => 3,
            'retention_days' => 145,
        ],
    ],
];
