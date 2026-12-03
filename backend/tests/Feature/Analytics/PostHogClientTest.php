<?php

use App\Exceptions\Analytics\PostHogUnavailable;
use App\Jobs\Analytics\CapturePostHogEvents;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Analytics\DeletionResult;
use App\Services\Analytics\PostHogClient;
use App\Services\Analytics\ServerEvents;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * WP-47: PostHog over the HTTP client (faked) — capture v1 with its payload, the retry that reuses the event uuids
 * and the request id, person deletion through `bulk_delete`, the unconfigured client, and the boot check that keeps
 * staging off the production project.
 */

const POSTHOG_CAPTURE = 'https://eu.i.posthog.com/i/v1/analytics/events';

const POSTHOG_DELETE = 'https://eu.posthog.com/api/projects/4242/persons/bulk_delete';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'analytics.posthog.host' => 'https://eu.i.posthog.com/',
        'analytics.posthog.api_host' => 'https://eu.posthog.com',
        'analytics.posthog.project_key' => 'phc_test_project_key',
        'analytics.posthog.project_id' => '4242',
        'analytics.posthog.personal_api_key' => 'phx_test_personal_key',
    ]);
});

/** The capture job `ServerEvents` queues for the user's event. */
function postHogJob(User $user, string $name, array $props): CapturePostHogEvents
{
    Queue::fake();
    app(ServerEvents::class)->capture($user, $name, $props);

    return Queue::pushed(CapturePostHogEvents::class)->first();
}

it('sends capture v1 with the distinct id and no Telegram id, name, phone or initData', function (): void {
    Http::fake([POSTHOG_CAPTURE => Http::response(['results' => []])]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => 5_550_001_234, 'name' => 'Dilnoza']);

    postHogJob($user, 'app_error', ['v' => 'b42', 'error' => [
        'kind' => 'render', 'name' => 'TypeError', 'message' => 'Dilnoza +998 00 765 43 21', 'source' => 'https://app.homi.uz/#tgWebAppData=user%3D1',
        'screen' => '#tgWebAppData=query_id%3DAA', 'platform' => '+998007654321',
    ]])->handle(app(PostHogClient::class));

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($user): bool {
        $body = $request->body();

        expect($request->url())->toBe(POSTHOG_CAPTURE)
            ->and($request->method())->toBe('POST')
            ->and($request->header('Authorization'))->toBe(['Bearer phc_test_project_key'])
            ->and($request->header('PostHog-Request-Id')[0] ?? '')->not->toBe('')
            ->and(array_keys($request->data()))->toBe(['created_at', 'batch'])
            ->and($request['batch'])->toHaveCount(1)
            ->and($request['batch'][0]['distinct_id'])->toBe($user->analytics_distinct_id)
            ->and($request['batch'][0]['event'])->toBe('app_error')
            ->and($request['batch'][0]['properties']['$lib'])->toBe('homi-server')
            ->and($body)->not->toContain('5550001234')->not->toContain('Dilnoza')->not->toContain('dilnoza')
            ->not->toContain('765 43 21')->not->toContain('007654321')->not->toContain('+998')->not->toContain('tgWebAppData')->not->toContain('query_id');

        return true;
    });
});

it('retries a 503 with the same event uuids and the same PostHog-Request-Id', function (): void {
    Http::fakeSequence(POSTHOG_CAPTURE)->push('', 503)->push(['results' => []]);
    $user = User::factory()->create();
    $job = postHogJob($user, 'listing_shared', ['listing_id' => 7]);

    expect(fn () => $job->handle(app(PostHogClient::class)))->toThrow(PostHogUnavailable::class, 'PostHog answered 503');

    $retry = unserialize(serialize($job));
    $retry->handle(app(PostHogClient::class));

    $sent = Http::recorded()->map(fn (array $pair): array => [$pair[0]['batch'][0]['uuid'], $pair[0]->header('PostHog-Request-Id')[0]])->all();

    expect($sent)->toHaveCount(2)
        ->and($sent[1])->toBe($sent[0])
        ->and($sent[0][0])->toBe($job->events[0]['uuid'])
        ->and($sent[0][1])->toBe($job->requestId);
});

it('retries 404, 408, 429, 5xx and a connection failure, and ends the job on 400, 401, 402, 413, 415', function (int $status, bool $retried): void {
    Http::fake([POSTHOG_CAPTURE => $status === 0 ? Http::failedConnection() : Http::response('', $status)]);
    $job = postHogJob(User::factory()->create(), 'listing_shared', ['listing_id' => 7]);
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        $lines[] = $entry->message.' '.json_encode($entry->context);
    });

    $retried
        ? expect(fn () => $job->handle(app(PostHogClient::class)))->toThrow(PostHogUnavailable::class)
        : $job->handle(app(PostHogClient::class));

    expect(implode("\n", $lines->getArrayCopy()))->not->toContain('phc_test_project_key')->not->toContain('listing_id');
})->with([
    'connection' => [0, true], '404' => [404, true], '408' => [408, true], '429' => [429, true], '500' => [500, true], '503' => [503, true],
    '400' => [400, false], '401' => [401, false], '402' => [402, false], '413' => [413, false], '415' => [415, false],
]);

it('keeps the key and the body out of the exception of a retry', function (): void {
    Http::fake([POSTHOG_CAPTURE => Http::response(['error' => 'busy phc_test_project_key'], 502)]);

    try {
        app(PostHogClient::class)->capture([['event' => 'x', 'uuid' => 'u', 'distinct_id' => 'd', 'timestamp' => 't', 'properties' => ['listing_id' => 7]]], 'r');
        $this->fail('The 502 was taken.');
    } catch (PostHogUnavailable $e) {
        expect($e->getMessage())->toBe('PostHog answered 502; the request may be retried.');
    }
});

it('deletes a person through bulk_delete with the personal key, and counts a person PostHog does not know as done', function (array $answer, string $status): void {
    Http::fake([POSTHOG_DELETE => Http::response($answer, 202)]);

    $result = app(PostHogClient::class)->deletePerson('0194f6c2-0000-7000-8000-000000000001');

    expect($result->status)->toBe($status)->and($result->done())->toBeTrue()->and($result->httpStatus)->toBe(202);
    Http::assertSent(fn (Request $request): bool => $request->url() === POSTHOG_DELETE
        && $request->header('Authorization') === ['Bearer phx_test_personal_key']
        && $request->data() === ['distinct_ids' => ['0194f6c2-0000-7000-8000-000000000001'], 'delete_events' => true, 'delete_recordings' => true]);
})->with([
    'found' => [['persons_found' => 1, 'persons_queued_for_deletion' => 1, 'persons_deleted' => 0, 'deletion_errors' => []], DeletionResult::DELETED],
    'not found' => [['persons_found' => 0, 'persons_queued_for_deletion' => 0, 'persons_deleted' => 0, 'deletion_errors' => []], DeletionResult::NOT_FOUND],
]);

it('answers retry on a 5xx, then deletes on the next call', function (): void {
    Http::fakeSequence(POSTHOG_DELETE)->push('', 500)->push(['persons_found' => 1, 'deletion_errors' => []], 202);
    $client = app(PostHogClient::class);

    $first = $client->deletePerson('d-1');
    $second = $client->deletePerson('d-1');

    expect([$first->status, $first->retryable(), $first->done(), $first->httpStatus])->toBe([DeletionResult::RETRY, true, false, 500])
        ->and($second->status)->toBe(DeletionResult::DELETED);
});

it('maps the other answers of a deletion', function (mixed $answer, string $status): void {
    Http::fake([POSTHOG_DELETE => $answer]);

    expect(app(PostHogClient::class)->deletePerson('d-1')->status)->toBe($status);
})->with([
    'a connection failure' => [fn () => Http::failedConnection(), DeletionResult::RETRY],
    '429' => [fn () => Http::response('', 429), DeletionResult::RETRY],
    'deletion errors' => [fn () => Http::response(['persons_found' => 1, 'deletion_errors' => [['id' => 'x']]], 202), DeletionResult::RETRY],
    '403 missing scope' => [fn () => Http::response(['detail' => 'person:write'], 403), DeletionResult::REFUSED],
    '404 wrong project' => [fn () => Http::response('', 404), DeletionResult::REFUSED],
]);

it('sends nothing while unconfigured: capture false, deletion skipped_not_configured', function (string $key): void {
    Http::fake();
    config(["analytics.posthog.{$key}" => '']);
    $client = app(PostHogClient::class);
    $event = [['event' => 'x', 'uuid' => 'u', 'distinct_id' => 'd', 'timestamp' => 't', 'properties' => []]];

    if (in_array($key, ['host', 'project_key'], true)) {
        expect($client->canCapture())->toBeFalse()->and($client->capture($event, 'r'))->toBeFalse();
    } else {
        expect($client->deletePerson('d-1')->status)->toBe(DeletionResult::SKIPPED_NOT_CONFIGURED);
    }

    Http::assertNothingSent();
})->with(['host', 'project_key', 'api_host', 'project_id', 'personal_api_key']);

it('queues no job and sends nothing while capture is unconfigured', function (): void {
    Http::fake();
    Queue::fake();
    config(['analytics.posthog.host' => '', 'analytics.forward_to_posthog' => true]);

    app(ServerEvents::class)->capture(User::factory()->create(), 'listing_shared', ['listing_id' => 7]);

    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('refuses to boot staging with the production project id', function (string|int $forbidden, string $configured): void {
    config(['analytics.posthog.project_id' => $configured, 'analytics.posthog.forbidden_project_ids.staging' => [$forbidden]]);
    $this->app->instance('env', 'staging');

    try {
        expect(fn () => (new AppServiceProvider($this->app))->refuseForbiddenPostHogProject())->toThrow(LogicException::class, 'POSTHOG_PROJECT_ID');
    } finally {
        $this->app->instance('env', 'testing');
    }
})->with(['as a string' => ['9001', '9001'], 'as an integer' => [9001, ' 9001 ']]);

it('boots staging with its own project, production with any, and a blank project id anywhere', function (string $environment, string $configured): void {
    config(['analytics.posthog.project_id' => $configured, 'analytics.posthog.forbidden_project_ids.staging' => ['9001']]);
    $this->app->instance('env', $environment);

    try {
        expect(fn () => (new AppServiceProvider($this->app))->refuseForbiddenPostHogProject())->not->toThrow(LogicException::class);
    } finally {
        $this->app->instance('env', 'testing');
    }
})->with([
    'staging, its own' => ['staging', '4242'],
    'production, the production id' => ['production', '9001'],
    'staging, blank' => ['staging', ''],
]);

it('fails closed on a forbidden list that is not a list of ids', function (mixed $list): void {
    config(['analytics.posthog.project_id' => '4242', 'analytics.posthog.forbidden_project_ids.staging' => $list]);
    $this->app->instance('env', 'staging');

    try {
        expect(fn () => (new AppServiceProvider($this->app))->refuseForbiddenPostHogProject())->toThrow(LogicException::class, 'forbidden_project_ids');
    } finally {
        $this->app->instance('env', 'testing');
    }
})->with(['a string' => ['9001'], 'a nested list' => [[['9001']]], 'null in the list' => [[null]]]);

it('ships the forbidden lists of staging, local and testing', function (): void {
    expect(array_keys(config('analytics.posthog.forbidden_project_ids')))->toBe(['staging', 'local', 'testing']);
});

it('counts a deletion done only on 202 with an integer persons_found, and asks again on any other success', function (mixed $answer): void {
    Http::fake([POSTHOG_DELETE => $answer]);

    $result = app(PostHogClient::class)->deletePerson('d-1');

    expect($result->status)->toBe(DeletionResult::RETRY)->and($result->done())->toBeFalse();
})->with([
    '200 with HTML' => [fn () => Http::response('<html>proxy ok</html>', 200, ['Content-Type' => 'text/html'])],
    '200 with an empty object' => [fn () => Http::response([], 200)],
    '200 with persons_found' => [fn () => Http::response(['persons_found' => 1, 'deletion_errors' => []], 200)],
    '204 without a body' => [fn () => Http::response('', 204)],
    '202 without persons_found' => [fn () => Http::response(['deletion_errors' => []], 202)],
    '202 with a string persons_found' => [fn () => Http::response(['persons_found' => '1', 'deletion_errors' => []], 202)],
]);

it('follows no redirect on any PostHog call', function (): void {
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options[] = $sent['allow_redirects'] ?? null;

        return Http::response(['persons_found' => 1, 'deletion_errors' => []], 202);
    });

    app(PostHogClient::class)->deletePerson('d-1');
    app(PostHogClient::class)->capture([['event' => 'x', 'uuid' => 'u', 'distinct_id' => 'd', 'timestamp' => 't', 'properties' => []]], 'r');

    expect($options)->toBe([false, false]);
});

it('counts a host that is not https as unconfigured outside local and testing', function (): void {
    Http::fake();
    config(['analytics.posthog.host' => 'http://eu.i.posthog.com', 'analytics.posthog.api_host' => 'http://eu.posthog.com']);
    $client = app(PostHogClient::class);

    expect($client->canCapture())->toBeTrue()->and($client->canDelete())->toBeTrue();

    app()->detectEnvironment(fn (): string => 'staging');

    expect($client->canCapture())->toBeFalse()
        ->and($client->canDelete())->toBeFalse()
        ->and($client->capture([['event' => 'x', 'uuid' => 'u', 'distinct_id' => 'd', 'timestamp' => 't', 'properties' => []]], 'r'))->toBeFalse()
        ->and($client->deletePerson('d-1')->status)->toBe(DeletionResult::SKIPPED_NOT_CONFIGURED);
    Http::assertNothingSent();
});
