<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\SourceDriver;
use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\ApiException;
use App\Models\BotListingMessage;
use App\Models\ListingRef;
use App\Services\Listings\ListingNumber;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecheckDeliveredListings
{
    use Dispatchable;

    private const int BATCH_SIZE = 50;

    public function handle(SourceManager $sources, LegacyBreaker $breaker): void
    {
        if ($breaker->isOpen()) {
            return;
        }

        $context = SourceContext::system();

        try {
            $resolved = $sources->listings('source.listings.card', $context);
        } catch (ApiException) {
            return;
        }

        if ($resolved->driver !== SourceDriver::Legacy || Config::boolean('legacy.fake')) {
            return;
        }

        $numbers = BotListingMessage::query()
            ->where('state', CardMessageState::Sent)
            ->where('sent_at', '>=', now()->subDays(Config::integer('delivery.recheck_days')))
            ->where('listing_number', '<', ListingNumber::floor())
            ->select('listing_number')->distinct()->lazyById(500, 'listing_number')
            ->map(fn (BotListingMessage $copy): int => $copy->listing_number)
            ->reject(fn (int $number): bool => Cache::has(self::key($number)));

        $withdrawals = 0;
        $limit = Config::integer('delivery.recheck_max_withdrawals');

        foreach ($numbers->take(self::BATCH_SIZE * Config::integer('delivery.recheck_max_batches'))->chunk(self::BATCH_SIZE) as $chunk) {
            if ($breaker->isOpen()) {
                return;
            }

            $withdrawals += $this->check(array_values($chunk->all()), $resolved->source, $context, $limit - $withdrawals);

            if ($withdrawals === $limit) {
                Log::warning('delivery.recheck.withdrawal_cap', ['count' => $withdrawals]);

                return;
            }
        }
    }

    /** @param list<int> $numbers */
    private function check(array $numbers, ListingSource $source, SourceContext $context, int $remaining): int
    {
        try {
            $previews = $source->previews($numbers, $context);
        } catch (Throwable $failure) {
            Log::warning('delivery.recheck.batch_failed', ['type' => $failure::class]);

            return 0;
        }

        $refs = ListingRef::query()->whereIn('listing_number', $numbers)->get()->keyBy('listing_number');
        $ttl = now()->addHours(Config::integer('delivery.recheck_interval_hours'));
        $count = 0;

        foreach ($numbers as $number) {
            $ref = $refs->get($number);
            $preview = $previews[$number] ?? null;

            if ($ref?->merged_into === null && ($preview === null
                ? $ref?->gone_at !== null
                : $preview->number === $number && $preview->statusText !== null)) {
                ListingWithdrawn::dispatch($number, 'source');
                $count++;
            }

            Cache::put(self::key($number), true, $ttl);

            if ($count === $remaining) {
                break;
            }
        }

        return $count;
    }

    private static function key(int $number): string
    {
        return 'delivery:rechecked:'.$number;
    }
}
