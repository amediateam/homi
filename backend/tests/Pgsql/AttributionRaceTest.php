<?php

use App\Models\User;
use App\Models\UserAttribution;
use App\Services\Telegram\AttributionRecorder;
use App\Telegram\DeepLinks\StartPayloadParser;

/*
 * WP-52, section 2 (SEC-REQ-022): the cap of `bot.attribution.max_rows` holds when starts race. A user one row below
 * the cap starts ten times at once (ten updates, ten workers): the count and the write run under a lock of the user's
 * row, so exactly one start inserts and the other nine overwrite the newest row — the user ends with the cap, and the
 * first touch is still there. The first `/start` of a new user, raced the same way, writes one row per update.
 */
/**
 * Ten starts of one user, each its own ledger row, each answering the id of its row. Every child loads what it needs,
 * then waits for one shared moment, so the ten writes meet.
 *
 * @return list<Closure(): int>
 */
function attributionRaceTasks(int $id, string $payload): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (range(1, 10) as $ledgerRowId) {
        $tasks[] = static function () use ($id, $payload, $ledgerRowId, $startAt): int {
            $recorder = app(AttributionRecorder::class);
            $user = User::query()->findOrFail($id);
            $parsed = StartPayloadParser::parse($payload);

            if ($startAt > microtime(true)) {
                time_sleep_until($startAt);
            }

            return $recorder->record($user, $parsed, ledgerRowId: $ledgerRowId)?->id ?? 0;
        };
    }

    return $tasks;
}

it('keeps a user at the cap when ten starts race one row below it', function (): void {
    $user = User::factory()->create();
    $first = UserAttribution::factory()->for($user)->create(['raw_payload' => 's_web_first', 'touched_at' => now()->subDays(2)]);
    UserAttribution::factory()->for($user)->count(98)->create(['touched_at' => now()->subDay()]);

    concurrently(attributionRaceTasks($user->id, 's_friend'));

    expect(UserAttribution::query()->where('user_id', $user->id)->count())->toBe(100)
        ->and(UserAttribution::query()->whereKey($first->id)->value('raw_payload'))->toBe('s_web_first')
        ->and(UserAttribution::query()->where('user_id', $user->id)->where('raw_payload', 's_friend')->count())->toBe(1);
});

it('writes one row per update when a new user\'s first starts race', function (): void {
    $id = User::factory()->create()->id;

    $ids = concurrently(attributionRaceTasks($id, 's_web_first'));

    expect(UserAttribution::query()->where('user_id', $id)->count())->toBe(10)
        ->and(array_unique($ids))->toHaveCount(10);
});
