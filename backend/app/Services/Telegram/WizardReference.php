<?php

namespace App\Services\Telegram;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\CityStats;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Config;

/**
 * The radar wizard's one adapter over the reference data (WP-54, "What comes from where"): cities with their districts
 * and zones from `ReferenceSource::reference()` (`source.reference`), city presets and typical prices from
 * `ReferenceSource::cities()` (`source.cities`), both through the driver the source manager picks for the actor's
 * context; the radar limit from HOMI's configuration (`radar.max`, WP-45). Each answer is read at most once per adapter
 * (the legacy driver caches both for ten minutes itself); a source that is down throws `SourceUnavailable` unchanged.
 */
final class WizardReference
{
    private ?ReferenceData $reference = null;

    /** @var array<string, CityStats>|null by city code */
    private ?array $stats = null;

    public function __construct(private readonly SourceManager $sources, private readonly SourceContext $context) {}

    public static function for(SourceContext $context): self
    {
        return new self(app(SourceManager::class), $context);
    }

    /**
     * @return list<CityData> in the order of the reference data
     *
     * @throws SourceUnavailable
     */
    public function cities(): array
    {
        return $this->reference()->cities;
    }

    /** @throws SourceUnavailable */
    public function city(string $code): ?CityData
    {
        foreach ($this->cities() as $city) {
            if ($city->code === $code) {
                return $city;
            }
        }

        return null;
    }

    /**
     * @return list<NamedCode> in the order of the reference data, none for an unknown city
     *
     * @throws SourceUnavailable
     */
    public function districts(string $city): array
    {
        return $this->city($city)->districts ?? [];
    }

    /**
     * @return list<NamedCode>
     *
     * @throws SourceUnavailable
     */
    public function zones(string $city): array
    {
        return $this->city($city)->zones ?? [];
    }

    /**
     * The city's price presets in whole USD, falling back to the common presets for the deal.
     *
     * @return list<int>
     *
     * @throws SourceUnavailable
     */
    public function presets(string $city, string $deal): array
    {
        $presets = $this->stats()[$city]->pricePresets[$deal] ?? [];

        return $presets !== [] ? $presets : ($this->reference()->pricePresets[$deal] ?? []);
    }

    /** @throws SourceUnavailable */
    public function typicalPrice(string $city, string $deal): ?int
    {
        return $this->stats()[$city]->typicalPrice[$deal] ?? null;
    }

    /**
     * Whether «📊 Не дороже рынка» is offered (BR-BOT-032): a city with a market median and the deal rent_long or sale.
     * With `bot.dev052` on (DEV-052, one availability rule with the feed's sort, off) also only for flats alone.
     *
     * @param  list<string>  $types
     *
     * @throws SourceUnavailable
     */
    public function belowMedianAvailable(string $city, string $deal, array $types): bool
    {
        $available = $this->city($city)?->hasMedian === true && in_array($deal, [Deal::RentLong->value, Deal::Sale->value], true);

        return $available && (! Config::boolean('bot.dev052') || $types === [PropertyType::Apartment->value]);
    }

    /**
     * Sums per US dollar of the reference data (WP-55: the query parser turns a budget in sums into whole USD).
     *
     * @throws SourceUnavailable
     */
    public function usdUzs(): float
    {
        return $this->reference()->usdUzs;
    }

    public function radarLimit(): int
    {
        return Config::integer('radar.max');
    }

    private function reference(): ReferenceData
    {
        return $this->reference ??= $this->sources->reference('source.reference', $this->context)->source->reference($this->context);
    }

    /** @return array<string, CityStats> */
    private function stats(): array
    {
        if ($this->stats === null) {
            $this->stats = [];

            foreach ($this->sources->reference('source.cities', $this->context)->source->cities($this->context) as $city) {
                $this->stats[$city->code] = $city;
            }
        }

        return $this->stats;
    }
}
