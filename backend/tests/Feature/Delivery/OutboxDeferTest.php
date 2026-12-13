<?php

use App\Jobs\Radar\DeliverRadarItems;
use App\Models\RadarDelivery;
use App\Services\Delivery\DeliveryPause;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\RadarSending;

it('defers without attempts or ledger claims and stops the run until its notifications job resumes', function (): void {
    $this->travelTo(RadarSending::at('12:00:00'));
    $bot = RadarSending::bot();
    $user = RadarSending::user();
    $radar = RadarSending::radar($user);
    $first = RadarSending::plan($radar, 100001);
    $second = RadarSending::plan($radar, 100002);
    $originalRelease = $second->release_at;
    $pause = app(DeliveryPause::class);
    $pause->on();

    for ($i = 0; $i < 10; $i++) {
        $expectedRelease = now()->addMinute();
        RadarSending::deliver($user);

        $row = $first->refresh();
        expect($row->claimed_at)->toBeNull()
            ->and($row->sending_at)->toBeNull()
            ->and($row->failed_at)->toBeNull()
            ->and($row->attempts)->toBe(0)
            ->and($row->release_at->equalTo($expectedRelease))->toBeTrue()
            ->and(RadarDelivery::query()->count())->toBe(0);

        if ($i === 0) {
            expect($second->fresh()->release_at->equalTo($originalRelease))->toBeTrue();
        }

        $this->travel(60)->seconds();
    }

    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->delay === 60);
    $bot->assertNothingSent();

    $pause->off();
    RadarSending::deliver($user);
    $this->travel(1)->seconds();
    RadarSending::deliver($user);

    expect($bot->methods())->toHaveCount(2)
        ->and($first->fresh()->sent_at)->not->toBeNull()
        ->and($second->fresh()->sent_at)->not->toBeNull();
});
