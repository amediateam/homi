<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\RadarDelivery;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;

it('counts only old radar claims without message ids and makes no send', function (): void {
    $this->freezeSecond();
    $bot = FakeBotApi::install();
    Log::spy();
    Queue::fake();
    $old = now()->subMinutes(11);
    RadarDelivery::factory()->create(['delivered_at' => $old]);
    RadarDelivery::factory()->create(['delivered_at' => $old, 'origin' => DeliveryOrigin::Digest]);
    RadarDelivery::factory()->create(['delivered_at' => $old, 'origin' => DeliveryOrigin::Starter]);
    RadarDelivery::factory()->create(['delivered_at' => $old, 'message_id' => 1]);
    RadarDelivery::factory()->create(['delivered_at' => now()->subMinutes(10)]);
    $cutoff = now()->subDays(config('delivery.outbox_retention_days'));
    RadarDelivery::factory()->create(['delivered_at' => $cutoff->copy()->subSecond()]);
    RadarDelivery::factory()->create(['delivered_at' => $cutoff]);

    $this->artisan('delivery:reconcile')->expectsOutput('3')->assertSuccessful();

    expect(app(BotMetrics::class)->read('delivery_unlogged_claims'))->toBe(['_' => 3]);
    Log::shouldHaveReceived('info')->once()->with('delivery.unlogged_claims', ['count' => 3]);
    Queue::assertNothingPushed();
    $bot->assertNothingSent();
});
