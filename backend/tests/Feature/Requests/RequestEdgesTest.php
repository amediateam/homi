<?php

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\OwnerListingStatus;
use App\Events\Requests\RequestDeclined;
use App\Events\Requests\RequestsCancelledByRent;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\ContactRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Listings\CallLinkService;
use App\Services\Owner\PersonalWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Tests\Support\RequestFixtures;

/*
 * WP-85, the edges the reviews of the package found: the order of the creation steps (a repeat always answers its
 * status; a listing out of the feed tells nothing of its contact mode), an undo on a let flat, the refusal sent once
 * and on the same delay for every reason, the owner's realtor mark on every way to his number (the disclosure and
 * HOMI's call page, on every visit), the one warning of three owners, and the texts an owner or an operator reads.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->owner = User::factory()->create();
    $this->seeker = RequestFixtures::seeker();
    $this->listing = RequestFixtures::listing(['number' => 10000001], $this->owner);
});

function edgePost(object $test, User $seeker, int $number): TestResponse
{
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);

    return $test->postJson("/api/v1/listings/{$number}/contact-request", RequestFixtures::body($seeker));
}

function edgeAnswer(object $test, User $owner, ContactRequest $request, string $action): TestResponse
{
    Sanctum::actingAs($owner, ['app:read', 'app:write']);

    return $test->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => $action]);
}

/** The path of HOMI's call page for the number, issued to the user. */
function edgeCallPath(User $user, int $number): string
{
    return (string) parse_url(app(CallLinkService::class)->issue($user, $number, 'ru')->url, PHP_URL_PATH);
}

it('answers a repeat with its status on a listing that is full for the day, held or let, before the listing state', function (string $case, string $seen): void {
    ContactRequest::factory()->on($this->listing)->status($seen === 'cancelled' ? ContactRequestStatus::Cancelled : ContactRequestStatus::Given)
        ->create(['seeker_id' => $this->seeker->id]);
    config(['owner.limits.requests.per_listing_day' => 1]);
    match ($case) {
        'held' => $this->listing->forceFill(['held_at' => now(), 'hold_reason' => 'moderator'])->save(),
        'let' => $this->listing->forceFill(['status' => OwnerListingStatus::Rented])->save(),
        default => null,
    };

    edgePost($this, $this->seeker, 10000001)->assertOk()->assertJsonPath('data.status', $seen);

    expect(ContactRequest::query()->count())->toBe(1);
})->with([
    'full for the day' => ['full', 'given'],
    'held' => ['held', 'given'],
    'let' => ['let', 'cancelled'],
]);

it('answers request_closed, not contact_open, for a phone-mode listing out of the feed', function (): void {
    $this->listing->forceFill(['contact_mode' => ContactMode::Phone, 'status' => OwnerListingStatus::Paused])->save();

    edgePost($this, $this->seeker, 10000001)->assertStatus(409)->assertJsonPath('code', 'request_closed');

    $this->listing->forceFill(['status' => OwnerListingStatus::Active])->save();
    edgePost($this, $this->seeker, 10000001)->assertStatus(409)->assertJsonPath('code', 'contact_open');
});

it('ends an undo back to pending on a listing let meanwhile as cancelled, with the let-flat event, after give and after decline', function (string $action): void {
    Queue::fake();
    Event::fake([RequestsCancelledByRent::class, RequestDeclined::class]);
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);

    edgeAnswer($this, $this->owner, $request, $action)->assertOk();
    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'rented'])->assertOk();
    $this->travel(2)->minutes();
    edgeAnswer($this, $this->owner, $request, 'undo')->assertOk()->assertJsonPath('data.status', 'cancelled');

    $fresh = $request->fresh();
    expect($fresh?->status)->toBe(ContactRequestStatus::Cancelled)
        ->and($fresh?->closed_at)->not->toBeNull()
        ->and(ContactRequest::query()->where('status', 'pending')->count())->toBe(0);
    Event::assertDispatched(RequestsCancelledByRent::class, fn (RequestsCancelledByRent $event): bool => $event->listingId === $this->listing->id && $event->requestIds === [$request->id]);

    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->getJson('/api/v1/me')->assertJsonPath('data.owner.pending', 0);
})->with(['give', 'decline']);

it('keeps an undo on a listing still in the feed pending', function (): void {
    Queue::fake();
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);

    edgeAnswer($this, $this->owner, $request, 'give')->assertOk();
    edgeAnswer($this, $this->owner, $request, 'undo')->assertOk()->assertJsonPath('data.status', 'pending');
});

it('sends the refusal once when a decline, an undo and a decline fall in one second', function (): void {
    Queue::fake();
    Event::fake([RequestDeclined::class]);
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);

    edgeAnswer($this, $this->owner, $request, 'decline')->assertOk();
    edgeAnswer($this, $this->owner, $request, 'undo')->assertOk();
    edgeAnswer($this, $this->owner, $request, 'decline')->assertOk();
    $jobs = Queue::pushed(FinalizeDecline::class);
    $this->travel(11)->minutes();
    foreach ($jobs as $job) {
        $job->handle();
    }

    expect($jobs)->toHaveCount(2)
        ->and($request->fresh()?->refusal_sent_at)->not->toBeNull();
    Event::assertDispatchedTimes(RequestDeclined::class, 1);
});

it('logs the warning of three owners once, not again when one of them marks the seeker a second time', function (): void {
    Queue::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });
    foreach ([User::factory()->create(), User::factory()->create()] as $other) {
        OwnerSeekerBlock::factory()->create(['owner_id' => $other->id, 'seeker_id' => $this->seeker->id]);
    }
    $second = RequestFixtures::listing(['number' => 10000002], $this->owner);
    $first = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);
    $again = ContactRequest::factory()->on($second)->create(['seeker_id' => $this->seeker->id]);

    edgeAnswer($this, $this->owner, $first, 'reason_agent')->assertOk();
    edgeAnswer($this, $this->owner, $again, 'reason_agent')->assertOk();

    expect(array_values(array_filter($logged, fn (string $line): bool => str_contains($line, 'several owners'))))->toHaveCount(1);
});

it('closes every way to the owner number to a seeker he marked: the disclosure of a phone-mode listing and the call page', function (): void {
    Event::fake();
    $phone = RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Phone], $this->owner);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $this->postJson("/api/v1/listings/{$phone->number}/contact")->assertOk();
    $path = edgeCallPath($this->seeker, $phone->number);
    $this->get($path)->assertOk()->assertSee('+998 90 123-45-67');

    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $this->seeker->id]);

    $this->postJson("/api/v1/listings/{$phone->number}/contact")->assertNotFound()->assertJsonPath('code', 'contact_unavailable');
    $this->get($path)->assertNotFound()->assertDontSee('123-45-67');
});

it('serves HOMI\'s call page for an owner listing under the mode rule on every visit: given, then undone', function (): void {
    Queue::fake();
    Event::fake();
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);
    edgeAnswer($this, $this->owner, $request, 'give')->assertOk();

    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $url = $this->postJson('/api/v1/listings/10000001/contact')->assertOk()->json('data.call_url');
    $path = (string) parse_url((string) $url, PHP_URL_PATH);
    $this->get($path)->assertOk()->assertSee('+998 90 123-45-67')->assertSee('10000001');

    edgeAnswer($this, $this->owner, $request, 'undo')->assertOk();

    $this->get($path)->assertNotFound()->assertDontSee('123-45-67');
});

it('answers the call page of a let owner listing not found', function (): void {
    $phone = RequestFixtures::listing(['number' => 10000002, 'contact_mode' => ContactMode::Phone], $this->owner);
    $path = edgeCallPath($this->seeker, $phone->number);
    $phone->forceFill(['status' => OwnerListingStatus::Rented])->save();

    $this->get($path)->assertNotFound();
});

it('shows the owner the seeker\'s name and texts with phone numbers masked, and strips the characters that hide them', function (): void {
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($this->seeker, [
        'init_data' => RequestFixtures::initData($this->seeker, ['user' => ['first_name' => 'Ali +998 90 123-45-67']]),
        'message' => "Звоните 9\u{200B}0\u{200B}1\u{200B}2\u{200B}3\u{200B}4\u{200B}5\u{200B}6\u{200B}7 \u{202E}тут",
    ]))->assertCreated();

    $row = ContactRequest::query()->sole();
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $item = $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertOk()->json('data.0');

    expect($row->message)->not->toContain("\u{200B}")->not->toContain("\u{202E}")
        ->and(json_encode($item, JSON_UNESCAPED_UNICODE))->not->toContain('123-45-67')->not->toContain('901234567')
        ->and($item['name'])->toStartWith('Ali');
});

it('masks a phone number in the reason an operator types for a block', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = json_encode($message->context);
    });

    expect(Artisan::call('requests:block', ['user' => (string) $this->seeker->id, '--reason' => 'harvest +998901234567', '--by' => 'ops']))->toBe(0);

    expect(RequestBlock::query()->sole()->reason)->not->toContain('901234567')
        ->and(implode("\n", $logged))->not->toContain('901234567');
});

it('releases an early refusal job until the end of the undo window instead of sending, and an undo clears the sent mark', function (): void {
    Queue::fake();
    Event::fake([RequestDeclined::class]);
    $request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);

    edgeAnswer($this, $this->owner, $request, 'decline')->assertOk();
    $job = Queue::pushed(FinalizeDecline::class)->first()->withFakeQueueInteractions();
    $this->travel(9)->minutes();
    $job->handle();

    Event::assertNotDispatched(RequestDeclined::class);
    $job->assertReleased(60);
    expect($request->fresh()?->refusal_sent_at)->toBeNull();

    $request->forceFill(['refusal_sent_at' => now()])->save();
    edgeAnswer($this, $this->owner, $request, 'undo')->assertOk();
    expect($request->fresh()?->refusal_sent_at)->toBeNull();
});

it('keeps line breaks, emoji sequences and Uzbek letters in the texts, drops hidden characters from move_in, and replaces broken bytes', function (): void {
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($this->seeker, [
        'move_in' => "с 1\u{200B} декабря",
        'message' => "Oʻzbekcha ʼ\r\nсемья 👨\u{200D}👩\u{200D}👧",
    ]))->assertCreated();

    $row = ContactRequest::query()->sole();
    expect($row->move_in)->toBe('с 1 декабря')
        ->and($row->message)->toBe("Oʻzbekcha ʼ\r\nсемья 👨\u{200D}👩\u{200D}👧");
});

it('keeps no Telescope cache entry of a seeker\'s request times or an owner\'s response minutes', function (string $key, bool $kept): void {
    config(['telescope.record_all' => true]);
    $entry = IncomingEntry::make(['key' => $key, 'type' => 'hit'])->type(EntryType::CACHE);

    expect(collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry)))->toBe($kept);
})->with([
    'request times' => ['requests:42', false],
    'response minutes' => ['requests:response:42', false],
    'the store warning' => ['requests:once:store_failed', true],
]);

it('maps a failed write on the block tables to its placeholders, without the reason', function (string $table): void {
    $pdo = new PDOException('SQLSTATE[22001]: String data, right truncated: value too long, Failing row contains (harvest +998901234567).');
    $pdo->errorInfo = ['22001', 7, 'value too long'];
    $failed = new QueryException('pgsql', 'insert into "'.$table.'" ("reason") values (?)', ['harvest +998901234567'], $pdo);

    $mapped = PersonalWrites::map($failed);

    expect($mapped)->toBeInstanceOf(PersonalDataWriteFailed::class)
        ->and((string) $mapped)->not->toContain('998901234567');
})->with(['owner_seeker_blocks', 'request_blocks']);
