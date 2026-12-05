<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatReachabilityChanged;
use App\Events\Telegram\ChatUnreachable;
use App\Models\AccessGrant;
use App\Models\Radar;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Radar\ChatReachability;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\RadarApi;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 8 "Chat reachability": `users.bot_chat_state` follows the bot's own updates — any private message or
 * button marks the chat `active` (the router, after the access guard), `my_chat_member` `kicked` marks it `blocked` and
 * `member` `active`, a send refused with `ChatUnreachable` marks it `blocked`. Each write is conditional and raises
 * `ChatReachabilityChanged` once per real change; the access gate's cached decision is dropped with it. A membership
 * update never creates a user. The ten parallel refusals are in `tests/Pgsql/ChatReachabilityRaceTest.php`.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

function reachabilityUser(BotChatState $state = BotChatState::Never): User
{
    return User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => $state]);
}

it('keeps a user made by the Mini App sign-in at never until the bot hears from him (row 1)', function (): void {
    expect(reachabilityUser()->fresh()?->bot_chat_state)->toBe(BotChatState::Never);
});

it('marks the chat active on any private message or button, once per change (rows 2 and 5)', function (string $kind): void {
    Event::fake([ChatReachabilityChanged::class]);
    $user = reachabilityUser(BotChatState::Blocked);
    $update = match ($kind) {
        'text' => $this->factory->text('двушка'),
        'command' => $this->factory->command('/nosuch'),
        'button' => $this->factory->callback('k1:zz'),
        'photo' => $this->factory->photo(),
        'write access' => $this->factory->writeAccessAllowed(),
    };

    $this->factory->post($update)->assertOk();
    $this->factory->post($this->factory->text('ещё'))->assertOk();

    expect($user->fresh()?->bot_chat_state)->toBe(BotChatState::Active);
    Event::assertDispatchedTimes(ChatReachabilityChanged::class, 1);
    Event::assertDispatched(ChatReachabilityChanged::class, fn (ChatReachabilityChanged $event): bool => $event->userId === $user->id && $event->state === BotChatState::Active);
})->with(['text', 'command', 'button', 'photo', 'write access']);

it('writes nothing for a message of a user whose chat is already active', function (): void {
    reachabilityUser(BotChatState::Active);
    Event::fake([ChatReachabilityChanged::class]);
    $updates = [];
    DB::listen(function ($query) use (&$updates): void {
        if (str_contains($query->sql, 'bot_chat_state') && str_starts_with(strtolower($query->sql), 'update')) {
            $updates[] = $query->sql;
        }
    });

    $this->factory->post($this->factory->text('двушка'))->assertOk();

    expect($updates)->toBe([]);
    Event::assertNotDispatched(ChatReachabilityChanged::class);
});

it('marks the chat blocked on a kick and raises ChatUnreachable after the state is stored (row 3)', function (): void {
    $user = reachabilityUser(BotChatState::Active);
    $seen = [];
    Event::listen(ChatUnreachable::class, function (ChatUnreachable $event) use (&$seen): void {
        $seen[] = [$event->userId, User::query()->findOrFail($event->userId)->bot_chat_state];
    });

    $this->factory->post($this->factory->myChatMember('kicked'))->assertOk();

    expect($user->fresh()?->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($seen)->toBe([[$user->id, BotChatState::Blocked]])
        ->and($this->api->calls())->toBe([]);
});

it('marks the chat active again when the user unblocks the bot (row 4)', function (): void {
    $user = reachabilityUser(BotChatState::Blocked);

    $this->factory->post($this->factory->myChatMember('member'))->assertOk();

    expect($user->fresh()?->bot_chat_state)->toBe(BotChatState::Active)
        ->and($this->api->calls())->toBe([]);
});

it('follows the kick and the return of a user whose access is blocked (rows 3 and 4)', function (): void {
    $user = reachabilityUser(BotChatState::Active);
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);

    $this->factory->post($this->factory->myChatMember('kicked'))->assertOk();
    $kicked = $user->fresh()?->bot_chat_state;
    $this->factory->post($this->factory->myChatMember('member'))->assertOk();

    expect($kicked)->toBe(BotChatState::Blocked)
        ->and($user->fresh()?->bot_chat_state)->toBe(BotChatState::Active)
        ->and($this->api->calls())->toBe([]);
});

it('creates no user for a membership update of someone unknown', function (string $status): void {
    $this->factory->post($this->factory->myChatMember($status))->assertOk();

    expect(User::query()->count())->toBe(0);
})->with(['kicked', 'member']);

it('marks the chat blocked when a send is refused (row 6)', function (): void {
    Event::fake([ChatReachabilityChanged::class]);
    $user = reachabilityUser(BotChatState::Active);

    ChatUnreachable::dispatch($user->id);
    ChatUnreachable::dispatch($user->id);

    expect($user->fresh()?->bot_chat_state)->toBe(BotChatState::Blocked);
    Event::assertDispatchedTimes(ChatReachabilityChanged::class, 1);
    Event::assertDispatched(ChatReachabilityChanged::class, fn (ChatReachabilityChanged $event): bool => $event->state === BotChatState::Blocked && $event->reason === 'send_403');
});

it('keeps the object it was given in step with the row, and raises one event per real change', function (): void {
    Event::fake([ChatReachabilityChanged::class]);
    $user = reachabilityUser(BotChatState::Active);
    $stale = User::query()->findOrFail($user->id);
    $reachability = app(ChatReachability::class);

    $reachability->markBlocked($user, 'user_blocked');
    $reachability->markBlocked($stale, 'send_403');

    expect($user->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($user->isDirty('bot_chat_state'))->toBeFalse()
        ->and($stale->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($reachability->canWrite($user))->toBeFalse();
    Event::assertDispatchedTimes(ChatReachabilityChanged::class, 1);

    $reachability->markActive($user);

    expect($reachability->canWrite($user))->toBeTrue();
    Event::assertDispatchedTimes(ChatReachabilityChanged::class, 2);
});

it('drops the cached access decision when the chat changes', function (): void {
    $user = reachabilityUser(BotChatState::Active);
    app(AccessGate::class)->decide($user);

    expect(Cache::has('access:decision:'.$user->id))->toBeTrue();

    app(ChatReachability::class)->markBlocked($user, 'user_blocked');

    expect(Cache::has('access:decision:'.$user->id))->toBeFalse();
});

it('lets a radar write answer no_chat once the user blocked the bot (the consumer of WP-45)', function (): void {
    config(['radar.require_chat' => true]);
    $user = reachabilityUser(BotChatState::Active);
    $radar = Radar::factory()->for($user)->paused()->create();
    $this->factory->post($this->factory->myChatMember('kicked'))->assertOk();

    RadarApi::actAs(User::query()->findOrFail($user->id));
    $this->patchJson("/api/v1/radars/{$radar->id}", ['active' => true])
        ->assertStatus(409)->assertJsonPath('code', 'no_chat');
});
