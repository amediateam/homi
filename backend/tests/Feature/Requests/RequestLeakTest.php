<?php

use App\Events\Requests\RequestExpired;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\CommandWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\ModelWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Laravel\Telescope\Watchers\RequestWatcher;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\DatabaseScan;
use Tests\Support\InitDataSigner;
use Tests\Support\RequestFixtures;

/*
 * WP-85, SEC-REQ-053 and "Leak protections" of WP-84: the seeker's message, `move_in`, first name and the raw
 * `init_data` reach no log line, no queued job, no dispatched event of the package, no Telescope entry and no failed
 * query's message, after a request, an answer and an expiry; no column but the three of `contact_requests` holds them.
 */

const LEAK_NAME = 'Leakyname';
const LEAK_MESSAGE = 'LEAKMSG-1f3a';
const LEAK_MOVE_IN = 'LEAKMOVE-9z';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->seeker = RequestFixtures::seeker();
    $this->first = RequestFixtures::listing(['number' => 10000001]);
    $this->second = RequestFixtures::listing(['number' => 10000002]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $this->initData = RequestFixtures::initData($this->seeker, ['user' => ['first_name' => LEAK_NAME]]);
    $this->hash = (string) InitDataSigner::field($this->initData, 'hash');
});

/** @return list<string> what must be found nowhere */
function leakNeedles053(object $test): array
{
    return [LEAK_NAME, LEAK_MESSAGE, LEAK_MOVE_IN, $test->initData, $test->hash, 'AAHdF6IQAAAAAN0XohDhrOrc', rawurlencode(LEAK_NAME)];
}

function leakFound053(string $haystack, object $test): bool
{
    return array_any(leakNeedles053($test), fn (string $needle): bool => str_contains($haystack, $needle));
}

/** A request, its answer, an expiry and a decline's end, as a seeker and an owner make them. */
function leakFlow(object $test): void
{
    $body = RequestFixtures::body($test->seeker, ['message' => LEAK_MESSAGE, 'move_in' => LEAK_MOVE_IN, 'init_data' => $test->initData]);
    $test->postJson('/api/v1/listings/10000001/contact-request', $body)->assertCreated();
    $test->postJson('/api/v1/listings/10000002/contact-request', $body)->assertCreated();

    $owner = User::query()->findOrFail($test->first->user_id);
    $request = ContactRequest::query()->where('listing_number', 10000001)->sole();
    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $test->getJson("/api/v1/owner/listings/{$test->first->id}/requests")->assertOk();
    $test->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'decline'])->assertOk();
    (new FinalizeDecline($request->id, $request->fresh()?->answered_at?->getTimestamp() ?? 0))->handle();

    $test->travel(49)->hours();
    Artisan::call('requests:expire');
    Sanctum::actingAs($test->seeker, ['app:read', 'app:write']);
    $test->getJson('/api/v1/listings/10000002')->assertOk();
}

it('leaves no line of the log, no queued job and no dispatched event of the package with a seeker\'s text or launch value', function (): void {
    Queue::fake();
    config(['logging.default' => 'null']);
    $logged = [];
    $events = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });
    Event::listen('*', function (string $name, array $payload) use (&$events): void {
        $event = $payload[0] ?? null;

        if (is_object($event) && str_starts_with($event::class, 'App\\Events\\')) {
            $events[] = $event::class.' '.serialize($event);
        }
    });

    leakFlow($this);

    $jobs = collect(Queue::pushedJobs())->flatten()->map(fn (mixed $job): string => serialize($job))->implode("\n");
    expect($events)->not->toBe([])
        ->and(implode("\n", $events))->toContain(RequestExpired::class)
        ->and(leakFound053(implode("\n", $logged), $this))->toBeFalse()
        ->and($jobs)->not->toBe('')->and(leakFound053($jobs, $this))->toBeFalse()
        ->and(leakFound053(implode("\n", $events), $this))->toBeFalse();
});

it('keeps the texts in the three columns of contact_requests and nowhere else in the database', function (): void {
    leakFlow($this);

    $hits = DatabaseScan::find([LEAK_NAME, LEAK_MESSAGE, LEAK_MOVE_IN, $this->hash, 'AAHdF6IQAAAAAN0XohDhrOrc']);
    sort($hits);

    expect($hits)->toBe([
        'contact_requests.message = '.LEAK_MESSAGE,
        'contact_requests.move_in = '.LEAK_MOVE_IN,
        'contact_requests.seeker_first_name = '.LEAK_NAME,
    ]);
});

it('hides the three texts from a model\'s array and JSON form', function (): void {
    leakFlow($this);

    $request = ContactRequest::query()->where('listing_number', 10000001)->firstOrFail();

    expect(leakFound053(json_encode($request->toArray()).$request->toJson(), $this))->toBeFalse()
        ->and(array_keys($request->toArray()))->not->toContain('message')->not->toContain('move_in')->not->toContain('seeker_first_name');
});

it('maps a failed query on contact_requests to placeholders and SQLSTATE, with no text in its message, trace, context or string form', function (): void {
    ini_set('zend.exception_ignore_args', '0');
    $bindings = [LEAK_NAME, LEAK_MESSAGE, LEAK_MOVE_IN, $this->initData];
    $pdo = new PDOException('SQLSTATE[22001]: String data, right truncated: 7 ERROR: value too long, Failing row contains ('.LEAK_MESSAGE.', '.LEAK_MOVE_IN.', '.LEAK_NAME.').');
    $pdo->errorInfo = ['22001', 7, 'value too long, Failing row contains ('.LEAK_MESSAGE.').'];
    $failed = new QueryException('pgsql', 'insert into "contact_requests" ("seeker_first_name", "message", "move_in") values (?, ?, ?)', $bindings, $pdo);

    $mapped = PersonalWrites::map($failed);

    expect($mapped)->toBeInstanceOf(PersonalDataWriteFailed::class)
        ->and($mapped->getPrevious())->toBeNull()
        ->and($mapped->context())->toBe(['sql' => 'insert into "contact_requests" ("seeker_first_name", "message", "move_in") values (?, ?, ?)', 'sqlstate' => '22001'])
        ->and(leakFound053($mapped->getMessage().json_encode($mapped->context()).(string) $mapped.$mapped->getTraceAsString(), $this))->toBeFalse();
});

it('maps a real failed insert of a request the same way', function (): void {
    ini_set('zend.exception_ignore_args', '0');

    try {
        PersonalWrites::run(fn () => ContactRequest::query()->create([
            'owner_listing_id' => $this->first->id, 'listing_number' => 10000001, 'seeker_id' => $this->seeker->id, 'owner_id' => $this->first->user_id,
            'who' => 'one', 'people' => null, 'move_in' => LEAK_MOVE_IN, 'message' => LEAK_MESSAGE, 'seeker_first_name' => LEAK_NAME, 'status' => 'pending',
        ]));
        $failure = null;
    } catch (Throwable $failure) {
    }

    expect($failure)->toBeInstanceOf(PersonalDataWriteFailed::class)
        ->and(leakFound053($failure->getMessage().(string) $failure.$failure->getTraceAsString().json_encode($failure->context()), $this))->toBeFalse();
});

it('answers a failed write of a request 503 source_unavailable and reports it without the texts', function (): void {
    ini_set('zend.exception_ignore_args', '0');
    config(['logging.default' => 'null']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).($event->context['exception'] ?? '');
    });
    ContactRequest::creating(function (ContactRequest $request): void {
        $pdo = new PDOException('SQLSTATE[22001]: value too long: Failing row contains ('.LEAK_MESSAGE.', '.LEAK_MOVE_IN.')');
        $pdo->errorInfo = ['22001', 7, 'value too long'];

        throw new QueryException('pgsql', 'insert into "contact_requests" ("message", "move_in", "seeker_first_name") values (?, ?, ?)', [$request->message, $request->move_in, $request->seeker_first_name], $pdo);
    });

    $response = $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($this->seeker, ['message' => LEAK_MESSAGE, 'move_in' => LEAK_MOVE_IN, 'init_data' => $this->initData]))
        ->assertStatus(503)->assertJsonPath('code', 'source_unavailable');

    expect(ContactRequest::query()->count())->toBe(0)
        ->and(leakFound053($response->getContent(), $this))->toBeFalse()
        ->and(implode("\n", $logged))->not->toBe('')->and(leakFound053(implode("\n", $logged), $this))->toBeFalse();
});

/** Whether every Telescope filter keeps the entry. */
function leakTelescopeKeeps(IncomingEntry $entry): bool
{
    return collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));
}

it('keeps no Telescope entry of the request commands, the answer and request routes, the package\'s jobs, its queries and models', function (): void {
    config(['telescope.record_all' => true]);

    expect(leakTelescopeKeeps(IncomingEntry::make(['command' => 'requests:expire', 'arguments' => [], 'options' => []])->type(EntryType::COMMAND)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['command' => 'requests:block', 'arguments' => ['user' => '7'], 'options' => ['reason' => 'free text']])->type(EntryType::COMMAND)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['command' => 'requests:unblock', 'arguments' => ['user' => '7'], 'options' => []])->type(EntryType::COMMAND)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['command' => 'requests:prune-texts'])->type(EntryType::COMMAND)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['command' => 'radars:poll'])->type(EntryType::COMMAND)))->toBeTrue()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['uri' => '/api/v1/owner/requests/01JH0000000000000000000000/answer', 'controller_action' => null, 'response_status' => 200])->type(EntryType::REQUEST)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['uri' => '/api/v1/owner/listings/01JH0000000000000000000000/requests', 'controller_action' => null, 'response_status' => 200])->type(EntryType::REQUEST)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['uri' => '/api/v1/listings/10000001/contact-request', 'controller_action' => null, 'response_status' => 201])->type(EntryType::REQUEST)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['name' => 'App\Jobs\Requests\FinalizeDecline', 'status' => 'processed'])->type(EntryType::JOB)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['sql' => 'update "contact_requests" set "message" = \'x\' where "id" = \'01JH\''])->type(EntryType::QUERY)))->toBeFalse()
        ->and(leakTelescopeKeeps(IncomingEntry::make(['model' => 'App\Models\ContactRequest:01JH0000000000000000000000', 'action' => 'updated'])->type(EntryType::MODEL)))->toBeFalse();
});

it('stores no Telescope entry holding a text or a launch value when Telescope records everything through a request, an answer and an expiry', function (): void {
    config(['telescope.record_all' => true]);
    Queue::fake();

    foreach ([new RequestWatcher(['size_limit' => 64]), new QueryWatcher(['slow' => 0]), new ModelWatcher(['events' => ['eloquent.*']]), new JobWatcher, new CommandWatcher([])] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        leakFlow($this);
        foreach (['requests:expire', 'requests:block', 'radars:poll'] as $command) {
            event(new CommandFinished($command, new ArrayInput([]), new NullOutput, 0));
        }

        $this->getJson('/api/v1/me')->assertOk();

        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $entries = DB::table('telescope_entries')->get(['type', 'content']);
    $text = str_replace('\\/', '/', $entries->pluck('content')->implode("\n"));
    $commands = $entries->where('type', 'command')->map(fn (object $entry): mixed => json_decode($entry->content, true)['command'] ?? null)->values()->all();
    $requests = $entries->where('type', 'request')->map(fn (object $entry): mixed => json_decode($entry->content, true)['uri'] ?? null)->values()->all();

    expect($entries->where('type', 'query')->count())->toBeGreaterThan(0)
        ->and($commands)->toContain('radars:poll')->not->toContain('requests:expire')->not->toContain('requests:block')
        ->and($requests)->not->toContain('/api/v1/listings/10000001/contact-request')
        ->and(leakFound053($text, $this))->toBeFalse()
        ->and($text)->not->toContain('contact_requests')->not->toContain('App\\\\Models\\\\ContactRequest:')->not->toContain('App\\\\Jobs\\\\Requests')->not->toContain('requests:expire');
});

it('hides init_data, message and move_in from the payload of a request that Telescope does keep', function (): void {
    expect(Telescope::$hiddenRequestParameters)->toContain('init_data', 'initData', 'message', 'move_in');
});
