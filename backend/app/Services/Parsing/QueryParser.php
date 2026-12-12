<?php

namespace App\Services\Parsing;

use App\Enums\Deal;
use App\Enums\OwnerFilter;
use App\Enums\PropertyType;
use App\Enums\Tenant;
use App\Exceptions\Parsing\LlmInvalidOutput;
use App\Exceptions\Parsing\LlmUnavailable;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\NamedCode;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Config;

/**
 * The query parser of free text and voice (WP-55, BOT-054 … BOT-056): one call of `LlmGateway` with the prompt
 * `query.v1`, whose answer is a partial filter object — deal, types, rooms, city, districts, zones, `near_metro`,
 * `price_max` (with its currency), `below_median`, owner, tenant, pets — plus `unknown_places[]`.
 *
 * The answer is data (SEC-REQ-043): only what the gateway's schema allows reaches here, and every field then goes
 * through the reference data of the bot's wizard (`WizardReference`) and `SearchFiltersNormaliser`:
 *
 * - a district or zone code the reference data does not have is dropped; a city code it does not have becomes an
 *   unknown place (its text as the gateway stripped it), so the review names it (TXT-BOT-042);
 * - the model's unknown places are kept only when they read as names (`placeNames()`: letters, marks, `'`, spaces and
 *   hyphens, 2 to 40 characters, at most three words), at most `MAX_PLACES`;
 * - districts and zones must belong to the city; those of another city (and not of this one) are dropped and their
 *   names listed as unknown places; without a city, the one city whose districts or zones alone were named is taken,
 *   else the city `bot.freetext.fallback_city`, which keeps its own districts and zones (the city itself is then not a
 *   recognised key);
 * - a place outside the supported cities (an unknown place and no city) → the fallback city, whole city (BR-BOT-054,
 *   LB-BOT-017; with `bot.dev028` on, `FreeTextReview` opens the area step instead);
 * - a budget in sums becomes whole USD at the reference rate; above `bot.amount.max_usd` it is dropped;
 * - `below_median` only where the wizard offers it (`WizardReference::belowMedianAvailable()`);
 * - a field the normaliser rejects is dropped, one at a time.
 *
 * No deal → `rent_long` and `dealDefaulted` (BR-BOT-053). `understood` and `dealDefaulted` are read from the model's
 * valid answer before any default, so «привет» is not understood although the normaliser would fill in a flat; a
 * budget counts towards `understood` only when the normalised filters keep it.
 * `LlmUnavailable` and `LlmInvalidOutput` reach the caller, which answers with the not-understood reply; so does
 * `SourceUnavailable` of the reference data.
 */
final class QueryParser
{
    public const string PROMPT_VERSION = 'query.v1';

    public const int MAX_PLACES = 5;

    public const int PLACE_LENGTH = 60;

    /** The most district or zone codes an answer may hold. */
    public const int MAX_CODES = 50;

    /** The filter keys the model may set, in the order of the answer object. */
    private const array FILTER_KEYS = ['deal', 'types', 'rooms_min', 'rooms_max', 'city', 'districts', 'zones', 'near_metro', 'price_max', 'below_median', 'owner', 'tenant', 'pets'];

    public function __construct(private readonly LlmGateway $gateway, private readonly SearchFiltersNormaliser $normaliser) {}

    /**
     * @throws LlmUnavailable
     * @throws LlmInvalidOutput
     * @throws SourceUnavailable
     */
    public function parse(#[\SensitiveParameter] string $text, string $locale): ParsedQuery
    {
        return $this->interpret($text, $locale, null)[0];
    }

    /**
     * The same parse as the benchmark task (`llm:benchmark`): not gated by the kill switch, with the given provider and
     * model, else the configured ones; with the call's tokens, cost and latency (`null` for an empty phrase).
     *
     * @return array{0: ParsedQuery, 1: LlmResult|null}
     *
     * @throws LlmUnavailable
     * @throws LlmInvalidOutput
     * @throws SourceUnavailable
     */
    public function benchmark(#[\SensitiveParameter] string $text, string $locale, ?string $provider = null, ?string $model = null): array
    {
        return $this->interpret($text, $locale, [$provider, $model]);
    }

    /** The task of a query, for `LlmGateway::configured()` and `refusal()`; its instructions are left out. */
    public static function task(): LlmTask
    {
        return new LlmTask(LlmTask::QUERY, self::PROMPT_VERSION);
    }

    /**
     * @param  array{0: string|null, 1: string|null}|null  $benchmark
     * @return array{0: ParsedQuery, 1: LlmResult|null}
     */
    private function interpret(#[\SensitiveParameter] string $text, string $locale, ?array $benchmark): array
    {
        $locale = in_array($locale, SourceContext::LOCALES, true) ? $locale : SourceContext::LOCALES[0];

        if (trim($text) === '') {
            return [$this->notUnderstood(), null];
        }

        $reference = WizardReference::for(SourceContext::system($locale));
        $cities = $reference->cities();
        $task = new LlmTask(LlmTask::QUERY, self::PROMPT_VERSION, self::instructions($cities));
        $task = $benchmark === null ? $task : $task->forBenchmark($benchmark[0], $benchmark[1]);

        $result = $this->gateway->complete($task, $text, self::schema($cities));

        return [$this->understand($result->data, $reference, $cities), $result];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<CityData>  $cities
     */
    private function understand(array $data, WizardReference $reference, array $cities): ParsedQuery
    {
        $allDistricts = array_merge([], ...array_map(fn (CityData $city): array => self::codes($city->districts), $cities));
        $allZones = array_merge([], ...array_map(fn (CityData $city): array => self::codes($city->zones), $cities));
        $places = self::placeNames(self::strings($data['unknown_places'] ?? []));
        $districts = array_values(array_intersect(self::strings($data['districts'] ?? []), $allDistricts));
        $zones = array_values(array_intersect(self::strings($data['zones'] ?? []), $allZones));
        $cityCode = is_string($data['city'] ?? null) ? $data['city'] : null;
        $city = $cityCode === null ? null : self::cityOf($cities, $cityCode);
        $price = is_int($data['price_max'] ?? null) ? $data['price_max'] : null;

        if ($cityCode !== null && $city === null) {
            $places = [...self::placeNames([$cityCode]), ...$places];
        }

        $understood = is_string($data['deal'] ?? null) || self::strings($data['types'] ?? []) !== []
            || is_int($data['rooms_min'] ?? null) || is_int($data['rooms_max'] ?? null)
            || $city !== null || $districts !== [] || $zones !== [] || ($data['near_metro'] ?? false) === true || $places !== [];

        $city ??= self::onlyCityOf($cities, $districts, $zones);
        $fallback = $city === null;
        $city ??= self::cityOf($cities, Config::string('bot.freetext.fallback_city'));
        $own = $city === null ? [] : [...self::codes($city->districts), ...self::codes($city->zones)];
        $foreign = array_diff([...$districts, ...$zones], $own);

        foreach ($cities as $other) {
            foreach ([...$other->districts, ...$other->zones] as $named) {
                if ($other !== $city && in_array($named->code, $foreign, true)) {
                    $places[] = $named->name;
                }
            }
        }

        $raw = array_intersect_key($data, array_flip(self::FILTER_KEYS));
        unset($raw['price_max'], $raw['city'], $raw['districts'], $raw['zones']);

        if ($city !== null) {
            if (! $fallback) {
                $raw['city'] = $city->code;
            }

            $raw['districts'] = array_values(array_intersect($districts, self::codes($city->districts)));
            $raw['zones'] = array_values(array_intersect($zones, self::codes($city->zones)));
        }

        $usd = $price === null ? null : (($data['price_currency'] ?? 'USD') === 'UZS' ? (int) round($price / max(1.0, $reference->usdUzs())) : $price);

        if ($usd !== null && $usd >= 1 && $usd <= Config::integer('bot.amount.max_usd')) {
            $raw['price_max'] = $usd;
        }

        $raw = array_filter($raw, fn (mixed $value): bool => $value !== [] && $value !== false);
        $recognised = array_keys($raw);
        $dealDefaulted = ! isset($raw['deal']);
        $raw['deal'] ??= Deal::RentLong->value;
        $raw['city'] ??= Config::string('bot.freetext.fallback_city');

        $filters = $this->normalised($raw, $recognised);

        if ($filters->belowMedian && ! $reference->belowMedianAvailable($filters->city, $filters->deal->value, array_map(fn (PropertyType $type): string => $type->value, $filters->types))) {
            unset($raw['below_median']);
            $recognised = array_values(array_diff($recognised, ['below_median']));
            $filters = $this->normalised($raw, $recognised);
        }

        $understood = $understood || in_array('price_max', $recognised, true);

        return new ParsedQuery(
            $filters,
            $recognised,
            $understood && $dealDefaulted,
            array_slice(array_values(array_unique($places)), 0, self::MAX_PLACES),
            $understood,
        );
    }

    /**
     * The raw filters normalised, each field the normaliser rejects dropped in turn (and from `$recognised`).
     *
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $recognised
     */
    private function normalised(array $raw, array &$recognised): SearchFilters
    {
        for ($round = 0; $round <= count(self::FILTER_KEYS); $round++) {
            try {
                return $this->normaliser->normalise($raw, forRadar: true);
            } catch (FilterRejected $rejected) {
                $field = preg_replace('/_(?:min|max)$/', '', $rejected->field) ?? $rejected->field;
                $before = $raw;
                unset($raw[$rejected->field], $raw[$field.'_min'], $raw[$field.'_max']);
                $recognised = array_values(array_filter($recognised, fn (string $key): bool => array_key_exists($key, $raw)));

                if ($raw === $before || in_array($rejected->field, ['city', 'deal'], true)) {
                    break;
                }
            }
        }

        $recognised = [];

        return $this->defaults();
    }

    /** The filters of a new radar from free text when nothing was recognised: long rent in the fallback city. */
    private function defaults(): SearchFilters
    {
        return $this->normaliser->normalise(['city' => Config::string('bot.freetext.fallback_city'), 'deal' => Deal::RentLong->value], forRadar: true);
    }

    private function notUnderstood(): ParsedQuery
    {
        return new ParsedQuery($this->defaults(), [], false, [], false);
    }

    /**
     * The answer's schema: every field optional, the closed enums (deal, types, owner, tenant, currency) as enums, the
     * reference codes as short strings that `understand()` checks against the reference data, dropping unknown ones.
     *
     * @param  list<CityData>  $cities
     * @return array<string, Type>
     */
    public static function schema(array $cities): array
    {
        $code = Config::integer('filters.limits.code_length');
        [$roomsMin, $roomsMax] = Config::array('filters.limits.rooms');

        return [
            'deal' => JsonSchema::string()->enum(array_map(fn (Deal $deal): string => $deal->value, Deal::cases()))->description('rent_long: monthly rent; rent_daily: daily rent; sale: buying. Omit when the message names none.'),
            'types' => JsonSchema::array()->items(JsonSchema::string()->enum(array_map(fn (PropertyType $type): string => $type->value, PropertyType::cases())))->max(count(PropertyType::cases()))->description('The kinds of property asked for.'),
            'rooms_min' => JsonSchema::integer()->min((int) $roomsMin)->max((int) $roomsMax),
            'rooms_max' => JsonSchema::integer()->min((int) $roomsMin)->max((int) $roomsMax),
            'city' => JsonSchema::string()->max($code)->description('A city code of the list: '.implode(', ', array_map(fn (CityData $city): string => $city->code, $cities)).'.'),
            'districts' => JsonSchema::array()->items(JsonSchema::string()->max($code))->max(self::MAX_CODES)->description('District codes of the list.'),
            'zones' => JsonSchema::array()->items(JsonSchema::string()->max($code))->max(self::MAX_CODES)->description('Zone codes of the list.'),
            'near_metro' => JsonSchema::boolean()->description('true when the message asks for a place near the metro.'),
            'price_max' => JsonSchema::integer()->min(1)->max(1_000_000_000_000)->description('The highest price, a whole amount in price_currency.'),
            'price_currency' => JsonSchema::string()->enum(['USD', 'UZS'])->description('USD for dollars, UZS for sums.'),
            'below_median' => JsonSchema::boolean()->description('true when the message asks for a price below the market.'),
            'owner' => JsonSchema::string()->enum(array_map(fn (OwnerFilter $owner): string => $owner->value, OwnerFilter::cases()))->description('no_agents: no realtors; owners: owners only.'),
            'tenant' => JsonSchema::string()->enum(array_map(fn (Tenant $tenant): string => $tenant->value, Tenant::cases()))->description('Who will live there, for a rent.'),
            'pets' => JsonSchema::boolean()->description('true when the message asks for pets allowed.'),
            'unknown_places' => JsonSchema::array()->items(JsonSchema::string()->max(self::PLACE_LENGTH))->max(self::MAX_PLACES)->description('Places the message names that are not in the lists, in their basic form.'),
        ];
    }

    /** @param  list<CityData>  $cities */
    private static function instructions(array $cities): string
    {
        $lines = [
            'You turn a request for housing in Uzbekistan, written in Russian, Uzbek (Latin or Cyrillic) or English, into search filters.',
            'Fill only the fields the message states; omit every other field. Never guess a deal, a city or a price.',
            'Use only the codes listed below. A district or zone belongs to its city; a place that is not listed goes to unknown_places, named in its basic (nominative) form in the language of the message.',
            '"двушка", "2 xonali", "2-room" mean rooms_min 2 and rooms_max 2; "до 600$" means price_max 600 with price_currency USD.',
            'Cities, with their districts and zones (code: name):',
        ];

        foreach ($cities as $city) {
            $lines[] = '- '.$city->code.': '.$city->name
                .($city->districts === [] ? '' : '; districts: '.self::named($city->districts))
                .($city->zones === [] ? '' : '; zones: '.self::named($city->zones));
        }

        return implode("\n", $lines);
    }

    /** @param  list<NamedCode>  $codes */
    private static function named(array $codes): string
    {
        return implode(', ', array_map(fn (NamedCode $code): string => $code->code.': '.$code->name, $codes));
    }

    /**
     * @param  list<NamedCode>  $codes
     * @return list<string>
     */
    private static function codes(array $codes): array
    {
        return array_map(fn (NamedCode $code): string => $code->code, $codes);
    }

    /** @param  list<CityData>  $cities */
    private static function cityOf(array $cities, string $code): ?CityData
    {
        foreach ($cities as $city) {
            if ($city->code === $code) {
                return $city;
            }
        }

        return null;
    }

    /**
     * The one city all the named districts and zones belong to, if there is one.
     *
     * @param  list<CityData>  $cities
     * @param  list<string>  $districts
     * @param  list<string>  $zones
     */
    private static function onlyCityOf(array $cities, array $districts, array $zones): ?CityData
    {
        $named = [...$districts, ...$zones];

        if ($named === []) {
            return null;
        }

        $owners = array_values(array_filter($cities, fn (CityData $city): bool => array_intersect($named, [...self::codes($city->districts), ...self::codes($city->zones)]) !== []));

        return count($owners) === 1 ? $owners[0] : null;
    }

    /**
     * The model's place names that read as names: a letter, then letters, marks, `'`, spaces and hyphens, 2 to 40
     * characters, at most three words; the first `MAX_PLACES` of them.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function placeNames(array $names): array
    {
        $kept = [];

        foreach ($names as $name) {
            $name = trim($name);
            $words = preg_split('/\s+/u', $name);

            if (preg_match("/^[\\p{L}][\\p{L}\\p{M}'‘’ʻʼ` -]{1,39}$/uD", $name) === 1 && is_array($words) && count($words) <= 3) {
                $kept[] = $name;
            }

            if (count($kept) === self::MAX_PLACES) {
                break;
            }
        }

        return $kept;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
