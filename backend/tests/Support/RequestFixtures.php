<?php

namespace Tests\Support;

use App\Enums\Identity\BotChatState;
use App\Models\OwnerListing;
use App\Models\User;

/**
 * The people and the body of a contact request in the WP-85 tests: a seeker the bot can write to, whose Telegram id is
 * the one `InitDataSigner` signs by default, and the JSON body the request method takes, with a launch value signed
 * for the seeker at the clock's time.
 */
final class RequestFixtures
{
    /** @param  array<string, mixed>  $attributes */
    public static function seeker(array $attributes = []): User
    {
        return User::factory()->telegram()->create([
            'telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID,
            'bot_chat_state' => BotChatState::Active,
            ...$attributes,
        ]);
    }

    /** Another seeker, with his own Telegram id and a bot chat. */
    public static function stranger(): User
    {
        return User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
    }

    /**
     * A launch value for the user, signed at `$at` (the clock's time by default); `$overrides` as in `InitDataSigner`.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function initData(User $user, array $overrides = [], ?int $at = null): string
    {
        $overrides['user'] = ['id' => $user->telegram_user_id, ...(is_array($overrides['user'] ?? null) ? $overrides['user'] : [])];

        return InitDataSigner::valid($at ?? now()->getTimestamp(), $overrides);
    }

    /**
     * The body of `POST /listings/{number}/contact-request`.
     *
     * @param  array<string, mixed>  $overrides  body keys; `init_data` defaults to a value signed for `$user` now
     * @return array<string, mixed>
     */
    public static function body(User $user, array $overrides = []): array
    {
        return [
            'who' => 'couple',
            'people' => 2,
            'move_in' => 'с 1 декабря',
            'message' => 'Можно посмотреть?',
            'init_data' => self::initData($user),
            ...$overrides,
        ];
    }

    /**
     * An active native listing with a confirmed number, in `request` mode.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function listing(array $attributes = [], ?User $owner = null): OwnerListing
    {
        $factory = OwnerListing::factory()->active()->withPhone();

        return ($owner === null ? $factory : $factory->for($owner))->create($attributes);
    }
}
