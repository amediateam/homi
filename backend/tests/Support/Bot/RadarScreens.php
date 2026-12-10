<?php

namespace Tests\Support\Bot;

use App\Enums\Radar\HideRuleKind;
use App\Models\Radar;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Search\SearchFilters;
use App\Telegram\Updates\HandlerRegistry;
use Database\Factories\RadarFactory;
use Tests\Support\Telegram\UpdateFactory;

/**
 * The radar screens of WP-55 over the application's own registrations: the conversation user stored before the first
 * update (`user()`), his radars by filters (`radar()`, oldest first by `created_at`), their hide rules, and the texts
 * the tests compare (`card()`, `list()`).
 */
final class RadarScreens
{
    public static function install(): void
    {
        config(['brand.bot_username' => 'homi_test_bot', 'radar.creation_enabled' => true]);
        app()->forgetInstance(HandlerRegistry::class);
    }

    /** The stored user of the conversation's letter (`A` …), as the router resolves him. */
    public static function user(string $user = 'A', string $locale = 'ru'): User
    {
        return app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID + ord($user) - ord('A'), $locale, false, false);
    }

    /**
     * A radar of the user with these filters (over the factory's defaults) and attributes (`active`, `mode`, …), created
     * `$daysAgo` days ago.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $attributes
     */
    public static function radar(User $user, array $filters = [], array $attributes = [], int $daysAgo = 1): Radar
    {
        return Radar::factory()->create([
            'user_id' => $user->id,
            'created_at' => now()->subDays($daysAgo),
            ...Radar::filterAttributes(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'price_max' => 800, ...$filters])),
            ...$attributes,
        ]);
    }

    public static function rule(Radar $radar, HideRuleKind $kind, string $target): void
    {
        $radar->hideRules()->create(['kind' => $kind, 'target' => $target]);
    }

    /** The keyboard rows of the card of an active, instant radar without hide rules. */
    public const array CARD_KEYBOARD = [
        ['bot.subs.buttons.pause', 'bot.subs.buttons.edit'],
        ['bot.subs.buttons.mode_digest'],
        ['bot.subs.buttons.delete', 'bot.subs.buttons.to_list'],
    ];

    /** The summary rows of the default radar: a long rent, a flat, the whole of Tashkent, up to $800, all listings. */
    public const array ROWS = ['🏠 Аренда · квартира', '📍 Ташкент целиком', '💰 до $800/мес', '👤 все объявления'];

    public const string TITLE = 'Аренда · квартира · Ташкент · до $800/мес';

    /**
     * The card's text: the title, the status line, the summary rows and any extra lines.
     *
     * @param  list<string>  $rows
     * @return array{parts: list<mixed>}
     */
    public static function card(string $status = 'bot.subs.card.status_active', string $title = self::TITLE, array $rows = self::ROWS): array
    {
        return ['parts' => [$title, $status, ...$rows]];
    }

    /** @return array{parts: list<mixed>} */
    public static function list(int $active, int $max = 10): array
    {
        return ['parts' => [['bot.subs.list_title', ['k' => (string) $active, 'max' => (string) $max]], 'bot.subs.list_hint']];
    }
}
