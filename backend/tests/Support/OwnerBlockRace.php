<?php

namespace Tests\Support;

use App\Enums\OwnerRequestAction;
use App\Events\Listings\ListingWithdrawn;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Events\Requests\RequestAnswered;
use App\Exceptions\AccessDenied;
use App\Models\OperatorAction;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Audit\OperatorAudit;
use App\Services\Listings\TakedownMarks;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\OwnerPublisher;
use App\Services\Requests\RequestAnswers;
use App\Services\Sources\Data\GeoPoint;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

/**
 * What one child process does in `tests/Pgsql/Owner/{OwnerBlockRaceTest,RestoreRaceTest}`: a publish, a release, a
 * realtor mark or `access:block` of one owner, a restore or a takedown of one listing. The one that goes first
 * raises `$holding` inside its transaction, once it has the lock the other needs, and holds the transaction open; the
 * other waits for that flag (`$after`) before it starts. A child does not load the test file, so the work lives here.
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

    /**
     * The owner marks a seeker a realtor; with `$holding` it stops once it has the listing's and the request's locks,
     * before the mark is written.
     *
     * @return string the request's status, or the failure's class
     */
    public static function markRealtor(int $ownerId, string $requestId, ?string $holding, ?string $after): string
    {
        self::prepare($after);
        $hold = self::hold($holding);
        DB::listen(static function (QueryExecuted $query) use ($hold): void {
            if (str_contains($query->sql, 'from "contact_requests"') && str_contains($query->sql, 'for update')) {
                $hold();
            }
        });

        try {
            return app(RequestAnswers::class)->answer(User::query()->findOrFail($ownerId), $requestId, OwnerRequestAction::ReasonAgent)->status->value;
        } catch (Throwable $failure) {
            return $failure::class;
        }
    }

    /**
     * A takedown of a number with its audit row, as `delivery:withdraw` wrote it for an owner listing before it refused
     * them; with `$holding` it stops once its audit row is written, before the commit.
     *
     * @return int|string 0, or the failure's class
     */
    public static function takeDown(int $number, ?string $holding, ?string $after): int|string
    {
        self::prepare($after);
        OperatorAction::created(self::hold($holding));

        try {
            DB::transaction(static function () use ($number): void {
                TakedownMarks::mark([$number]);
                app(OperatorAudit::class)->record('delivery.withdraw', (string) $number, 'op', 'author request');
            });

            return 0;
        } catch (Throwable $failure) {
            return $failure::class;
        }
    }

    /**
     * The restore behind `owner:restore`, which asks a question no child can answer.
     *
     * @return string `restored`, or why not
     */
    public static function restore(string $listingId, ?string $holding, ?string $after): string
    {
        self::prepare($after);
        OwnerListing::updated(self::hold($holding));

        try {
            app(OwnerModeration::class)->restore(OwnerListing::query()->findOrFail($listingId), 'a mistake', 'op2');
        } catch (Throwable $failure) {
            return $failure->getMessage();
        }

        return 'restored';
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
        Event::fake([OwnerListingHeld::class, OwnerListingPublished::class, OwnerListingWithdrawn::class, ListingWithdrawn::class, RequestAnswered::class]);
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
