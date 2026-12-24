<?php

use App\Enums\OwnerRequestAction;
use App\Features\LlmQueryParsing;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\OwnerPhone;
use App\Services\Parsing\LlmAgent;
use App\Services\Privacy\ErasureService;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActionLogPartitions;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\ErasureFixtures;
use Tests\Support\InitDataSigner;
use Tests\Support\LeakLogChannels;
use Tests\Support\LeakValues;
use Tests\Support\LegacyListingsHttp;
use Tests\Support\OwnerPhotoBytes;
use Tests\Support\RequestFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-70, "Tests" row 5 (SEC-REQ-013, SEC-REQ-047, SEC-REQ-051): after each flow the log file itself — the default
 * channel with its redaction and formatter, exceptions with the arguments of their traces — holds no token, no launch
 * value, no phone and no text of a user. Every flow is driven through its failure too, because that is what writes the
 * log, and what fails repeats the values it was given. Each flow's own test reads the entries before the redaction.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo(Date::parse('2026-12-24 07:00:00', 'UTC'));
    ActionLogPartitions::cover(now());
    LeakLogChannels::isolate();
    $this->file = config('logging.channels.single.path');
    $this->ignored = ini_set('zend.exception_ignore_args', '0');

    foreach (['local', 'public', 'tmp', 'erasure-ledger'] as $disk) {
        Storage::fake($disk);
    }

    config([
        'logging.default' => 'single',
        'app.debug' => false,
        'contacts.author_key_secret' => str_repeat('k', 32),
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'media.disks.private' => 'local',
        'media.disks.public' => 'public',
    ]);
    $this->values = new LeakValues;

    /**
     * Asserts what the flow wrote: the lines that prove the log was written, and none of the values.
     *
     * @param  list<string>  $written
     */
    $this->expectCleanLog = function (array $written): void {
        Log::info('The flow is over.');
        $log = (string) file_get_contents($this->file);

        expect($log)->toContain('The flow is over.', ...$written)
            ->and($this->values->foundIn($log))->toBe([]);
    };
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignored);
    LeakLogChannels::clean();
});

it('writes nothing of a sign-in: accepted, refused, and failed with the launch value in the exception', function (): void {
    $now = now()->getTimestamp();
    $valid = InitDataSigner::valid($now);
    $failing = InitDataSigner::valid($now, ['user' => ['id' => 100000001], 'query_id' => 'AAHomiLogLeakOther']);
    $this->values->launch($valid)->launch($failing);

    $token = (string) $this->postJson('/api/v1/auth/telegram', ['init_data' => $valid])->assertOk()->json('data.token');
    $this->values->token($token);
    app('auth')->forgetGuards();
    $this->withToken($token.'x')->getJson('/api/v1/me')->assertUnauthorized();
    $this->withoutToken()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::tamper($valid, 'auth_date', (string) ($now - 5))])->assertUnauthorized();
    User::creating(fn (): never => throw new RuntimeException('The user store failed for '.$failing.' and '.$token));
    $this->postJson('/api/v1/auth/telegram', ['init_data' => $failing])->assertServerError();

    ($this->expectCleanLog)(['Telegram sign-in.', 'Telegram sign-in refused.', 'The user store failed for']);
});

it('writes nothing of a contact sent to the webhook, answered, refused by Telegram and failed inside', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $factory->post($factory->contact(phone: LeakValues::PHONE))->assertOk();
    $api->answer('sendMessage', ...array_fill(0, 4, FakeBotApi::error(400, 'Bad Request: '.$this->values->echoed())));
    $factory->post($factory->contact(phone: LeakValues::PHONE));
    $factory->post($factory->text(LeakValues::PHRASE.' '.LeakValues::PHONE));

    app()->instance(ContactInterceptor::class, new class implements ContactInterceptor
    {
        public function intercept(int $senderId, #[SensitiveParameter] ?int $contactUserId, #[SensitiveParameter] string $raw): ?CabinetContactResult
        {
            throw new RuntimeException('The interceptor failed for '.$raw);
        }
    });
    $factory->post($factory->contact(phone: LeakValues::PHONE))->assertServerError();

    ($this->expectCleanLog)(['The interceptor failed for']);
});

it('writes nothing of a legacy call that fails: a server error, a broken answer, no connection', function (): void {
    $user = User::factory()->telegram()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    config(['legacy.rate.per_second' => 1000]);
    LegacyListingsHttp::fake();
    $this->values->add('service key', config()->string('legacy.service_key'));
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Feature::globally()->activate('source.listings.contact', ['everyone' => 'legacy']);
    $echoed = $this->values->echoed();

    $answers = [
        fn (): PromiseInterface => Factory::response(['error' => $echoed], 500),
        fn (): PromiseInterface => Factory::response(['data' => ['id' => $echoed, 'phone' => $echoed]]),
        fn (Request $request): never => throw new ConnectionException('cURL error 28 for '.$request->url().'?q='.$echoed),
    ];

    foreach ($answers as $index => $answer) {
        LegacyListingsHttp::answer($answer);
        $this->postJson('/api/v1/listings/'.(100001 + $index).'/contact')->assertServiceUnavailable();
    }

    ($this->expectCleanLog)(['Legacy answered a server error.', 'A legacy answer does not fit its contract.', 'A legacy call failed in transit.']);
});

it('writes nothing of a phrase whose language model fails', function (): void {
    WizardHarness::installReview();
    config(['ai.default' => 'openai', 'ai.text_model' => 'model-a', 'ai.providers.openai.key' => 'provider-key-'.str_repeat('p', 24)]);
    $this->values->add('provider key', config()->string('ai.providers.openai.key'));
    Feature::globally()->activate(LlmQueryParsing::class);
    $echoed = $this->values->echoed();
    LlmAgent::fake(fn (): never => throw new RuntimeException('The provider refused: '.$echoed));

    conversation()->send(LeakValues::PHRASE.' '.LeakValues::PHONE);

    ($this->expectCleanLog)(['Language model call.', 'bot.query.answered']);
});

it('writes nothing of an erased user, whose erasure first fails', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    OwnerListing::query()->where('user_id', $user->id)->sole()
        ->forceFill(['phone' => OwnerPhone::stored(LeakValues::PHONE), 'description' => LeakValues::PHRASE])->save();
    $this->values->add('Telegram id', (string) ErasureFixtures::TELEGRAM_ID)->add('analytics id', $user->analytics_distinct_id);
    config(['erasure.tables.contact_requests.strategy' => 'invalid-test-strategy']);

    try {
        app(ErasureService::class)->erase($user, 'bot');
        $this->fail('The erasure should fail.');
    } catch (LogicException $failure) {
        report(new RuntimeException('The erasure failed: '.LeakValues::PHONE.' '.config('telegram.bot.token'), 0, $failure));
    }

    config(['erasure.tables.contact_requests.strategy' => 'custom']);
    app(ErasureService::class)->erase($user->refresh(), 'bot');

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
    ($this->expectCleanLog)(['The erasure failed: ', 'User erased.']);
});

it('writes nothing of a contact inside the phone window, and of one whose write fails', function (): void {
    $api = FakeBotApi::install();
    $factory = new UpdateFactory;
    $listing = OwnerListing::factory()->for($factory->known())->create(['description' => LeakValues::PHRASE, 'phone_window_until' => now()->addMinutes(10)]);
    $factory->post($factory->contact(phone: LeakValues::PHONE))->assertOk();
    expect($listing->refresh()->getRawOriginal('phone'))->toBe(LeakValues::PHONE);

    $listing->forceFill(['phone' => null, 'phone_window_until' => now()->addMinutes(10)])->save();
    OwnerListing::updating(static function (OwnerListing $listing): void {
        $listing->status = null;
    });
    $factory->post($factory->contact(phone: LeakValues::PHONE))->assertServiceUnavailable();

    expect($api->methods())->toContain('sendMessage');
    ($this->expectCleanLog)(['PersonalDataWriteFailed']);
});

it('writes nothing of a publish, and of one whose write fails', function (): void {
    $user = User::factory()->telegram()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $draft = OwnerListing::factory()->for($user)->filled()->withPhone(LeakValues::PHONE)->create(['description' => LeakValues::PHRASE.' '.LeakValues::PHONE]);
    Storage::disk('local')->put("originals/{$draft->id}.jpg", OwnerPhotoBytes::jpeg());
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1, 'original_path' => "originals/{$draft->id}.jpg"]);
    $fail = true;
    OwnerListing::updating(static function (OwnerListing $listing) use (&$fail): void {
        $listing->status = $fail ? null : $listing->status;
    });

    $this->postJson("/api/v1/owner/listings/{$draft->id}/publish")->assertServiceUnavailable();
    $fail = false;
    $this->postJson("/api/v1/owner/listings/{$draft->id}/publish")->assertOk()->assertJsonPath('data.status', 'active');

    ($this->expectCleanLog)(['PersonalDataWriteFailed']);
});

it('writes nothing of a contact request, its given answer and the notices Telegram refuses', function (): void {
    $seeker = RequestFixtures::seeker();
    $listing = RequestFixtures::listing(['number' => 10000001, 'phone' => OwnerPhone::stored(LeakValues::PHONE)]);
    $owner = User::query()->findOrFail($listing->user_id);
    $initData = RequestFixtures::initData($seeker, ['user' => ['first_name' => 'Zebulonleak']]);
    $this->values->launch($initData)->add('first name', 'Zebulonleak');
    $refused = FakeBotApi::error(400, 'Bad Request: '.$this->values->echoed());
    $api = FakeBotApi::install()->answer('sendMessage', $refused, $refused, $refused)->answer('sendPhoto', $refused, $refused, $refused);

    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    $body = RequestFixtures::body($seeker, ['message' => LeakValues::PHRASE, 'move_in' => 'zebraphrase7f3a', 'init_data' => $initData]);
    $fail = true;
    ContactRequest::creating(function (ContactRequest $request) use (&$fail): void {
        $request->owner_id = $fail ? null : $request->owner_id;
    });
    $this->postJson('/api/v1/listings/10000001/contact-request', $body)->assertServiceUnavailable();
    $fail = false;
    $this->postJson('/api/v1/listings/10000001/contact-request', $body)->assertCreated();

    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $request = ContactRequest::query()->sole();
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => OwnerRequestAction::Give->value])->assertOk();
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    expect($this->postJson('/api/v1/listings/10000001/contact')->assertOk()->json('data.phone'))->toBe(LeakValues::PHONE);

    expect($api->methods())->not->toBe([]);
    ($this->expectCleanLog)(['PersonalDataWriteFailed']);
});
