<?php

namespace App\Jobs\Ads;

use App\Models\AdClick;
use App\Services\Ads\MetaAds;
use App\Services\Ads\MetaConversions;
use App\Services\Ads\MetaEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Sends one event of an ad click to Meta (WP-63, DEC-122), queued by `MetaConversions::queue()`. Queue `default`. It
 * carries the click's id and the event only and reads the row when it runs: a click that is gone (purged or erased) or
 * Meta ads turned off end it without a call.
 *
 * A `2xx` ends it. No answer in time, a `5xx` or one of Meta's temporary error codes (`TEMPORARY_CODES`, which can
 * arrive with a `4xx`) is asked again after `BACKOFF` (1, 5 and 30 minutes) with the same `event_id`, which Meta counts
 * once, then logged once. Any other answer is logged and final. A log line names the click's id, the HTTP status and,
 * for a refusal, Meta's error code: never the body, the token, the address or the tag.
 */
class SendMetaConversion implements ShouldQueue
{
    use Queueable;

    /** Seconds before the next try, by the tries made so far. */
    public const array BACKOFF = [60, 300, 1800];

    /** The error codes Meta lists as temporary: unknown error, service down, call limits, a temporary block. */
    private const array TEMPORARY_CODES = [1, 2, 4, 17, 341, 368];

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = self::BACKOFF;

    public int $timeout = 30;

    public function __construct(public readonly int $clickId, public readonly MetaEvent $event)
    {
        $this->onQueue('default');
    }

    public function handle(MetaAds $ads, MetaConversions $conversions): void
    {
        $click = $ads->enabled() ? AdClick::query()->retained()->find($this->clickId) : null;
        $at = match ($this->event) {
            MetaEvent::Start => $click?->start_sent_at,
            MetaEvent::Radar => $click?->radar_sent_at,
        };

        if ($click === null || $at === null) {
            return;
        }

        $response = $conversions->send($click, $this->event, $at);

        if ($response !== null && $response->successful()) {
            return;
        }

        $refused = $response !== null && ! $response->serverError();
        $code = $response?->json('error.code');
        $wait = ! $refused || in_array($code, self::TEMPORARY_CODES, true) ? (self::BACKOFF[$this->attempts() - 1] ?? null) : null;

        if ($wait !== null) {
            $this->release($wait);

            return;
        }

        if ($refused) {
            Log::warning('ads.meta.refused', ['click' => $this->clickId, 'status' => $response->status(), 'code' => is_int($code) ? $code : null]);
        } else {
            Log::warning('ads.meta.unreachable', ['click' => $this->clickId, 'status' => $response?->status()]);
        }
    }
}
