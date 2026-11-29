<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Enums\Identity\BotChatState;
use App\Enums\Radar\HideRuleKind;
use App\Events\Delivery\DeliveryDue;
use App\Models\AccessGrant;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarFilterSet;
use App\Models\RadarHideRule;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\RadarMatcher;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingSummary;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\ListingArrays;
use Tests\Support\SimulatedQueryFailure;

/*
 * WP-46, step 7 (task `KV-BE-108`): `RadarMatcher::fanOut()` hands one new listing of a filter set to the delivery
 * planner, once per user whose active radar holds that set. The radars are read in chunks of `radar.fanout_chunk`
 * with their users; per chunk one query per rule drops the users who blocked access, whose chat is unreachable (with
 * `radar.require_chat`), who hid the listing, blocked its author or received it already; then the radar's hide rule,
 * which adds 1 to `hidden_count`. A listing HOMI's votes mark as rented reaches nobody. Each remaining pair is planned
 * in its own transaction, after the radar is read again: one listing in two sets of one user is one outbox row, an
 * instant radar winning over a digest one.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    Event::fake([DeliveryDue::class]);
    config(['radar.require_chat' => false]);
    $this->set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    $this->matcher = app(RadarMatcher::class);
});

/** @param  array<string, mixed>  $overrides */
function matcherListing(int $number = 100001, array $overrides = []): ListingSummary
{
    return ListingSummary::fromArray(ListingArrays::preview([
        'number' => $number,
        'district' => ['code' => 'chilanzar', 'name' => 'Чиланзарский'],
        'source_ref' => ['channel' => 'kvartiry_tashkent', 'post_id' => 501],
        ...$overrides,
    ]));
}

/** @param  array<string, mixed>  $attributes */
function matcherRadar(array $filters = ['price_max' => 700], array $attributes = []): Radar
{
    return Radar::factory()->filters($filters)->create($attributes);
}

/** @return list<int> the users with an outbox row of the listing */
function plannedUsers(int $number = 100001): array
{
    return RadarOutboxItem::query()->where('listing_number', $number)->orderBy('user_id')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
}

it('plans the listing once for every user whose active radar holds the set, with the release of his settings', function (): void {
    $instant = matcherRadar();
    $digest = matcherRadar(attributes: ['mode' => 'digest']);
    matcherRadar(attributes: ['active' => false]);
    matcherRadar(['price_max' => 800]);

    $planned = $this->matcher->fanOut($this->set, matcherListing());

    $rows = RadarOutboxItem::query()->orderBy('user_id')->get();
    expect($planned)->toBe(2)
        ->and($rows->pluck('user_id')->all())->toBe([$instant->user_id, $digest->user_id])
        ->and($rows->pluck('radar_id')->all())->toBe([$instant->id, $digest->id])
        ->and($rows->pluck('kind')->all())->toBe([OutboxKind::Instant, OutboxKind::Digest])
        ->and($rows->map(fn (RadarOutboxItem $row): string => $row->release_at->toDateTimeString())->all())->toBe(['2026-11-27 05:00:00', '2026-11-28 04:00:00'])
        ->and($rows->pluck('source_channel')->unique()->all())->toBe(['kvartiry_tashkent'])
        ->and($rows->pluck('source_post_id')->unique()->all())->toBe([501]);
    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $instant->user_id);
});

it('drops a user by each rule, one rule at a time, and plans the others', function (Closure $exclude): void {
    $excluded = matcherRadar();
    $other = matcherRadar();
    $exclude($excluded);

    $planned = $this->matcher->fanOut($this->set, matcherListing());

    expect($planned)->toBe(1)
        ->and(plannedUsers())->toBe([$other->user_id])
        ->and($excluded->fresh()?->hidden_count)->toBe(0);
})->with([
    'access blocked' => [fn (Radar $radar) => AccessGrant::factory()->blocked()->create(['user_id' => $radar->user_id])],
    'chat unreachable, with radar.require_chat' => [function (Radar $radar): void {
        config(['radar.require_chat' => true]);
        User::query()->whereKey($radar->user_id)->update(['bot_chat_state' => BotChatState::Blocked->value]);
        User::query()->whereKeyNot($radar->user_id)->update(['bot_chat_state' => BotChatState::Active->value]);
    }],
    'listing hidden' => [fn (Radar $radar) => HiddenListing::factory()->create(['user_id' => $radar->user_id, 'listing_number' => 100001])],
    'author blocked' => [function (Radar $radar): void {
        ListingRef::factory()->ofAuthor('phone:'.str_repeat('a', 32))->create(['listing_number' => 100001]);
        BlockedAuthor::factory()->create(['user_id' => $radar->user_id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    }],
    'already delivered' => [fn (Radar $radar) => RadarDelivery::factory()->create(['user_id' => $radar->user_id, 'listing_number' => 100001])],
]);

it('plans for a user whose chat is unreachable while radar.require_chat is off', function (): void {
    $radar = matcherRadar();
    User::query()->whereKey($radar->user_id)->update(['bot_chat_state' => BotChatState::Blocked->value]);

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(1);
});

it('holds the listing back from a radar whose hide rule matches it and adds 1 to its hidden_count', function (Closure $rule): void {
    $held = matcherRadar();
    $other = matcherRadar();
    $rule($held);

    $planned = $this->matcher->fanOut($this->set, matcherListing());

    expect($planned)->toBe(1)
        ->and(plannedUsers())->toBe([$other->user_id])
        ->and($held->fresh()?->hidden_count)->toBe(1)
        ->and($other->fresh()?->hidden_count)->toBe(0)
        ->and($held->fresh()?->updated_at?->toDateTimeString())->toBe($held->updated_at->toDateTimeString());
})->with([
    'the channel, without @ and case' => [fn (Radar $radar) => RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent'])],
    'the district of the summary' => [fn (Radar $radar) => RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::District, 'target' => 'chilanzar'])],
    'the author filed in listing_refs' => [function (Radar $radar): void {
        ListingRef::factory()->ofAuthor('phone:'.str_repeat('b', 32))->create(['listing_number' => 100001]);
        RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)]);
    }],
]);

it('reads the channel and district of listing_refs when the summary has none', function (): void {
    $held = matcherRadar();
    ListingRef::factory()->create(['listing_number' => 100001, 'source_channel' => 'Kvartiry_Tashkent', 'district_code' => 'yunusobod']);
    RadarHideRule::factory()->create(['radar_id' => $held->id, 'kind' => HideRuleKind::District, 'target' => 'yunusobod']);
    $other = matcherRadar();
    RadarHideRule::factory()->create(['radar_id' => $other->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent']);

    $planned = $this->matcher->fanOut($this->set, matcherListing(overrides: ['district' => null, 'source_ref' => null]));

    expect($planned)->toBe(0)
        ->and([$held->fresh()?->hidden_count, $other->fresh()?->hidden_count])->toBe([1, 1]);
});

it('counts a hide rule only for a pair no other rule dropped', function (): void {
    $hidden = matcherRadar();
    HiddenListing::factory()->create(['user_id' => $hidden->user_id, 'listing_number' => 100001]);
    $delivered = matcherRadar();
    RadarDelivery::factory()->create(['user_id' => $delivered->user_id, 'listing_number' => 100001]);

    foreach ([$hidden, $delivered] as $radar) {
        RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent']);
    }

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(0)
        ->and([$hidden->fresh()?->hidden_count, $delivered->fresh()?->hidden_count])->toBe([0, 0]);
});

it('plans nothing for a listing HOMI\'s votes mark as rented', function (): void {
    $radar = matcherRadar();
    ListingMark::factory()->create(['listing_number' => 100001]);
    RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent']);

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(0)
        ->and(RadarOutboxItem::query()->count())->toBe(0)
        ->and($radar->fresh()?->hidden_count)->toBe(0);
});

it('writes one outbox row for a listing in two sets of one user, the instant radar winning', function (string $firstMode, string $secondMode): void {
    $user = User::factory()->create();
    $first = Radar::factory()->for($user)->filters(['price_max' => 700])->create(['mode' => $firstMode]);
    $second = Radar::factory()->for($user)->filters(['price_max' => 800])->create(['mode' => $secondMode]);
    $other = RadarFilterSet::factory()->filters(['price_max' => 800])->create();

    $this->matcher->fanOut($this->set, matcherListing());
    $this->matcher->fanOut($other, matcherListing());

    $row = RadarOutboxItem::query()->sole();
    expect($row->kind)->toBe(OutboxKind::Instant)
        ->and($row->radar_id)->toBe($firstMode === 'instant' ? $first->id : $second->id);
})->with([
    'digest, then instant: upgraded' => ['digest', 'instant'],
    'instant, then digest: kept' => ['instant', 'digest'],
]);

it('fans out to the radars of its own area only, not to a polygon twin with the same hash', function (): void {
    $square = [[41.30, 69.20], [41.30, 69.30], [41.35, 69.30], [41.35, 69.20]];
    $bowTie = [[41.30, 69.20], [41.35, 69.30], [41.30, 69.30], [41.35, 69.20]];
    $mine = matcherRadar(['polygon' => $square]);
    $twin = matcherRadar(['polygon' => $bowTie]);
    $set = RadarFilterSet::factory()->filters(['polygon' => $square])->create();

    expect($this->matcher->fanOut($set, matcherListing()))->toBe(1)
        ->and($twin->filters_hash)->toBe($mine->filters_hash)
        ->and(plannedUsers())->toBe([$mine->user_id]);
});

it('reads 1 200 radars in chunks of 500 with one query per rule per chunk, and plans every user once', function (): void {
    config(['radar.fanout_chunk' => 500]);
    $users = User::factory()->count(1200)->create();
    $now = now();
    Radar::query()->insert($users->map(fn (User $user, int $i): array => [
        'id' => (string) str()->ulid(),
        'user_id' => $user->id,
        ...array_map(fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value, Radar::filterAttributes($this->set->searchFilters())),
        'active' => true, 'mode' => 'instant', 'hidden_count' => 0, 'created_at' => $now, 'updated_at' => $now,
    ])->all());
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $planned = $this->matcher->fanOut($this->set, matcherListing());

    $count = fn (string $needle): int => count(array_filter($queries, fn (string $sql): bool => str_contains($sql, $needle)));
    expect($planned)->toBe(1200)
        ->and(RadarOutboxItem::query()->distinct()->count('user_id'))->toBe(1200)
        ->and($count('limit 500'))->toBe(3)
        ->and($count('from "hidden_listings"'))->toBe(3)
        ->and($count('from "access_grants"'))->toBe(3)
        ->and($count('from "radar_hide_rules"'))->toBe(3);
});

it('logs a warning, with ids only, when one listing reaches more users than radar.fanout_warn', function (int $radars, bool $warned): void {
    config(['radar.fanout_warn' => 2]);
    Log::spy();

    for ($i = 0; $i < $radars; $i++) {
        matcherRadar();
    }

    $this->matcher->fanOut($this->set, matcherListing());

    if ($warned) {
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['set' => $this->set->key, 'listing' => 100001, 'users' => 3]);
    } else {
        Log::shouldNotHaveReceived('warning');
    }

    Log::shouldNotHaveReceived('error');
    expect(RadarOutboxItem::query()->count())->toBe($radars);
})->with([
    'three users' => [3, true],
    'two users' => [2, false],
]);

it('reports a pair that throws, with ids only, and plans every other user of the set', function (Closure $poison): void {
    $this->allowPairFailures = true;
    Log::spy();
    $first = matcherRadar();
    $bad = matcherRadar();
    $poison($bad);
    $last = matcherRadar();

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(2)
        ->and(plannedUsers())->toBe([$first->user_id, $last->user_id]);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['set', 'listing', 'user', 'radar', 'exception']
        && $context['set'] === $this->set->key && $context['listing'] === 100001 && $context['user'] === $bad->user_id && $context['radar'] === $bad->id
        && is_string($context['exception']) && class_exists($context['exception']));
})->with([
    'a stored quiet hour that is not a whole hour' => [fn (Radar $radar) => UserSetting::factory()->for($radar->user)->create(['quiet_start' => '08:30:00', 'quiet_end' => '09:00:00'])],
    'stored filters that do not read' => [fn (Radar $radar) => DB::table('radars')->where('id', $radar->id)->update(['filters' => json_encode(['city' => 'tashkent'])])],
]);

it('tries a pair once more after a deadlock or a serialization failure, and plans it without an error', function (string $state): void {
    Log::spy();
    $radar = matcherRadar();
    $failure = SimulatedQueryFailure::onPairRead($state, times: 1);

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(1)
        ->and($failure->thrown)->toBe(1)
        ->and(plannedUsers())->toBe([$radar->user_id]);
    Log::shouldNotHaveReceived('error');
})->with(['a deadlock' => '40P01', 'a serialization failure' => '40001']);

it('stops the fan-out on a lost connection, an exhausted resource or a second deadlock, with one error line of ids, and plans nobody after it', function (string $state, ?string $words = null): void {
    Log::spy();
    matcherRadar();
    matcherRadar();
    $failure = SimulatedQueryFailure::onPairRead($state, words: $words);

    expect(fn () => $this->matcher->fanOut($this->set, matcherListing()))->toThrow(PDOException::class);

    expect($failure->thrown)->toBe(in_array($state, ['40P01', '40001'], true) ? 2 : 1)
        ->and(RadarOutboxItem::query()->count())->toBe(0);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'A radar fan-out stopped on a database failure')
        && array_keys($context) === ['set', 'listing', 'user', 'radar', 'exception', 'sqlstate'] && $context['sqlstate'] === $state);
})->with([
    'a lost connection (08006)' => '08006',
    'an administrator shutdown (57P01)' => '57P01',
    'too many connections (53300)' => '53300',
    'a deadlock twice (40P01)' => '40P01',
    'a serialization failure twice (40001)' => '40001',
    'a dropped connection pdo_pgsql reports as HY000' => ['HY000', 'General error: 7 server closed the connection unexpectedly'],
]);

it('isolates a pair whose query fails for a reason of its own, as any other exception of a pair', function (): void {
    $this->allowPairFailures = true;
    Log::spy();
    $first = matcherRadar();
    $last = matcherRadar();
    SimulatedQueryFailure::onPairRead('22P02', times: 1);

    expect($this->matcher->fanOut($this->set, matcherListing()))->toBe(1)
        ->and(plannedUsers())->toBe([$last->user_id]);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'A radar pair failed') && $context['user'] === $first->user_id);
});

it('logs the fanout_warn warning from a count before it plans the first pair, so a fan-out that runs long is still reported', function (): void {
    config(['radar.fanout_warn' => 2]);
    matcherRadar();
    matcherRadar();
    matcherRadar();
    $order = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$order): void {
        $order[] = 'warning';
    });
    DB::listen(function (QueryExecuted $query) use (&$order): void {
        if (preg_match('/^insert .*into "radar_outbox"/', $query->sql) === 1) {
            $order[] = 'plan';
        }
    });

    $this->matcher->fanOut($this->set, matcherListing());

    expect($order)->toBe(['warning', 'plan', 'plan', 'plan']);
});

it('changes nothing when the same listing is fanned out again', function (): void {
    matcherRadar();
    matcherRadar(attributes: ['mode' => 'digest']);
    $this->matcher->fanOut($this->set, matcherListing());
    $before = RadarOutboxItem::query()->orderBy('id')->get()->toArray();

    Date::setTestNow('2026-11-27 05:05:00');
    $planned = $this->matcher->fanOut($this->set, matcherListing());

    expect($planned)->toBe(0)
        ->and(RadarOutboxItem::query()->orderBy('id')->get()->toArray())->toBe($before);
});

it('leaves a pair planned before a starter claim to fail as a duplicate at its own claim, so it is sent once', function (): void {
    $radar = matcherRadar();
    $this->matcher->fanOut($this->set, matcherListing());
    $user = $radar->user;

    $starter = app(DeliveryLedger::class)->claim($user, new ListingPointer(100001, 'kvartiry_tashkent', 501), $radar, DeliveryOrigin::Starter);
    $claimed = app(RadarOutbox::class)->claim(OutboxItem::fromModel(RadarOutboxItem::query()->sole()));

    expect($starter)->toBeTrue()
        ->and($claimed)->toBeFalse()
        ->and(RadarOutboxItem::query()->sole()->fail_reason)->toBe('duplicate')
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});
