<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        'redis:telegram-support' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    /*
    | Queues (ADR-0005): `default` (simple balancing),
    | `telegram` (webhook updates — short jobs, must never starve), `telegram-support` (WP-59, Y15:
    | the support bot's updates, one process in its own supervisor, so neither bot waits behind the
    | other), `media` (image variants — CPU-bound, long timeout, few processes),
    | `ingest` (collector payload normalisation),
    | `radar` (WP-46: the filter-set polls and the lifecycle listeners — one try each, since a
    | poll is rescheduled by the next `radar:poll` and a retry would only repeat a source call),
    | `llm` (WP-55: the bot's free-text and voice queries sent to a language model — one try each,
    | since the user gets the not-understood reply instead of a retry, and a short timeout),
    | `notifications` (latency-sensitive; WP-57: the bot's own sends — radar cards and digests, withdrawn-card edits,
    | broadcasts — paced by `TelegramPacer`, in their own supervisor so a fan-out never waits behind `default`; one try
    | at the supervisor, every job on it sets its own `tries` and, when it releases itself, `retryUntil`).
    | A supervisor whose timeout is not below the `retry_after` of `redis` (90 s) works on `redis-long`, the same queues
    | with a longer reservation (config/queue.php says why): `media`, `ingest` and `radar`.
    | Local runs everything in one supervisor; staging mirrors production at a smaller scale.
    */
    'defaults' => [
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 60,
            'nice' => 0,
        ],
        'supervisor-telegram' => [
            'connection' => 'redis',
            'queue' => ['telegram'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 30,
            'nice' => 0,
        ],
        'supervisor-telegram-support' => [
            'connection' => 'redis',
            'queue' => ['telegram-support'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 30,
            'nice' => 0,
        ],
        'supervisor-media' => [
            'connection' => 'redis-long',
            'queue' => ['media'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 300,
            'nice' => 5,
        ],
        'supervisor-ingest' => [
            'connection' => 'redis-long',
            'queue' => ['ingest'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 120,
            'nice' => 5,
        ],
        'supervisor-radar' => [
            'connection' => 'redis-long',
            'queue' => ['radar'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 120,
            'nice' => 0,
        ],
        'supervisor-llm' => [
            'connection' => 'redis',
            'queue' => ['llm'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        'supervisor-delivery' => [
            'connection' => 'redis',
            'queue' => ['notifications'],
            'balance' => 'simple',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-default' => ['maxProcesses' => 4],
            'supervisor-telegram' => ['maxProcesses' => 4],
            'supervisor-telegram-support' => ['maxProcesses' => 1],
            'supervisor-media' => ['minProcesses' => 1, 'maxProcesses' => 3, 'balanceMaxShift' => 1, 'balanceCooldown' => 3],
            'supervisor-ingest' => ['minProcesses' => 1, 'maxProcesses' => 3, 'balanceMaxShift' => 1, 'balanceCooldown' => 3],
            'supervisor-radar' => ['maxProcesses' => 2],
            'supervisor-llm' => ['maxProcesses' => 2],
            'supervisor-delivery' => ['maxProcesses' => 4],
        ],

        'staging' => [
            'supervisor-default' => ['maxProcesses' => 2],
            'supervisor-telegram' => ['maxProcesses' => 2],
            'supervisor-telegram-support' => ['maxProcesses' => 1],
            'supervisor-media' => ['minProcesses' => 1, 'maxProcesses' => 2],
            'supervisor-ingest' => ['minProcesses' => 1, 'maxProcesses' => 2],
            'supervisor-radar' => ['maxProcesses' => 1],
            'supervisor-llm' => ['maxProcesses' => 2],
            'supervisor-delivery' => ['maxProcesses' => 2],
        ],

        'local' => [
            // One worker per queue group is enough on a laptop; Horizon still shows every queue.
            'supervisor-default' => ['maxProcesses' => 1],
            'supervisor-telegram' => ['maxProcesses' => 1],
            'supervisor-telegram-support' => ['maxProcesses' => 1],
            'supervisor-media' => ['maxProcesses' => 1],
            'supervisor-ingest' => ['maxProcesses' => 1],
            'supervisor-radar' => ['maxProcesses' => 1],
            'supervisor-llm' => ['maxProcesses' => 1],
            'supervisor-delivery' => ['maxProcesses' => 2],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
