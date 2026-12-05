<?php

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatReachabilityChanged;
use App\Models\User;
use App\Services\Radar\ChatReachability;
use Illuminate\Support\Facades\Event;

/*
 * WP-52, section 8: ten workers change one chat at once — ten refused sends, or ten first updates of a new chat — each
 * with the user loaded before the others wrote. Every child loads the user, then waits for one shared moment, so the
 * ten writes meet. The conditional update lets exactly one of them change the row, so the state flips once and one
 * `ChatReachabilityChanged` is raised; each child fakes the event in its own process and returns how many it raised.
 */

/** @return list<Closure(): int> */
function reachabilityRaceTasks(int $id, bool $block): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    foreach (range(1, 10) as $ignored) {
        $tasks[] = static function () use ($id, $block, $startAt): int {
            Event::fake([ChatReachabilityChanged::class]);
            $reachability = app(ChatReachability::class);
            $user = User::query()->findOrFail($id);

            if ($startAt > microtime(true)) {
                time_sleep_until($startAt);
            }

            $block ? $reachability->markBlocked($user, 'send_403') : $reachability->markActive($user);

            return Event::dispatched(ChatReachabilityChanged::class)->count();
        };
    }

    return $tasks;
}

it('flips a chat to blocked once and raises one event when ten refusals race', function (): void {
    $id = User::factory()->create(['bot_chat_state' => BotChatState::Active])->id;

    $raised = concurrently(reachabilityRaceTasks($id, true));

    expect(array_sum($raised))->toBe(1)
        ->and(User::query()->findOrFail($id)->bot_chat_state)->toBe(BotChatState::Blocked);
});

it('flips a new chat to active once when ten first updates race', function (): void {
    $id = User::factory()->create(['bot_chat_state' => BotChatState::Never])->id;

    $raised = concurrently(reachabilityRaceTasks($id, false));

    expect(array_sum($raised))->toBe(1)
        ->and(User::query()->findOrFail($id)->bot_chat_state)->toBe(BotChatState::Active);
});
