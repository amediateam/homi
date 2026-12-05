<?php

use App\Enums\Locale;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Identity\UserResolver;

/*
 * WP-51, "Pest feature" case 2: ten first updates of one Telegram user race (a user who taps a button several times
 * while the first update is still being handled, each in its own worker). Each child process resolves the same
 * Telegram id through `UserResolver::fromBotUpdate()` in its own PostgreSQL connection, all at one start time, so that
 * their lookups find no user and go on to `createOrFirst`: one user row and one settings row must remain, and every
 * child must get that user.
 */
it('makes one user and one settings row when ten first updates of one Telegram user run at once', function (): void {
    $startAt = microtime(true) + 2.0;

    $resolve = static function () use ($startAt): int {
        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return app(UserResolver::class)->fromBotUpdate(279058399, 'uz', false, true)->id;
    };

    $ids = concurrently(array_fill(0, 10, $resolve));

    $user = User::query()->sole();
    expect(array_unique($ids))->toBe([$user->id])
        ->and($user->telegram_user_id)->toBe(279058399)
        ->and(UserSetting::query()->sole()->user_id)->toBe($user->id)
        ->and(UserSetting::query()->sole()->locale)->toBe(Locale::Uz);
});
