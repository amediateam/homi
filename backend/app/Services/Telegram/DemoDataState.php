<?php

namespace App\Services\Telegram;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Sources\SourceSelector;

/**
 * Whether the bot shows a user stub data (WP-52; `25` §4.4, RK-27): `listingsOnStub()` is true while any listing method
 * the bot and the Mini App show — feed, count, flow, map, card — resolves to the `stub` driver for this user; the
 * welcome then ends with `bot.welcome.demo_notice`. A method no driver can serve here (`SourceUnavailable` from the
 * selector) shows no stub data, so it does not count. `isStub()` answers for one resolved driver (WP-53's cards).
 */
final readonly class DemoDataState
{
    private const array FEATURES = ['source.listings.feed', 'source.listings.count', 'source.listings.flow', 'source.listings.map', 'source.listings.card'];

    public function __construct(private SourceSelector $selector) {}

    public function listingsOnStub(User $user): bool
    {
        foreach (self::FEATURES as $feature) {
            try {
                if ($this->selector->driverFor($feature, $user) === SourceDriver::Stub) {
                    return true;
                }
            } catch (SourceUnavailable) {
                continue;
            }
        }

        return false;
    }

    public function isStub(SourceDriver $driver): bool
    {
        return $driver === SourceDriver::Stub;
    }
}
