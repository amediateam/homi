<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Delivery\CardSender;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-53, "The delivered-card log": ten workers log a card at once. Each child has its own `FakeBotApi`, whose first
 * message id is the same, so the ten sends answer one copy (a repeated delivery of one card): the unique
 * (chat, message, listing) index with `insertOrIgnore` keeps one row and no child fails. Ten refused sends write ten
 * `failed` rows without a message id, which the index does not join.
 */

/** @return list<Closure(): string> */
function cardLogRaceTasks(int $id, bool $blocked): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (range(1, 10) as $ignored) {
        $tasks[] = static function () use ($id, $blocked, $startAt): string {
            CardFixtures::media();
            $api = FakeBotApi::install();

            if ($blocked) {
                $api->answer('sendMessage', FakeBotApi::blocked());
            }

            $user = User::query()->findOrFail($id);

            if ($startAt > microtime(true)) {
                time_sleep_until($startAt);
            }

            return app(CardSender::class)->send($user, 100003, CardOrigin::Number, locale: 'ru')->status;
        };
    }

    return $tasks;
}

it('keeps one row when ten workers log the same copy at once', function (): void {
    $id = User::factory()->create(['telegram_user_id' => 700000001])->id;

    $statuses = concurrently(cardLogRaceTasks($id, false));

    expect(array_unique($statuses))->toBe(['sent'])
        ->and(BotListingMessage::query()->where('user_id', $id)->count())->toBe(1)
        ->and(BotListingMessage::query()->where('user_id', $id)->sole()->state)->toBe(CardMessageState::Sent);
});

it('keeps every failed row when ten refused sends race', function (): void {
    $id = User::factory()->create(['telegram_user_id' => 700000002])->id;

    $statuses = concurrently(cardLogRaceTasks($id, true));

    expect(array_unique($statuses))->toBe(['blocked'])
        ->and(BotListingMessage::query()->where('user_id', $id)->where('state', CardMessageState::Failed)->whereNull('message_id')->count())->toBe(10);
});
