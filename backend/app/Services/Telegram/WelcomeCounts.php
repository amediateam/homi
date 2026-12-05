<?php

namespace App\Services\Telegram;

use App\Enums\SourceDriver;
use Carbon\CarbonImmutable;

/**
 * The two live numbers of the welcome (WP-52): listings active now and posted within a day, the listing driver that
 * answered them and when. Kept in the cache as an array (`WelcomeCounters::KEY`).
 */
final readonly class WelcomeCounts
{
    public function __construct(
        public int $active,
        public int $new,
        public SourceDriver $driver,
        public CarbonImmutable $at,
    ) {}

    /** @return array{active: int, new: int, driver: string, at: int} */
    public function toArray(): array
    {
        return ['active' => $this->active, 'new' => $this->new, 'driver' => $this->driver->value, 'at' => $this->at->getTimestamp()];
    }

    /** The stored value, or null when it is not one (an older shape, a broken entry). */
    public static function fromArray(mixed $stored): ?self
    {
        if (! is_array($stored) || ! is_int($stored['active'] ?? null) || ! is_int($stored['new'] ?? null) || ! is_int($stored['at'] ?? null) || ! is_string($stored['driver'] ?? null)) {
            return null;
        }

        $driver = SourceDriver::tryFrom($stored['driver']);

        return $driver === null ? null : new self($stored['active'], $stored['new'], $driver, CarbonImmutable::createFromTimestamp($stored['at']));
    }
}
