<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Identity\BotChatState;
use App\Enums\Locale;
use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Identity\UserResolver;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/*
 * WP-51, "Actor": `UserResolver::fromBotUpdate()` makes the bot's user through the one creator of Telegram users
 * (`createForTelegramId()`), with WP-40's settings defaults on creation, and refreshes the flags, the language and
 * `last_seen_at` of a known user. It never writes a name, a username, the photo flag, `first_start_param` or
 * `bot_chat_state`.
 */

const BOT_ACTOR_ID = 279058398;

function botActor(?string $languageCode = 'ru', bool $premium = false, bool $username = false): User
{
    return app(UserResolver::class)->fromBotUpdate(BOT_ACTOR_ID, $languageCode, $premium, $username);
}

it('creates the user with its settings defaults on the first update', function (): void {
    Date::setTestNow('2026-12-05 09:00:00');

    $user = botActor('uz-UZ', premium: true, username: true);
    $row = User::query()->sole();

    expect($user->is($row))->toBeTrue()
        ->and($row->telegram_user_id)->toBe(BOT_ACTOR_ID)
        ->and($row->name)->toBeNull()
        ->and($row->is_premium)->toBeTrue()
        ->and($row->has_username)->toBeTrue()
        ->and($row->has_photo)->toBeFalse()
        ->and($row->language_code)->toBe('uz-UZ')
        ->and($row->bot_chat_state)->toBe(BotChatState::Never)
        ->and($row->first_start_param)->toBeNull()
        ->and($row->last_seen_at?->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-05 09:00:00')->toIso8601String())
        ->and(UserSetting::query()->sole()->user_id)->toBe($row->id)
        ->and(UserSetting::query()->sole()->locale)->toBe(Locale::Uz)
        ->and(UserSetting::query()->sole()->locale_chosen_at)->toBeNull();
});

it('refreshes a known user without an insert and keeps what the update does not carry', function (): void {
    Date::setTestNow('2026-12-05 09:00:00');
    $known = User::factory()->telegram()->create([
        'telegram_user_id' => BOT_ACTOR_ID,
        'is_premium' => false, 'has_username' => false, 'has_photo' => true, 'language_code' => 'en',
        'bot_chat_state' => BotChatState::Blocked, 'first_start_param' => 'flat_100012',
    ]);
    Date::setTestNow('2026-12-05 10:00:00');
    $inserts = 0;
    DB::listen(function ($query) use (&$inserts): void {
        $inserts += str_starts_with(strtolower(ltrim($query->sql)), 'insert') ? 1 : 0;
    });

    $user = botActor(null, premium: true, username: true);
    $row = $known->fresh();

    expect($user->is($known))->toBeTrue()
        ->and($inserts)->toBe(0)
        ->and($row->is_premium)->toBeTrue()
        ->and($row->has_username)->toBeTrue()
        ->and($row->has_photo)->toBeTrue()
        ->and($row->language_code)->toBe('en')
        ->and($row->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($row->first_start_param)->toBe('flat_100012')
        ->and($row->last_seen_at?->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-05 10:00:00')->toIso8601String())
        ->and(UserSetting::query()->count())->toBe(0);
});

it('blocks a new user at once when his subject was blocked at an erasure', function (): void {
    ErasureRequest::factory()->subject((string) SubjectKey::tryHashTelegramId(BOT_ACTOR_ID))->create(['blocked_at' => now()->subDay(), 'db_erased_at' => now()->subDay()]);

    $user = botActor();

    expect(AccessGrant::query()->whereKey($user->id)->sole()->state)->toBe(AccessGrantState::Blocked);
});

it('takes the language of a known user from the update when it has one', function (): void {
    $known = User::factory()->telegram()->create(['telegram_user_id' => BOT_ACTOR_ID, 'language_code' => 'en']);

    botActor('uz');

    expect($known->fresh()->language_code)->toBe('uz');
});
