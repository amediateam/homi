<?php

use App\Services\Search\SearchFilters;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\WizardState;

/*
 * WP-54, unit test 1: the step graph of the wizard — which steps a branch shows, N and M of the header (fix of
 * LB-BOT-015 and LB-BOT-016: M counts the shown steps of the branch, N the position among them), and Back targets when
 * the rooms step is skipped. `tenant` is shown for both rents (legacy, BR-BOT-037), `pets` for long rent only
 * (BR-BOT-038), `rooms` for flats, houses or both (BR-BOT-022).
 */

/** @param  list<string>  $types */
function graphState(string $deal, array $types, string $step = 'deal'): WizardState
{
    $state = WizardState::begin('create');
    $state->step = $step;
    $state->filters = SearchFilters::fromNormalised([
        'city' => 'tashkent', 'deal' => $deal, 'types' => $types, 'districts' => [], 'rooms_min' => null, 'rooms_max' => null,
        'price_min' => null, 'price_max' => null, 'zones' => [], 'near_metro' => false, 'below_median' => false,
        'owner' => 'any', 'tenant' => null, 'pets' => false, 'pets_only' => false, 'furnished' => null, 'renovation' => [],
        'floor_not_first' => false, 'floor_not_last' => false, 'area_min' => null, 'area_max' => null, 'market' => null,
        'appliances' => [], 'posted_days' => null, 'polygon' => null,
    ]);

    return $state;
}

it('shows the steps of each branch and counts M from them', function (string $deal, array $types, array $keys): void {
    $graph = StepGraph::wizard();
    $state = graphState($deal, $types);

    expect(array_map(static fn ($step): string => $step->key(), $graph->shown($state)))->toBe($keys)
        ->and($graph->position($state, 'deal'))->toBe([1, count($keys)]);
})->with([
    'rent_long, apartment (M = 8)' => ['rent_long', ['apartment'], ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets']],
    'rent_long, room (M = 7)' => ['rent_long', ['room'], ['deal', 'object', 'area', 'budget', 'owner', 'tenant', 'pets']],
    'rent_daily, apartment (M = 7)' => ['rent_daily', ['apartment'], ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant']],
    'rent_daily, room (M = 6)' => ['rent_daily', ['room'], ['deal', 'object', 'area', 'budget', 'owner', 'tenant']],
    'sale, apartment (M = 6)' => ['sale', ['apartment'], ['deal', 'object', 'rooms', 'area', 'budget', 'owner']],
    'sale, land (M = 5)' => ['sale', ['land'], ['deal', 'object', 'area', 'budget', 'owner']],
    'rent_long, house (rooms kept)' => ['rent_long', ['house'], ['deal', 'object', 'rooms', 'area', 'budget', 'owner', 'tenant', 'pets']],
    'sale, apartment or house' => ['sale', ['apartment', 'house'], ['deal', 'object', 'rooms', 'area', 'budget', 'owner']],
    'rent_long, commercial' => ['rent_long', ['commercial'], ['deal', 'object', 'area', 'budget', 'owner', 'tenant', 'pets']],
]);

it('numbers N among the shown steps, without a gap when rooms are skipped', function (): void {
    $graph = StepGraph::wizard();
    $room = graphState('rent_long', ['room']);
    $flat = graphState('rent_long', ['apartment']);

    expect($graph->position($room, 'area'))->toBe([3, 7])
        ->and($graph->position($room, 'pets'))->toBe([7, 7])
        ->and($graph->position($flat, 'area'))->toBe([4, 8])
        ->and($graph->position($flat, 'rooms'))->toBe([3, 8])
        ->and($graph->position($room, 'rooms'))->toBeNull()
        ->and($graph->position(graphState('sale', ['land']), 'owner'))->toBe([5, 5]);
});

it('has no position before a deal is chosen: the header says step 1 alone', function (): void {
    expect(StepGraph::wizard()->position(WizardState::begin('create'), 'deal'))->toBeNull();
});

it('goes back to the previous shown step and forward to the next one, then to the end', function (): void {
    $graph = StepGraph::wizard();
    $room = graphState('rent_long', ['room']);
    $flat = graphState('rent_long', ['apartment']);
    $daily = graphState('rent_daily', ['room']);
    $sale = graphState('sale', ['land']);

    expect($graph->previous($room, 'area'))->toBe('object')
        ->and($graph->previous($flat, 'area'))->toBe('rooms')
        ->and($graph->previous($flat, 'deal'))->toBeNull()
        ->and($graph->next($room, 'object'))->toBe('area')
        ->and($graph->next($flat, 'object'))->toBe('rooms')
        ->and($graph->next($flat, 'pets'))->toBe(StepGraph::END)
        ->and($graph->next($daily, 'tenant'))->toBe(StepGraph::END)
        ->and($graph->next($sale, 'owner'))->toBe(StepGraph::END);
});

it('shows tenant for both rents and pets for long rent only', function (): void {
    $graph = StepGraph::wizard();

    expect($graph->step('tenant')?->isShown(graphState('rent_long', ['apartment'])))->toBeTrue()
        ->and($graph->step('tenant')?->isShown(graphState('rent_daily', ['apartment'])))->toBeTrue()
        ->and($graph->step('tenant')?->isShown(graphState('sale', ['apartment'])))->toBeFalse()
        ->and($graph->step('pets')?->isShown(graphState('rent_long', ['apartment'])))->toBeTrue()
        ->and($graph->step('pets')?->isShown(graphState('rent_daily', ['apartment'])))->toBeFalse()
        ->and($graph->step('pets')?->isShown(graphState('sale', ['apartment'])))->toBeFalse();
});

it('keeps the end step outside the numbering and refuses a second step of the same key', function (): void {
    expect(StepGraph::wizard()->step(StepGraph::END))->toBeNull()
        ->and(fn () => new StepGraph([...StepGraph::wizard()->steps(), StepGraph::wizard()->steps()[0]]))->toThrow(LogicException::class);
});
