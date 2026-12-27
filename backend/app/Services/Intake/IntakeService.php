<?php

namespace App\Services\Intake;

use App\Enums\IntakeEventStatus;
use App\Enums\IntakeEventType;
use App\Enums\IntakeItemStatus;
use App\Enums\SourceListingStatus;
use App\Exceptions\Intake\IdempotencyConflict;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Models\ChannelListing;
use App\Models\IntakeEvent;
use App\Models\IntakeRequest;
use App\Models\Source;
use App\Models\SourceChannel;
use App\Models\SourceListing;
use App\Services\Intake\Data\IntakeOutcome;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Takes a push of a collector (WP-102, ADR-0009 §3), in one transaction:
 *
 * 1. The key. The row of `intake_requests` is written first, so of two pushes with one key the second waits for the
 *    first and then answers with its stored result; another body under the key is `IdempotencyConflict`.
 * 2. Each item on its own: an invalid one is `rejected` with its errors and not stored, the others go on.
 * 3. The listing's row (`source_id`, `external_id`) is locked, and the version decides: the same one is `duplicate`,
 *    an older one `stale` (its event is kept and never applied), a newer one `accepted`.
 * 4. Store the encrypted item, or a marker for a denied phone or opted-out channel, and process it later.
 *
 * The rows are locked in the order of their external ids, so two pushes with the same listings do not wait for each
 * other in a ring. The log names the source, the counts and the failed fields, never a value.
 *
 * @phpstan-import-type ItemResult from IntakeOutcome
 */
final class IntakeService
{
    public function __construct(private readonly BotMetrics $metrics) {}

    /**
     * @param  string  $hash  SHA-256 of the body as sent
     * @param  list<array<array-key, mixed>>  $items
     *
     * @throws IdempotencyConflict
     */
    public function accept(Source $source, string $key, string $hash, #[\SensitiveParameter] array $items): IntakeOutcome
    {
        $outcome = PersonalWrites::run(fn (): IntakeOutcome => DB::transaction(function () use ($source, $key, $hash, $items): IntakeOutcome {
            $now = CarbonImmutable::now();
            $first = IntakeRequest::query()->insertOrIgnore([
                'source_id' => $source->id, 'idempotency_key' => $key, 'request_hash' => $hash, 'status_code' => 202,
                'response' => '[]', 'created_at' => $now, 'updated_at' => $now,
            ]) === 1;
            $request = IntakeRequest::query()->whereBelongsTo($source)->where('idempotency_key', $key)->firstOrFail();

            if (! $first) {
                return $request->request_hash === $hash ? new IntakeOutcome($request->results(), true) : throw new IdempotencyConflict;
            }

            $results = $this->store($source, $request, $items, $now);
            $request->update(['response' => $results]);

            return new IntakeOutcome($results, false);
        }, 3));

        if (! $outcome->replayed) {
            $this->report($source, $outcome);
        }

        return $outcome;
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     * @return list<ItemResult>
     */
    private function store(Source $source, IntakeRequest $request, #[\SensitiveParameter] array $items, CarbonImmutable $now): array
    {
        $results = [];
        $valid = [];

        foreach ($items as $position => $item) {
            $errors = IntakeItemRules::errors($item);
            $externalId = is_string($item['external_id'] ?? null) ? mb_substr($item['external_id'], 0, 64) : null;

            if ($errors !== []) {
                $results[$position] = self::result($externalId, null, IntakeItemStatus::Rejected, $errors);
            } else {
                $valid[$position] = (string) $externalId;
            }
        }

        asort($valid, SORT_STRING);
        $known = $valid === [] ? [] : SourceListing::query()->whereBelongsTo($source)->whereIn('external_id', array_unique($valid))
            ->orderBy('external_id')->lockForUpdate()->get()->keyBy('external_id')->all();

        self::lockShared(array_values(array_intersect_key($items, $valid)), array_column($known, 'id'), $source->id);

        foreach ($valid as $position => $externalId) {
            $listing = $known[$externalId] ??= $this->create($source, $externalId, $now);
            $results[$position] = $this->apply($request, $listing, $items[$position], $now);
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * Locks what the items share with other pushes, each kind in its own order: two pushes that name the same channels or
     * phones in another order would wait for each other in a ring.
     *
     * @param  list<array<array-key, mixed>>  $items
     * @param  list<string>  $listings
     */
    private static function lockShared(#[\SensitiveParameter] array $items, array $listings, int $sourceId): void
    {
        $channels = $keys = [];
        foreach ($items as $item) {
            if ($item['event'] !== IntakeEventType::Withdrawn->value) {
                $channels[(int) $item['post']['channel']['tg_id']] = $item['post']['channel'];
            }
            $keys += array_flip(ChannelPrivacy::keys($item));
        }
        SourceChannel::query()->whereIn('tg_id', array_keys($channels))
            ->orWhereIn('id', ChannelListing::query()->whereIn('source_listing_id', $listings)->select('source_channel_id'))
            ->orderBy('tg_id')->lockForUpdate()->pluck('id');
        ksort($channels);
        foreach ($channels as $channel) {
            ChannelPrivacy::channel($channel, $sourceId);
        }
        ksort($keys);
        foreach (array_keys($keys) as $key) {
            ChannelPrivacy::lock($key);
        }
    }

    private function create(Source $source, string $externalId, CarbonImmutable $now): SourceListing
    {
        $listing = SourceListing::query()->createOrFirst(
            ['source_id' => $source->id, 'external_id' => $externalId],
            ['status' => SourceListingStatus::Active, 'first_seen_at' => $now, 'last_event_at' => $now],
        );

        return $listing->wasRecentlyCreated ? $listing : SourceListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return ItemResult
     */
    private function apply(IntakeRequest $request, SourceListing $listing, #[\SensitiveParameter] array $item, CarbonImmutable $now): array
    {
        $version = (int) $item['source_version'];

        if ($listing->source_version === $version) {
            return self::result($listing->external_id, $listing->id, IntakeItemStatus::Duplicate);
        }

        $stale = $listing->source_version !== null && $version < $listing->source_version;
        $type = IntakeEventType::from((string) $item['event']);
        $post = $item['post']['channel'] ?? null;
        if ($type !== IntakeEventType::Withdrawn && ! $stale) {
            $optedOut = ChannelPrivacy::channel($post, $listing->source_id)->opted_out_at !== null;
        } else {
            $tgId = filter_var($post['tg_id'] ?? null, FILTER_VALIDATE_INT);
            $channel = SourceChannel::query()->lockForUpdate();
            $optedOut = $tgId !== false
                ? $channel->where('tg_id', $tgId)->first()?->opted_out_at !== null
                : $channel->whereIn('id', ChannelListing::query()->where('source_listing_id', $listing->id)->select('source_channel_id'))
                    ->first()?->opted_out_at !== null;
        }
        if ($optedOut) {
            $item = ChannelPrivacy::OPTED_OUT;
        } elseif (ChannelPrivacy::denied($item)) {
            $item = ChannelPrivacy::DENIED;
        }

        $event = IntakeEvent::query()->create([
            'source_id' => $listing->source_id,
            'source_listing_id' => $listing->id,
            'intake_request_id' => $request->id,
            'event_type' => $type,
            'schema_version' => Config::integer('intake.schema_version'),
            'source_version' => $version,
            'payload' => $item,
            'status' => $stale ? IntakeEventStatus::Stale : IntakeEventStatus::Received,
            'received_at' => $now,
        ]);

        if (! $stale) {
            $listing->update([
                'source_version' => $version,
                'status' => $type === IntakeEventType::Withdrawn ? SourceListingStatus::Withdrawn : SourceListingStatus::Active,
                'last_event_at' => $now,
            ]);
            ProcessIntakeEvent::dispatch($event->id)->afterCommit();
        }

        return self::result($listing->external_id, $listing->id, $stale ? IntakeItemStatus::Stale : IntakeItemStatus::Accepted);
    }

    /**
     * @param  array<string, list<string>>|null  $errors
     * @return ItemResult
     */
    private static function result(?string $externalId, ?string $id, IntakeItemStatus $status, ?array $errors = null): array
    {
        return ['external_id' => $externalId, 'id' => $id, 'status' => $status->value, 'errors' => $errors];
    }

    private function report(Source $source, IntakeOutcome $outcome): void
    {
        $counts = array_count_values(array_column($outcome->results, 'status'));
        $rejected = $counts[IntakeItemStatus::Rejected->value] ?? 0;
        // Zeros too: Prometheus sees no growth in a series that begins with its first refusals.
        foreach (IntakeItemStatus::cases() as $status) {
            $this->metrics->increment('intake_items_total', ['status' => $status->value], $counts[$status->value] ?? 0);
        }
        Log::info('intake.push', ['source' => $source->code, 'items' => count($outcome->results)] + $counts);

        if ($rejected > 0) {
            $fields = array_unique(array_merge(...array_map(fn (array $result): array => array_keys($result['errors'] ?? []), $outcome->results)));
            Log::warning('intake.rejected', ['source' => $source->code, 'rejected' => $rejected, 'fields' => array_slice(array_values($fields), 0, 20)]);
        }
    }
}
