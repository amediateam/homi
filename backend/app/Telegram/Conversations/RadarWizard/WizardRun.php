<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Identity\SettingsService;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Updates\BotContext;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * One handling of a wizard update (WP-54): the actor's context, the conversation's `sid`, the reference adapter (read
 * at most once per run), the step graph and the one way to change the draft — `change()`, through
 * `SearchFiltersNormaliser::normalise($raw, forRadar: true)` (DEC-41), so the wizard stores no value the normaliser
 * did not return. After a change the keys of what the branch no longer offers are reset, because the normaliser keeps
 * them: the rooms when the rooms step is not shown, `near_metro` in a city without a metro, `below_median` where
 * «Не дороже рынка» is not offered. The tenant answer lives in the state (`WizardState::$tenant`) and is put into every
 * draft before it is normalised, which keeps it for both rents (DEC-128, WP-64) and strips it on a sale; the state
 * keeps the answer so the step can show it ticked again, and a branch without the tenant step drops it.
 *
 * A maximum below the draft's `price_min` (which the wizard has no step for: a radar made in the Mini App, edited in
 * the bot, WP-55) drops that minimum before the normaliser sees the draft — the user's pick wins, and the normaliser
 * never swaps the range into a budget the user did not choose.
 */
final class WizardRun
{
    /** How long a flow answer is kept (s). */
    private const int FLOW_SECONDS = 60;

    public readonly string $locale;

    public function __construct(
        public readonly BotContext $ctx,
        public readonly string $sid,
        public readonly WizardReference $reference,
        public readonly StepGraph $graph,
        private readonly SearchFiltersNormaliser $normaliser,
        public readonly ?SourceContext $context = null,
    ) {
        $this->locale = $ctx->locale;
    }

    /** The data of a button of this wizard: `k1:wz:<sid>:<op>[:<value>]`. */
    public function data(string $op, ?string $value = null): string
    {
        return $value === null ? CallbackCodec::encode('wz', $this->sid, $op) : CallbackCodec::encode('wz', $this->sid, $op, $value);
    }

    public function flag(string $name): bool
    {
        return Config::get('bot.'.$name) === true;
    }

    /**
     * Changes the draft: `$mutate` gets the filters as an array (the defaults of a new draft before the first deal)
     * and returns the raw input of the normaliser.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $mutate
     *
     * @throws FilterRejected for a value the normaliser refuses (an outdated or forged press)
     * @throws SourceUnavailable
     */
    public function change(WizardState $state, Closure $mutate): void
    {
        $draft = $mutate($state->filters?->toArray() ?? ['city' => $this->defaultCity()]);

        if (is_int($draft['price_max'] ?? null) && is_int($draft['price_min'] ?? null) && $draft['price_min'] > $draft['price_max']) {
            $draft['price_min'] = null;
        }
        $filters = $this->normaliser->normalise([...$draft, 'tenant' => $state->tenant], forRadar: true);
        $state->filters = $filters;

        if ($this->graph->step('tenant')?->isShown($state) === false) {
            $state->tenant = null;
        }

        $pruned = $this->prune($state, $filters->toArray());

        if ($pruned !== $filters->toArray()) {
            $state->filters = $this->normaliser->normalise($pruned, forRadar: true);
        }
    }

    /**
     * The flow of the filters (`source.listings.flow`), each answer kept 60 seconds by the canonical hash, the
     * `posted_days`, the polygon as drawn, the locale and the currency (the options' labels are localised); null while
     * the source is down, so the review is shown without its flow lines. Only arrays are cached.
     */
    public function flow(SearchFilters $filters): ?FlowEstimate
    {
        $context = $this->context ?? throw new \LogicException('A run without a source context reads no flow.');
        $key = 'bot:wz:flow:'.hash('sha256', implode('|', [$filters->canonicalHash(), $filters->postedDays ?? 'all', $filters->polygonDigest(), $context->locale, $context->currency]));
        $cached = self::flowFrom(Cache::get($key));

        if ($cached !== null) {
            return $cached;
        }

        try {
            $flow = app(SourceManager::class)->listings('source.listings.flow', $context)->source->flow($filters, $context);
        } catch (SourceUnavailable) {
            Log::warning('bot.wizard.flow_unavailable', ['update_id' => $this->ctx->updateId, 'user_id' => $this->ctx->user->id]);

            return null;
        }

        Cache::put($key, [
            'week' => $flow->week,
            'days' => $flow->days,
            'options' => array_map(static fn (FlowOption $option): array => [
                'code' => $option->code, 'label' => $option->label, 'rate' => $option->rate, 'count' => $option->count, 'filters' => $option->filters->toArray(),
            ], $flow->options),
        ], self::FLOW_SECONDS);

        return $flow;
    }

    /**
     * Raw filters through the normaliser, for a radar (DEC-41), without touching the state: the review's base filters.
     *
     * @param  array<string, mixed>  $raw
     *
     * @throws FilterRejected
     */
    public function normalise(array $raw): SearchFilters
    {
        return $this->normaliser->normalise($raw, forRadar: true);
    }

    /**
     * The city a new draft starts with: the one the user chose in the settings when the reference data has it, else
     * the first city of the reference data (Tashkent; `04` §3.4, "Tashkent at first").
     *
     * @throws SourceUnavailable
     */
    public function defaultCity(): string
    {
        $chosen = app(SettingsService::class)->get($this->ctx->user)->city;

        if ($chosen !== null && $this->reference->city($chosen) !== null) {
            return $chosen;
        }

        return $this->reference->cities()[0]->code ?? throw new SourceUnavailable('The reference data has no city.');
    }

    /** The flow of a cached array, or null when it does not read as one. */
    private static function flowFrom(mixed $cached): ?FlowEstimate
    {
        if (! is_array($cached) || ! is_int($cached['week'] ?? null) || ! is_int($cached['days'] ?? null) || ! is_array($cached['options'] ?? null)) {
            return null;
        }

        try {
            return new FlowEstimate($cached['week'], $cached['days'], array_values(array_map(static fn (mixed $option): FlowOption => is_array($option)
                ? FlowOption::fromArray($option)
                : throw new \InvalidArgumentException('A cached option is an array.'), $cached['options'])));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function prune(WizardState $state, array $filters): array
    {
        $draft = $state->filters ?? throw new \LogicException('A draft is pruned after it is normalised.');

        if ($this->graph->step('rooms')?->isShown($state) === false) {
            $filters['rooms_min'] = null;
            $filters['rooms_max'] = null;
        }

        if ($this->reference->city($draft->city)?->hasMetro !== true) {
            $filters['near_metro'] = false;
        }

        $types = array_map(static fn ($type): string => $type->value, $draft->types);

        if (! $this->reference->belowMedianAvailable($draft->city, $draft->deal->value, $types)) {
            $filters['below_median'] = false;
        }

        return $filters;
    }
}
