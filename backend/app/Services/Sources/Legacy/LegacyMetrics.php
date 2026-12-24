<?php

namespace App\Services\Sources\Legacy;

use App\Services\Telegram\Metrics\BotMetrics;

/** What `LegacyClient` counts itself (WP-70); the calls by feature and result are counted by `MeteredListingSource`. */
final readonly class LegacyMetrics
{
    public function __construct(private BotMetrics $metrics) {}

    /** Legacy refused the service key (`401`, or a `403` that is no pause): one is enough for an alert. */
    public function keyRefused(): void
    {
        $this->metrics->increment('legacy_key_refused_total');
    }
}
