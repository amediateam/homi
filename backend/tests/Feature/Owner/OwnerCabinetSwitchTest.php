<?php

use App\Enums\NoticeKind;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Owner\WritePublicPhotos;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnvOverride;
use Tests\Support\NativeListings;
use Tests\Support\NoticeFixtures;
use Tests\Support\RequestFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('keeps existing requests and ways down usable with the cabinet disabled', function (): void {
    Queue::fake([SendBotNotice::class, WritePublicPhotos::class, RefreshWelcomeCounters::class]);
    $bot = FakeBotApi::install();
    $owner = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    config(['owner.enabled' => false, 'owner.allowed_ids' => [$owner->telegram_user_id], 'telegram.assets.stickers.welcome' => null]);
    $listing = RequestFixtures::listing(owner: $owner);
    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $base = "/api/v1/owner/listings/{$listing->id}";

    foreach ([
        ['POST', '/api/v1/owner/listings', []],
        ['PATCH', $base, []],
        ['PUT', "$base/contact-mode", []],
        ['POST', "$base/photos", []],
        ['DELETE', "$base/photos/01ARZ3NDEKTSV4RRFFQ69G5FAV", []],
        ['PUT', "$base/photos/order", []],
        ['POST', "$base/phone-request", []],
        ['POST', "$base/publish", []],
        ['PUT', "$base/status", ['status' => 'active']],
    ] as [$verb, $path, $body]) {
        $this->json($verb, $path, $body)->assertForbidden()->assertJsonPath('code', 'owner_disabled');
    }
    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.owner_enabled', false);
    $factory = new UpdateFactory;
    $factory->post($factory->command('/start'))->assertOk();
    $welcome = $bot->calls();
    expect($welcome)->toHaveCount(1);
    $factory->post($factory->command('/start', 'owner_new'))->assertOk();
    expect($bot->calls())->toBe([...$welcome, ...$welcome]);

    $seeker = RequestFixtures::seeker();
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    $response = $this->postJson("/api/v1/listings/{$listing->number}/contact-request", RequestFixtures::body($seeker));
    $response->assertCreated()->assertJsonPath('data.status', 'pending');
    $request = ContactRequest::query()->where('owner_listing_id', $listing->id)->sole();
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestNew);
    $this->travel(2)->seconds();
    NoticeFixtures::send($request->id, $request->owner_id);
    $bot->assertSent('sendMessage', fn (array $params): bool => str_contains($params['text'], 'Отклик на квартиру'));
    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'give'])->assertOk();
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestGiven);

    foreach (['paused', 'rented', 'removed'] as $status) {
        $row = OwnerListing::factory()->for($request->owner)->active()->create();
        $this->putJson("/api/v1/owner/listings/{$row->id}/status", ['status' => $status])->assertOk();
    }
});

it('applies the allow-list to creation but only the cabinet switch to resume', function (bool $allowList, bool $listed): void {
    Queue::fake([SendBotNotice::class, WritePublicPhotos::class, RefreshWelcomeCounters::class]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    config([
        'owner.enabled' => true,
        'owner.allowed_ids' => $allowList ? [$user->telegram_user_id + (int) ! $listed] : [],
        'telegram.assets.stickers.welcome' => null,
    ]);
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.owner_enabled', true);
    $draft = $this->postJson('/api/v1/owner/listings');
    $bot = FakeBotApi::install();
    $factory = new UpdateFactory;
    $factory->post($factory->command('/start', 'owner_new'))->assertOk();
    $button = BotText::plain('owner_new.button', [], 'ru');
    $ownerWelcome = static fn (array $params): bool => ($params['reply_markup']['inline_keyboard'][0][0]['text'] ?? null) === $button;

    if (! $allowList || $listed) {
        $draft->assertCreated();
        $bot->assertSent('sendMessage', $ownerWelcome);
    } else {
        $draft->assertForbidden()->assertJsonPath('code', 'owner_disabled');
        expect(array_filter($bot->calls(), static fn (array $call): bool => $call[0] === 'sendMessage' && $ownerWelcome($call[1])))->toBe([]);
        $existing = OwnerListing::factory()->for($user)->create();
        foreach (['phone-request', 'publish'] as $action) {
            $this->postJson("/api/v1/owner/listings/{$existing->id}/{$action}")->assertForbidden()->assertJsonPath('code', 'owner_disabled');
        }
    }

    $paused = OwnerListing::factory()->for($user)->paused()->create();
    $this->putJson("/api/v1/owner/listings/{$paused->id}/status", ['status' => 'active'])->assertOk();
})->with(['listed' => [true, true], 'unlisted' => [true, false], 'open' => [false, false]]);

it('parses the cabinet switch as a validated boolean', function (?string $raw, bool $enabled): void {
    $owner = EnvOverride::with('OWNER_CABINET_ENABLED', $raw, fn (): array => require config_path('owner.php'));

    expect($owner['enabled'])->toBe($enabled);
})->with([
    'unset' => [null, false],
    'blank' => ['', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'zero' => ['0', false],
    'garbage' => ['enabled-maybe', false],
    'true' => ['true', true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'one' => ['1', true],
]);

it('refuses everyone with a malformed cabinet allow-list', function (): void {
    $owner = EnvOverride::with('OWNER_CABINET_ALLOWED_IDS', 'oops; -42', fn (): array => require config_path('owner.php'));
    config(['owner.enabled' => true, 'owner.allowed_ids' => $owner['allowed_ids']]);

    foreach (User::factory()->telegram()->count(2)->create() as $user) {
        Sanctum::actingAs($user, ['app:read', 'app:write']);
        $this->postJson('/api/v1/owner/listings')->assertForbidden()->assertJsonPath('code', 'owner_disabled');
    }
});

it('hides native public cards independently of the enabled cabinet', function (): void {
    Http::preventStrayRequests();
    config(['owner.enabled' => true, 'owner.public' => false]);
    NativeListings::onLegacy();
    $user = User::factory()->telegram()->create();
    $listing = OwnerListing::factory()->for($user)->active()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    $this->getJson("/api/v1/listings/{$listing->number}")->assertNotFound();
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk();
    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.owner_enabled', true);
});
