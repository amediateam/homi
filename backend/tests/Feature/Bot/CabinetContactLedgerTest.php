<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\OwnerListing;
use App\Models\TelegramUpdate;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('w', 32)]);
    $this->freezeTime();
    Queue::fake([ProcessTelegramUpdateJob::class]);
});

it('adds the encrypted marker once, closes the window, and strips the contact after processing', function (): void {
    $factory = new UpdateFactory;
    $listing = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(9)]);
    $update = $factory->contact(phone: '998 00 000 00 81');
    $factory->post($update)->assertOk()->assertExactJson(['ok' => true]);
    $factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);

    $row = TelegramUpdate::query()->sole();
    expect($row->payload['message']['contact'])->toBe([
        'is_own' => true,
        'phone_hmac' => PhoneHmac::of('+998000000081'),
        'cabinet' => ['listing_id' => $listing->id, 'result' => 'set', 'reason' => null],
    ])->and($row->getRawOriginal('payload'))->not->toContain('998000000081', 'listing_id')
        ->and($listing->refresh()->phoneForOwnerView())->toBe('+998 00 000-00-81')
        ->and($listing->phone_window_until)->toBeNull()
        ->and(app(BotMetrics::class)->read('cabinet_contact_total'))->toBe(['result=set' => 1])
        ->and(app(BotMetrics::class)->read('cabinet_contact_seconds'))->toBe(['_' => 60]);

    FakeBotApi::install();
    app()->call([Queue::pushed(ProcessTelegramUpdateJob::class)->first(), 'handle']);

    expect($row->refresh()->status)->toBe(TelegramUpdateStatus::Done)
        ->and($row->payload['message'])->not->toHaveKey('contact');
});

it('never intercepts a duplicate or a group contact', function (): void {
    $factory = new UpdateFactory;
    $interceptor = Mockery::mock(ContactInterceptor::class);
    $interceptor->shouldReceive('intercept')->once()->with(UpdateFactory::FIRST_USER_ID, UpdateFactory::FIRST_USER_ID, '+998000000081')->andReturnNull();
    app()->instance(ContactInterceptor::class, $interceptor);

    $update = $factory->contact(phone: '+998 00 000 00 81');
    $factory->post($update)->assertOk();
    $factory->post($update)->assertJsonPath('duplicate', true);
    $factory->post($factory->inGroup()->contact(phone: '+998000000081'))->assertOk();

    foreach (TelegramUpdate::query()->get() as $row) {
        expect($row->payload['message']['contact'])->toBe(['is_own' => true, 'phone_hmac' => PhoneHmac::of('+998000000081')]);
    }
});

it('rolls back both writes when interception throws and lets Telegram retry', function (): void {
    $factory = new UpdateFactory;
    $listing = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(10)]);
    $real = app(ContactInterceptor::class);
    $failing = new class($real) implements ContactInterceptor
    {
        public function __construct(private readonly ContactInterceptor $real) {}

        public function intercept(int $senderId, ?int $contactUserId, #[SensitiveParameter] string $e164): ?CabinetContactResult
        {
            $this->real->intercept($senderId, $contactUserId, $e164);

            throw new RuntimeException('Synthetic interceptor failure');
        }
    };
    app()->instance(ContactInterceptor::class, $failing);
    Log::spy();
    $update = $factory->contact(phone: '+998 00 000 00 81');
    $response = $factory->post($update);
    expect($response->status())->toBeGreaterThanOrEqual(500)
        ->and(TelegramUpdate::query()->count())->toBe(0)
        ->and($listing->refresh()->hasPhone())->toBeFalse()
        ->and($listing->phone_window_until)->not->toBeNull()
        ->and(NoTrace::text($response->json()))->not->toContain('000000081', '00 000 00 81');
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
        expect($message.NoTrace::text(array_map(fn (mixed $part): mixed => $part instanceof Throwable ? (string) $part : $part, $context)))->not->toContain('000000081', '00 000 00 81');

        return true;
    })->once();

    app()->instance(ContactInterceptor::class, $real);
    $factory->post($update)->assertOk()->assertExactJson(['ok' => true]);
    expect($listing->refresh()->phoneForOwnerView())->toBe('+998 00 000-00-81');
});

it('reports a failed phone write using SQL placeholders and rolls the ledger row back', function (): void {
    $factory = new UpdateFactory;
    $listing = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(10)]);
    DB::unprepared("CREATE TEMP TRIGGER reject_cabinet_phone_write BEFORE UPDATE OF phone ON owner_listings
        BEGIN SELECT RAISE(ABORT, 'Synthetic database failure'); END");
    Log::spy();

    try {
        $response = $factory->post($factory->contact(phone: '+998 00 000 00 81'));
        $response->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        expect(NoTrace::text($response->json()))->not->toContain('000000081', '00 000 00 81')
            ->and(TelegramUpdate::query()->count())->toBe(0)
            ->and($listing->refresh()->hasPhone())->toBeFalse();
        Queue::assertNothingPushed();
        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            expect($message.json_encode($context))->toContain('owner_listings')
                ->not->toContain('000000081', '00 000 00 81', 'Synthetic database failure');

            return true;
        })->once();
    } finally {
        DB::unprepared('DROP TRIGGER reject_cabinet_phone_write');
    }
});
