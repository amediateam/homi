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
|   is older than now minus this many days, so the newest row it held is at least that old; on SQLite (the tests) it
|   deletes the rows older than that instead. 180 days is the proposal of task KV-BE-049 (DEC-12 open): changing it
|   is a configuration change, and the retention registry names it.
*/

return [
    'tables' => [
        'user_action_log' => [
            'months_ahead' => 3,
            'retention_days' => 180,
        ],
    ],
];
