<?php

use App\Enums\ContactRequestStatus;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\RequestAnswered;
use App\Events\Requests\RequestDeclined;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "The owner's answers": the table of `RequestAnswers` from every state — each allowed row and every other
 * combination as `409 request_answer_closed` that changes nothing — the ten-minute undo window and the seven-day late
 * window to the second, `FinalizeDecline`, and the owner's block of a seeker after «Оказался риелтором» (DEC-85).
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Queue::fake();
    Event::fake([RequestAnswered::class, RequestDeclined::class]);
    $this->owner = User::factory()->create();
    $this->listing = OwnerListing::factory()->active()->withPhone()->for($this->owner)->create(['number' => 10000001]);
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
});

/** The columns a state sets on a request, as of the clock `2026-12-04 07:00:00 UTC`. */
function raState(string $state): array
{
    $given = ['status' => ContactRequestStatus::Given, 'previous_status' => ContactRequestStatus::Pending];
    $declined = ['status' => ContactRequestStatus::Declined, 'previous_status' => ContactRequestStatus::Pending];

    return match ($state) {
        'pending' => [],
        'given, undo and late open' => [...$given, 'answered_at' => now()->subMinute(), 'undo_until' => now()->addMinutes(9), 'late_until' => now()->addDays(7)->subMinute()],
        'given, undo closed' => [...$given, 'answered_at' => now()->subMinutes(30), 'undo_until' => now()->subMinutes(20), 'late_until' => now()->addDays(7)->subMinutes(30)],
        'given, late closed' => [...$given, 'answered_at' => now()->subDays(8), 'undo_until' => now()->subDays(8)->addMinutes(10), 'late_until' => now()->subDay()],
        'declined, undo open' => [...$declined, 'answered_at' => now()->subMinute(), 'undo_until' => now()->addMinutes(9)],
        'declined, undo closed' => [...$declined, 'answered_at' => now()->subMinutes(30), 'undo_until' => now()->subMinutes(20)],
        'declined with a reason' => [...$declined, 'reason' => 'found', 'answered_at' => now()->subMinutes(30), 'undo_until' => now()->subMinutes(20)],
        'declined with a reason, undo open' => [...$declined, 'reason' => 'found', 'answered_at' => now()->subMinute(), 'undo_until' => now()->addMinutes(9)],
        'agent by reason' => ['status' => ContactRequestStatus::Agent, 'reason' => 'agent', 'agent_marked' => true, 'answered_at' => now()->subHour()],
        'agent by late' => ['status' => ContactRequestStatus::Agent, 'reason' => 'late', 'agent_marked' => true, 'answered_at' => now()->subHour()],
        'expired' => ['status' => ContactRequestStatus::Expired, 'closed_at' => now()->subHour()],
        'cancelled' => ['status' => ContactRequestStatus::Cancelled, 'closed_at' => now()->subHour()],
    };
}

/**
 * Every state, every action, and the status an allowed one ends in; `null` for the 409.
 *
 * @return array<string, array{string, string, ?string}>
 */
function raMatrix(): array
{
    $allowed = [
        'pending' => ['give' => 'given', 'decline' => 'declined', 'reason_agent' => 'agent'],
        'given, undo and late open' => ['late' => 'agent', 'undo' => 'pending'],
        'given, undo closed' => ['late' => 'agent'],
        'declined, undo open' => ['reason_found' => 'declined', 'reason_agent' => 'agent', 'undo' => 'pending'],
        'declined, undo closed' => ['reason_found' => 'declined', 'reason_agent' => 'agent'],
        'declined with a reason, undo open' => ['undo' => 'pending'],
    ];
    $matrix = [];

    foreach (['pending', 'given, undo and late open', 'given, undo closed', 'given, late closed', 'declined, undo open', 'declined, undo closed', 'declined with a reason', 'declined with a reason, undo open', 'agent by reason', 'agent by late', 'expired', 'cancelled'] as $state) {
        foreach (['give', 'decline', 'reason_found', 'reason_agent', 'late', 'undo'] as $action) {
            $matrix["{$state} / {$action}"] = [$state, $action, $allowed[$state][$action] ?? null];
        }
    }

    return $matrix;
}

function raRequest(object $test, string $state, ?User $seeker = null): ContactRequest
{
    return ContactRequest::factory()->on($test->listing)->create([...raState($state), 'seeker_id' => ($seeker ?? User::factory()->create())->id]);
}

function raAnswer(object $test, ContactRequest $request, string $action): TestResponse
{
    return $test->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => $action]);
}

it('answers each action from each state as the table says, and every other combination 409 request_answer_closed without a change', function (string $state, string $action, ?string $ends): void {
    $request = raRequest($this, $state);
    $before = $request->fresh()?->getAttributes();

    $response = raAnswer($this, $request, $action);

    if ($ends === null) {
        $response->assertStatus(409)->assertJsonPath('code', 'request_answer_closed');
        expect($request->fresh()?->getAttributes())->toBe($before)
            ->and(OwnerSeekerBlock::query()->count())->toBe(0);
        Event::assertNotDispatched(RequestAnswered::class);
        Queue::assertNothingPushed();

        return;
    }

    $response->assertOk()->assertJsonPath('data.status', $ends)->assertJsonPath('data.id', $request->id);
    $after = $request->fresh() ?? throw new LogicException;
    expect($after->status->value)->toBe($ends);
    Event::assertDispatchedTimes(RequestAnswered::class, 1);
    Event::assertDispatched(RequestAnswered::class, fn (RequestAnswered $event): bool => $event->requestId === $request->id && $event->action === OwnerRequestAction::from($action));
})->with(raMatrix());

it('gives: given, the undo and late windows open, the previous status is kept', function (): void {
    $request = raRequest($this, 'pending');

    raAnswer($this, $request, 'give')->assertOk()->assertJsonPath('data.can_undo', true)->assertJsonPath('data.can_late', true)->assertJsonPath('data.can_reason', false);

    $row = $request->fresh() ?? throw new LogicException;
    expect($row->status)->toBe(ContactRequestStatus::Given)
        ->and($row->previous_status)->toBe(ContactRequestStatus::Pending)
        ->and($row->answered_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($row->undo_until?->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp())
        ->and($row->late_until?->getTimestamp())->toBe(now()->addDays(7)->getTimestamp());
    Queue::assertNotPushed(FinalizeDecline::class);
});

it('declines: declined, the undo window opens and FinalizeDecline is queued for its end on the default queue', function (): void {
    $request = raRequest($this, 'pending');

    raAnswer($this, $request, 'decline')->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.can_undo', true)->assertJsonPath('data.can_reason', true)->assertJsonPath('data.can_late', false);

    $row = $request->fresh() ?? throw new LogicException;
    expect($row->undo_until?->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp())->and($row->late_until)->toBeNull();
    Queue::assertPushed(FinalizeDecline::class, fn (FinalizeDecline $job): bool => $job->requestId === $request->id
        && $job->answeredAt === $row->answered_at?->getTimestamp()
        && CarbonImmutable::parse($job->delay)->getTimestamp() === $row->undo_until?->getTimestamp()
        && $job->queue === 'default');
    Queue::assertPushed(FinalizeDecline::class, 1);
});

it('takes a reason after a decline: found keeps it declined, agent makes it final and blocks the seeker', function (): void {
    $found = raRequest($this, 'declined, undo closed');
    raAnswer($this, $found, 'reason_found')->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.can_reason', false);
    expect($found->fresh()?->reason)->toBe('found')->and(OwnerSeekerBlock::query()->count())->toBe(0);
    raAnswer($this, $found, 'reason_agent')->assertStatus(409);

    $agent = raRequest($this, 'declined, undo closed');
    raAnswer($this, $agent, 'reason_agent')->assertOk()->assertJsonPath('data.status', 'agent')->assertJsonPath('data.agent_marked', true)
        ->assertJsonPath('data.can_undo', false)->assertJsonPath('data.can_reason', false)->assertJsonPath('data.can_late', false);

    $row = $agent->fresh() ?? throw new LogicException;
    expect($row->only(['status', 'reason', 'agent_marked', 'undo_until']))->toBe(['status' => ContactRequestStatus::Agent, 'reason' => 'agent', 'agent_marked' => true, 'undo_until' => null])
        ->and(OwnerSeekerBlock::query()->sole()->only(['owner_id', 'seeker_id', 'reason']))->toBe(['owner_id' => $this->owner->id, 'seeker_id' => $agent->seeker_id, 'reason' => 'agent']);
});

it('marks a given request late within its window: agent with the reason late, final, and the seeker blocked', function (): void {
    $request = raRequest($this, 'given, undo closed');

    raAnswer($this, $request, 'late')->assertOk()->assertJsonPath('data.status', 'agent')->assertJsonPath('data.agent_marked', true);

    expect($request->fresh()?->only(['status', 'reason', 'agent_marked']))->toBe(['status' => ContactRequestStatus::Agent, 'reason' => 'late', 'agent_marked' => true])
        ->and(OwnerSeekerBlock::query()->sole()->only(['seeker_id', 'reason']))->toBe(['seeker_id' => $request->seeker_id, 'reason' => 'late']);
    raAnswer($this, $request, 'undo')->assertStatus(409)->assertJsonPath('code', 'request_answer_closed');
});

it('undoes a give or a decline at 9 min 59 s and not at 10 min 1 s', function (string $action): void {
    $early = raRequest($this, 'pending');
    $late = raRequest($this, 'pending');
    raAnswer($this, $early, $action)->assertOk();
    raAnswer($this, $late, $action)->assertOk();

    $this->travel(9)->minutes();
    $this->travel(59)->seconds();
    raAnswer($this, $early, 'undo')->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.can_undo', false);
    expect($early->fresh()?->only(['status', 'reason', 'undo_until', 'previous_status', 'answered_at']))
        ->toBe(['status' => ContactRequestStatus::Pending, 'reason' => null, 'undo_until' => null, 'previous_status' => null, 'answered_at' => null]);

    $this->travel(2)->seconds();
    raAnswer($this, $late, 'undo')->assertStatus(409)->assertJsonPath('code', 'request_answer_closed');
    expect($late->fresh()?->status->value)->toBe($action === 'give' ? 'given' : 'declined');
})->with(['give', 'decline']);

it('can undo an undone request again from pending: a second answer, a second window', function (): void {
    $request = raRequest($this, 'pending');
    raAnswer($this, $request, 'give')->assertOk();
    raAnswer($this, $request, 'undo')->assertOk();

    raAnswer($this, $request, 'decline')->assertOk()->assertJsonPath('data.status', 'declined');
    raAnswer($this, $request, 'undo')->assertOk()->assertJsonPath('data.status', 'pending');
});

it('marks late on day 6 and day 7 minus a second, and not on day 7 or day 8', function (): void {
    $six = raRequest($this, 'pending');
    $edge = raRequest($this, 'pending');
    $seven = raRequest($this, 'pending');
    $eight = raRequest($this, 'pending');
    foreach ([$six, $edge, $seven, $eight] as $request) {
        raAnswer($this, $request, 'give')->assertOk();
    }

    $this->travel(6)->days();
    raAnswer($this, $six, 'late')->assertOk()->assertJsonPath('data.status', 'agent');

    $this->travel(1)->days();
    $this->travel(-1)->seconds();
    raAnswer($this, $edge, 'late')->assertOk();

    $this->travel(1)->seconds();
    raAnswer($this, $seven, 'late')->assertStatus(409)->assertJsonPath('code', 'request_answer_closed');

    $this->travel(1)->days();
    raAnswer($this, $eight, 'late')->assertStatus(409)->assertJsonPath('code', 'request_answer_closed');
    expect($eight->fresh()?->status)->toBe(ContactRequestStatus::Given);
});

it('computes the flags of the owner\'s list at read time', function (): void {
    $given = raRequest($this, 'pending');
    raAnswer($this, $given, 'give')->assertOk();
    $declined = raRequest($this, 'pending');
    raAnswer($this, $declined, 'decline')->assertOk();

    $flags = fn (): array => collect($this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertOk()->json('data'))
        ->mapWithKeys(fn (array $row): array => [$row['id'] => [$row['status'], $row['can_undo'], $row['can_reason'], $row['can_late']]])->all();

    expect($flags())->toEqual([$given->id => ['given', true, false, true], $declined->id => ['declined', true, true, false]]);

    $this->travel(11)->minutes();
    expect($flags())->toEqual([$given->id => ['given', false, false, true], $declined->id => ['declined', false, true, false]]);

    $this->travel(7)->days();
    expect($flags())->toEqual([$given->id => ['given', false, false, false], $declined->id => ['declined', false, true, false]]);
});

it('dispatches RequestDeclined from FinalizeDecline while the request is still declined, with its reason, and nothing after an undo', function (): void {
    $declined = raRequest($this, 'pending');
    raAnswer($this, $declined, 'decline')->assertOk();
    $undone = raRequest($this, 'pending');
    raAnswer($this, $undone, 'decline')->assertOk();
    raAnswer($this, $undone, 'undo')->assertOk();
    $found = raRequest($this, 'pending');
    raAnswer($this, $found, 'decline')->assertOk();
    raAnswer($this, $found, 'reason_found')->assertOk();

    $this->travel(11)->minutes();
    foreach ([$declined, $undone, $found] as $request) {
        $answered = $request->fresh()?->answered_at?->getTimestamp() ?? CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC')->getTimestamp();
        (new FinalizeDecline($request->id, $answered))->handle();
    }

    Event::assertDispatchedTimes(RequestDeclined::class, 2);
    Event::assertDispatched(RequestDeclined::class, fn (RequestDeclined $event): bool => $event->requestId === $declined->id && $event->reason === null);
    Event::assertDispatched(RequestDeclined::class, fn (RequestDeclined $event): bool => $event->requestId === $found->id && $event->reason === 'found');
    Event::assertNotDispatched(RequestDeclined::class, fn (RequestDeclined $event): bool => $event->requestId === $undone->id);
});

it('ignores the job of an answer that was undone and replaced: only the job of the current decline dispatches', function (): void {
    $request = raRequest($this, 'pending');
    raAnswer($this, $request, 'decline')->assertOk();
    $first = $request->fresh()?->answered_at?->getTimestamp() ?? 0;
    raAnswer($this, $request, 'undo')->assertOk();
    $this->travel(5)->seconds();
    raAnswer($this, $request, 'decline')->assertOk();
    $second = $request->fresh()?->answered_at?->getTimestamp() ?? 0;

    (new FinalizeDecline($request->id, $first))->handle();
    Event::assertNotDispatched(RequestDeclined::class);

    $this->travel(11)->minutes();
    (new FinalizeDecline($request->id, $second))->handle();
    Event::assertDispatchedTimes(RequestDeclined::class, 1);
    expect($second - $first)->toBe(5);
});

it('does nothing for a request that is gone or was given, and queues no job for a give or a late mark', function (): void {
    $given = raRequest($this, 'pending');
    raAnswer($this, $given, 'give')->assertOk();
    $late = raRequest($this, 'given, undo closed');
    raAnswer($this, $late, 'late')->assertOk();

    (new FinalizeDecline($given->id, $given->fresh()?->answered_at?->getTimestamp() ?? 0))->handle();
    (new FinalizeDecline('01JH0000000000000000000000', 1))->handle();

    Event::assertNotDispatched(RequestDeclined::class);
    Queue::assertNotPushed(FinalizeDecline::class);
});

it('refuses a pending request marked a realtor after the same ten minutes as a decline, so the timing does not tell why; the soft refusal carries the reason', function (): void {
    $request = raRequest($this, 'pending');

    raAnswer($this, $request, 'reason_agent')->assertOk()->assertJsonPath('data.status', 'agent');

    Queue::assertPushed(FinalizeDecline::class, fn (FinalizeDecline $job): bool => $job->requestId === $request->id
        && $job->delay instanceof DateTimeInterface && $job->delay->getTimestamp() === now()->addMinutes(10)->getTimestamp());
    (new FinalizeDecline($request->id, $request->fresh()?->answered_at?->getTimestamp() ?? 0))->handle();
    Event::assertDispatched(RequestDeclined::class, fn (RequestDeclined $event): bool => $event->requestId === $request->id && $event->reason === 'agent');
});

it('carries ids, an action and a reason in the events and the job: no name, message or move_in', function (): void {
    $request = raRequest($this, 'pending');

    raAnswer($this, $request, 'decline')->assertOk();
    (new FinalizeDecline($request->id, $request->fresh()?->answered_at?->getTimestamp() ?? 0))->handle();

    $payloads = serialize(Queue::pushedJobs()).serialize(Event::dispatched(RequestAnswered::class)).serialize(Event::dispatched(RequestDeclined::class));
    expect($payloads)->not->toContain('Dilnoza')->not->toContain('We would like')->not->toContain('next week');
});

it('closes the owner\'s other flats to a seeker marked a realtor: 409 request_closed, the marked one reads declined, another owner\'s flats stay open', function (): void {
    $seeker = RequestFixtures::seeker();
    $other = RequestFixtures::listing(['number' => 10000002], $this->owner);
    $elsewhere = RequestFixtures::listing(['number' => 10000003]);
    $request = raRequest($this, 'pending', $seeker);

    raAnswer($this, $request, 'reason_agent')->assertOk();

    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    $this->postJson("/api/v1/listings/{$other->number}/contact-request", RequestFixtures::body($seeker))->assertStatus(409)->assertJsonPath('code', 'request_closed');
    expect(ContactRequest::query()->where('listing_number', $other->number)->count())->toBe(0);

    // DEC-85 closes the *other* listings: on the marked one the seeker still reads his request, as `declined`.
    $this->postJson("/api/v1/listings/{$request->listing_number}/contact-request", RequestFixtures::body($seeker))->assertOk()->assertJsonPath('data.status', 'declined');

    $this->postJson("/api/v1/listings/{$elsewhere->number}/contact-request", RequestFixtures::body($seeker))->assertCreated();
});

it('closes them the same way after a late mark, and keeps one block row for two marks of the same seeker', function (): void {
    $seeker = RequestFixtures::seeker();
    $other = RequestFixtures::listing(['number' => 10000002], $this->owner);
    $first = raRequest($this, 'given, undo closed', $seeker);
    $second = ContactRequest::factory()->on($other)->create([...raState('given, undo closed'), 'seeker_id' => $seeker->id]);

    raAnswer($this, $first, 'late')->assertOk();
    raAnswer($this, $second, 'late')->assertOk();

    expect(OwnerSeekerBlock::query()->count())->toBe(1);
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    $third = RequestFixtures::listing(['number' => 10000004], $this->owner);
    $this->postJson("/api/v1/listings/{$third->number}/contact-request", RequestFixtures::body($seeker))->assertStatus(409)->assertJsonPath('code', 'request_closed');
});

it('answers while the cabinet\'s switch is off (DEC-81)', function (): void {
    $request = raRequest($this, 'pending');
    config(['owner.enabled' => false]);

    raAnswer($this, $request, 'give')->assertOk()->assertJsonPath('data.status', 'given');
});

it('refuses an unknown action and a body without one with 422, and changes nothing', function (): void {
    $request = raRequest($this, 'pending');

    raAnswer($this, $request, 'accept')->assertStatus(422)->assertJsonValidationErrors(['action']);
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", [])->assertStatus(422);

    expect($request->fresh()?->status)->toBe(ContactRequestStatus::Pending);
});
