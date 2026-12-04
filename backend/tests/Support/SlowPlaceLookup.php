<?php

namespace Tests\Support;

use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Sources\Data\GeoPoint;

/**
 * A place lookup with a pause in the point check, for the race tests of `tests/Pgsql/Owner`: the publish runs that check
 * after its limits inside the transaction, so without the locks two children count before either commits, whatever the
 * time each takes to boot. A class here, not in the test file, because a child process does not load the test file.
 */
final readonly class SlowPlaceLookup implements PlaceLookup
{
    public function __construct(private PlaceLookup $inner, private int $pauseMicroseconds = 700_000) {}

    public function at(GeoPoint $point): OwnerPlace
    {
        return $this->inner->at($point);
    }

    public function inside(GeoPoint $point, ?string $city): bool
    {
        usleep($this->pauseMicroseconds);

        return $this->inner->inside($point, $city);
    }

    public function loaded(): bool
    {
        return $this->inner->loaded();
    }
}
