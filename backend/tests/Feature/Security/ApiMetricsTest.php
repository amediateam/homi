<?php

use App\Models\User;
use App\Services\Owner\OwnerPublisher;
use App\Services\Requests\ContactRequestService;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeListingSource;

/*
 * WP-70: every answer of a v1 route is counted once by its status class in `api_responses_total`, the answers of
 * another middleware and of an exception too, and the publish of an owner listing and the contact request once more by
 * result. The answers come from the routes themselves, so the route names the middleware looks for are proven as well.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['owner.enabled' => true, 'owner.allowed_ids' => []]);
    $this->counted = fn (string $metric): array => app(BotMetrics::class)->read($metric);
    $this->signIn = fn (): mixed => Sanctum::actingAs(User::factory()->telegram()->create(), ['app:read', 'app:write']);
});

it('counts an answer of a v1 route once, by its class', function (Closure $send, int $status, string $class): void {
    $send($this)->assertStatus($status);

    expect(($this->counted)('api_responses_total'))->toBe(["status={$class}" => 1])
        ->and(($this->counted)('owner_publish_total'))->toBe([])
        ->and(($this->counted)('contact_request_total'))->toBe([]);
})->with([
    'an answer' => [fn (object $test): mixed => $test->getJson('/api/v1/reference'), 200, '2xx'],
    'no session' => [fn (object $test): mixed => $test->getJson('/api/v1/me'), 401, '4xx'],
    'a source that is down' => [fn (object $test): mixed => $test->getJson('/api/v1/reference', ['X-Stub-Scenario' => 'source_unavailable']), 503, '5xx'],
    'an exception nobody expected' => [function (object $test): mixed {
        FakeListingSource::bind()->failure = new RuntimeException('Synthetic failure.');
        ($test->signIn)();

        return $test->getJson('/api/v1/listings?city=tashkent&deal=rent_long');
    }, 500, '5xx'],
]);

it('counts the 429 of the limiter', function (): void {
    config(['rate_limits.public.per_minute' => 1]);

    $this->getJson('/api/v1/reference')->assertOk();
    $this->getJson('/api/v1/reference')->assertTooManyRequests();

    expect(($this->counted)('api_responses_total'))->toBe(['status=2xx' => 1, 'status=4xx' => 1]);
});

it('counts no address without a route', function (): void {
    $this->getJson('/api/v1/no-such-route')->assertNotFound();

    expect(($this->counted)('api_responses_total'))->toBe([]);
});

it('counts the publish of an owner listing by result', function (string $listing, ?string $scenario, int $status, string $result): void {
    config(['sources.native_stubs' => true]);
    ($this->signIn)();

    $this->postJson("/api/v1/owner/listings/{$listing}/publish", [], $scenario === null ? [] : ['X-Stub-Scenario' => $scenario])->assertStatus($status);

    expect(($this->counted)('owner_publish_total'))->toBe(["result={$result}" => 1])
        ->and(($this->counted)('contact_request_total'))->toBe([])
        ->and(array_sum(($this->counted)('api_responses_total')))->toBe(1);
})->with([
    'published' => ['01JF0000000000000000000003', null, 200, 'ok'],
    'no number' => ['01JF0000000000000000000004', null, 409, 'refused'],
    'not complete' => ['01JF0000000000000000000002', null, 422, 'refused'],
    'too many' => ['01JF0000000000000000000003', 'rate_limited', 429, 'refused'],
    'unavailable' => ['01JF0000000000000000000003', 'source_unavailable', 503, 'unavailable'],
]);

it('counts a publish the closed cabinet refuses', function (): void {
    config(['owner.enabled' => false]);
    ($this->signIn)();

    $this->postJson('/api/v1/owner/listings/01JF0000000000000000000003/publish')->assertForbidden();

    expect(($this->counted)('owner_publish_total'))->toBe(['result=refused' => 1]);
});

it('counts a contact request by result', function (int $number, ?string $scenario, int $status, string $result): void {
    config(['sources.native_stubs' => true]);
    ($this->signIn)();
    $body = ['who' => 'couple', 'people' => 2, 'move_in' => '1 December', 'message' => 'Synthetic message', 'init_data' => 'synthetic'];

    $this->postJson("/api/v1/listings/{$number}/contact-request", $body, $scenario === null ? [] : ['X-Stub-Scenario' => $scenario])->assertStatus($status);

    expect(($this->counted)('contact_request_total'))->toBe(["result={$result}" => 1])
        ->and(($this->counted)('owner_publish_total'))->toBe([])
        ->and(array_sum(($this->counted)('api_responses_total')))->toBe(1);
})->with([
    'created' => [10000001, null, 201, 'ok'],
    'repeated' => [10000002, null, 200, 'ok'],
    'closed' => [10000006, null, 409, 'refused'],
    'too many' => [10000001, 'rate_limited', 429, 'refused'],
    'unavailable' => [10000001, 'source_unavailable', 503, 'unavailable'],
]);

it('counts a failure of HOMI itself as an error of both', function (): void {
    app()->bind(OwnerPublisher::class, fn (): never => throw new RuntimeException('Synthetic failure.'));
    app()->bind(ContactRequestService::class, fn (): never => throw new RuntimeException('Synthetic failure.'));
    ($this->signIn)();

    $this->postJson('/api/v1/owner/listings/01JF0000000000000000000003/publish')->assertServerError();
    $this->postJson('/api/v1/listings/10000001/contact-request', ['who' => 'couple', 'people' => 2, 'move_in' => '1 December', 'message' => 'Synthetic message', 'init_data' => 'synthetic'])->assertServerError();

    expect(($this->counted)('owner_publish_total'))->toBe(['result=error' => 1])
        ->and(($this->counted)('contact_request_total'))->toBe(['result=error' => 1])
        ->and(($this->counted)('api_responses_total'))->toBe(['status=5xx' => 2]);
});
