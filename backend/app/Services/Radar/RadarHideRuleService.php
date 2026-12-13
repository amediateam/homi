<?php

namespace App\Services\Radar;

use App\Enums\Radar\HideRuleKind;
use App\Exceptions\Radar\RadarsDisabled;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Models\User;
use App\Services\Personal\ListingResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The hide rules of radars (WP-45; task `KV-BE-106`): per radar (DEV-034), cleared all at once (DEV-033).
 *
 * - `add()` and `addFromListing()` are radar writes: while radars are switched off (`radar.creation_enabled`, DEC-51)
 *   they answer `RadarsDisabled` before any query, so the bot cannot write a rule around the switch either.
 * - `add()`: idempotent (`insertOrIgnore` on the unique radar, kind and target), for a radar found through the user's
 *   radars; a channel is stored without `@`, in lower case. `false` when nothing can be stored: a blank target or one
 *   longer than 96 characters, or an `author` rule while `radar.author_hide_rules` is off.
 * - `addFromListing()`: the bot's «Скрыть похожие» (WP-53). The target is what `listing_refs` files for the listing's
 *   survivor (`ListingResolver::survivor()`): its channel, district code or author key — no source call, so the stub
 *   driver, which files nothing, adds nothing. With the card's radar the rule goes there; without one, to every active
 *   radar of the user (Q-BOT-028). `false` when there is no target or no radar to take it.
 * - `clearAll()`: deletes the radar's rules and sets `hidden_count` to 0, for `RadarService::unhide()` (`PATCH
 *   {"unhide": true}`), which holds the user's lock; it checks the switch and the owner itself as well.
 * - `removeOne()`: deletes one rule of the radar (and resets `hidden_count` with the last one), for
 *   `RadarService::removeHideRule()` — the bot's rule list behind `bot.dev033` (WP-55, DEV-033).
 * - `rulesFor()`: one query, the `HideRuleSet` of the starter, the previews and WP-46's matcher.
 *
 * The target of an `author` rule is personal data (an author key): nothing here logs a target.
 */
final readonly class RadarHideRuleService
{
    /** The width of `radar_hide_rules.target`. */
    public const int MAX_TARGET = 96;

    public function __construct(private ListingResolver $resolver) {}

    public function add(User $user, Radar $radar, HideRuleKind $kind, string $target): bool
    {
        $this->ensureEnabled();

        return $this->store([$this->owned($user, $radar)->id], $kind, $target) !== null;
    }

    public function addFromListing(User $user, int $number, HideRuleKind $kind, ?Radar $origin): bool
    {
        return $this->storeFromListing($user, $number, $kind, $origin) !== null;
    }

    /** True for a new rule, false for an existing rule, null when a rule cannot be stored. */
    public function storeFromListing(User $user, int $number, HideRuleKind $kind, ?Radar $origin): ?bool
    {
        $this->ensureEnabled();
        $radarIds = $origin !== null
            ? [$this->owned($user, $origin)->id]
            : array_values($user->radars()->where('active', true)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());

        if ($radarIds === [] || ($kind === HideRuleKind::Author && ! Config::boolean('radar.author_hide_rules'))) {
            return null;
        }

        $ref = ListingRef::query()->find($this->resolver->survivor($number));
        $target = match ($kind) {
            HideRuleKind::Channel => $ref?->source_channel,
            HideRuleKind::District => $ref?->district_code,
            HideRuleKind::Author => $ref?->author_key,
        };

        return $target === null ? null : $this->store($radarIds, $kind, $target);
    }

    /**
     * Deletes the radar's rules and sets `hidden_count` to 0. It refuses on its own while radars are switched off
     * (`RadarsDisabled`) and for a radar of another user (`ModelNotFoundException`, an attribute comparison), both
     * before any query; callers go through `RadarService::unhide()`, which also holds the user's lock.
     *
     * @internal
     */
    public function clearAll(User $user, Radar $radar): void
    {
        $this->ensureEnabled();

        if ($radar->user_id !== $user->id) {
            throw (new ModelNotFoundException)->setModel(Radar::class, [(string) $radar->getKey()]);
        }

        DB::transaction(function () use ($radar): void {
            $radar->hideRules()->delete();
            Radar::query()->whereKey($radar->getKey())->update(['hidden_count' => 0]);
        });

        $radar->hidden_count = 0;
        $radar->syncOriginalAttribute('hidden_count');
    }

    /**
     * Deletes one rule of the radar (WP-55, DEV-033: the bot's rule list behind `bot.dev033`; the API has no such call),
     * for `RadarService::removeHideRule()`, which holds the user's lock. The switch and the owner first, like
     * `clearAll()`; the rule is looked up through the radar's own rules, so a rule id of another radar (it comes from
     * callback data) deletes nothing. When the last rule goes, `hidden_count` is set to 0, as `clearAll()` does. False
     * when no rule was deleted (already gone): the caller answers the same.
     *
     * @internal
     *
     * @throws RadarsDisabled
     * @throws ModelNotFoundException for a radar of another user
     */
    public function removeOne(User $user, Radar $radar, int $ruleId): bool
    {
        $this->ensureEnabled();

        if ($radar->user_id !== $user->id) {
            throw (new ModelNotFoundException)->setModel(Radar::class, [(string) $radar->getKey()]);
        }

        $removed = DB::transaction(function () use ($radar, $ruleId): bool {
            if ($radar->hideRules()->whereKey($ruleId)->delete() === 0) {
                return false;
            }

            if (! $radar->hideRules()->exists()) {
                Radar::query()->whereKey($radar->getKey())->update(['hidden_count' => 0]);
            }

            return true;
        });

        if ($removed && ! $radar->hideRules()->exists()) {
            $radar->hidden_count = 0;
            $radar->syncOriginalAttribute('hidden_count');
        }

        return $removed;
    }

    /** The rules of the user's own radar (found through `RadarService::find()` or his relation; not checked here). */
    public function rulesFor(Radar $radar): HideRuleSet
    {
        return HideRuleSet::of($radar->hideRules()->get());
    }

    /**
     * The rules of several radars in one query (the list's previews): the ids of the user's own radars, found through
     * his relation; the owner is not checked here.
     *
     * @param  list<string>  $radarIds
     * @return array<string, HideRuleSet> by radar id; a radar without rules has an empty set
     */
    public function rulesForMany(array $radarIds): array
    {
        if ($radarIds === []) {
            return [];
        }

        $rules = RadarHideRule::query()->whereIn('radar_id', $radarIds)->get()->groupBy('radar_id');

        return array_combine($radarIds, array_map(fn (string $id): HideRuleSet => HideRuleSet::of($rules->get($id, [])), $radarIds));
    }

    /** @param  list<string>  $radarIds */
    private function store(array $radarIds, HideRuleKind $kind, string $target): ?bool
    {
        $target = $kind === HideRuleKind::Channel ? HideRuleSet::channel($target) : trim($target);

        if ($target === '' || mb_strlen($target) > self::MAX_TARGET) {
            return null;
        }

        if ($kind === HideRuleKind::Author && ! Config::boolean('radar.author_hide_rules')) {
            return null;
        }

        $now = now();

        return RadarHideRule::query()->insertOrIgnore(array_map(fn (string $radarId): array => [
            'radar_id' => $radarId,
            'kind' => $kind->value,
            'target' => $target,
            'created_at' => $now,
        ], $radarIds)) > 0;
    }

    private function ensureEnabled(): void
    {
        if (! Config::boolean('radar.creation_enabled')) {
            throw new RadarsDisabled;
        }
    }

    /** The radar through the user's radars: a radar of another user is not found, like an unknown one. */
    private function owned(User $user, Radar $radar): Radar
    {
        return $user->radars()->whereKey($radar->getKey())->first()
            ?? throw (new ModelNotFoundException)->setModel(Radar::class, [(string) $radar->getKey()]);
    }
}
