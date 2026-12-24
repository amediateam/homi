<?php

namespace Tests\Support;

use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Exceptions\AccessDenied;
use App\Models\OwnerListing;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Owner\OwnerPublisher;
use App\Services\Sources\Data\GeoPoint;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

/**
 * What one child process does in `tests/Pgsql/Owner/OwnerBlockRaceTest`: a publish, a release or `access:block` of one
 * owner. The one that goes first raises `$holding` inside its transaction, once it has the account's lock, and holds the
 * transaction open; the other waits for that flag (`$after`) before it starts. A child does not load the test file, so
 * the work lives here.
 */
final class OwnerBlockRace
{
    /** @return string the listing's status, `denied`, or the failure's class */
    public static function publish(string $listingId, ?string $holding, ?string $after): string
    {
        self::prepare($after);
        $hold = self::hold($holding);
        app()->instance(PlaceLookup::class, new class($hold) implements PlaceLookup
        {
            private readonly PlaceLookup $inner;

            public function __construct(private readonly Closure $hold)
            {
                $this->inner = FakePlaceLookup::fromFixture();
            }

            public function at(GeoPoint $point): OwnerPlace
            {
                return $this->inner->at($point);
            }

            /** The publish asks this inside its transaction, after the account's lock and the block's check. */
            public function inside(GeoPoint $point, ?string $city): bool
            {
                ($this->hold)();

                return $this->inner->inside($point, $city);
            }

            public function loaded(): bool
            {
                return $this->inner->loaded();
            }
        });

        try {
            return app(OwnerPublisher::class)->publish(OwnerListing::query()->findOrFail($listingId))->status->value;
        } catch (AccessDenied) {
            return 'denied';
        } catch (Throwable $failure) {
            return $failure::class;
        }
    }

    /**
     * Runs a command that writes an owner listing in its transaction (`owner:release`, `access:block`).
     *
     * @param  array<string, string>  $arguments
     * @return int|string the exit code, or the failure's class
     */
    public static function command(string $name, array $arguments, ?string $holding, ?string $after): int|string
    {
        self::prepare($after);
        OwnerListing::updated(self::hold($holding));

        try {
            return Artisan::call($name, $arguments);
        } catch (Throwable $failure) {
            return $failure::class;
        }
    }

    /** Raises the flag and holds the transaction open, the first time only; nothing without a flag. */
    private static function hold(?string $holding): Closure
    {
        $held = $holding === null;

        return static function () use ($holding, &$held): void {
            if (! $held && $holding !== null) {
                $held = true;
                touch($holding);
                usleep(700_000);
            }
        };
    }

    private static function prepare(?string $after): void
    {
        Queue::fake();
        // Only these: the model events must still fire, as `command()` holds its transaction in one.
        Event::fake([OwnerListingHeld::class, OwnerListingPublished::class, OwnerListingWithdrawn::class]);
        $deadline = microtime(true) + 10;

        while ($after !== null && ! is_file($after)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('The other process did not take its lock.');
            }

            usleep(10_000);
            clearstatcache(true, $after);
        }
    }
}
