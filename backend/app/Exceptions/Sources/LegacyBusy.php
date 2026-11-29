<?php

namespace App\Exceptions\Sources;

/**
 * The outbound limiter of legacy calls has no place for this call now (`LegacyLimiter`, `25` §4.5): the second's
 * bucket, or a background call's share of it, is full and the call may not wait. Contention, not a failure of legacy —
 * the breaker never hears of it — so a caller that backs off from an outage (the radar poller, WP-46) tries again soon
 * instead. Every other caller answers it as any `SourceUnavailable`: `503 source_unavailable`.
 */
final class LegacyBusy extends SourceUnavailable {}
