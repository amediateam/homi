<?php

namespace Tests\Support\Bot;

use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Jobs\Radar\DeliverRadarItems;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;

final class RadarSending
{
    public static function configure(): void
    {
        Queue::fake([DeliverRadarItems::class]);
        CardFixtures::media();
        config([
            'radar.matching_enabled' => true,
            'radar.require_chat' => true,
        ]);
    }

    public static function bot(): FakeBotApi
    {
        self::configure();

        return FakeBotApi::install();
    }

    public static function user(string $locale = 'ru'): User
    {
        return User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active, 'language_code' => $locale]);
    }

    public static function radar(User $user, RadarMode $mode = RadarMode::Instant): Radar
    {
        return Radar::factory()->for($user)->create(['mode' => $mode]);
    }

    /** @param array<string, mixed> $changes */
    public static function settings(User $user, array $changes): void
    {
        app(SettingsService::class)->patch($user, $changes);
        $user->unsetRelation('settings');
    }

    public static function plan(Radar $radar, int $number, ?CarbonImmutable $matched = null): ?RadarOutboxItem
    {
        return app(DeliveryPlanner::class)->plan($radar->user, $radar, new ListingPointer($number, null, null), $matched ?? CarbonImmutable::now());
    }

    public static function deliver(User $user): void
    {
        $job = new DeliverRadarItems($user->id);
        (new UniqueLock(app(Repository::class)))->release($job);
        app()->call([$job, 'handle']);
    }

    public static function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-13 '.$time, 'Asia/Tashkent');
    }
}
