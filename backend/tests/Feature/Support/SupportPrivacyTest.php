<?php

use App\Enums\Support\ThreadStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\SupportOperator;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
});

it('erases linked and Telegram-only threads with their relays and minimizes a blocked thread', function (bool $linked, bool $blocked): void {
    Event::fake([MessageLogged::class]);
    $user = User::factory()->telegram()->create();
    $thread = SupportThread::factory()->create([
        'user_id' => $linked ? $user->id : null,
        'telegram_chat_id' => $user->telegram_user_id,
        'status' => $blocked ? ThreadStatus::Blocked : ThreadStatus::Open,
        'blocked_at' => $blocked ? now() : null,
        'listing_number' => 51358,
    ]);
    $otherThread = SupportThread::factory()->create();
    SupportRelay::factory()->create(['thread_id' => $thread->id]);
    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect($receipt->tables['support_threads'])->toBe(1)
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and($otherThread->fresh())->not->toBeNull();
    expect(Event::dispatched(MessageLogged::class, fn (MessageLogged $event): bool => $event->message === 'support.thread_erased')
        ->map(fn (array $arguments): array => [$arguments[0]->level, $arguments[0]->context])->all())
        ->toBe([['info', ['thread_id' => $thread->id]]]);
    if ($blocked) {
        expect($thread->refresh())->status->toBe(ThreadStatus::Blocked)
            ->and($thread->blocked_at)->not->toBeNull();
        foreach (['user_id', 'locale', 'listing_number', 'chat_state', 'last_user_message_at', 'last_operator_message_at', 'created_at', 'updated_at'] as $column) {
            expect($thread->{$column})->toBeNull();
        }
    } else {
        expect($thread->fresh())->toBeNull();
    }
})->with([[true, false], [false, false], [true, true], [false, true]]);

it('does not log a support thread erasure that rolls back', function (): void {
    Event::fake([MessageLogged::class]);
    $user = User::factory()->telegram()->create();
    $thread = SupportThread::factory()->create(['user_id' => $user->id]);

    expect(fn () => DB::transaction(function () use ($user, $thread): never {
        app(ErasureService::class)->erase($user, 'bot');
        expect($thread->fresh())->toBeNull();

        throw new RuntimeException('Roll back erasure');
    }))->toThrow(RuntimeException::class, 'Roll back erasure');

    expect($thread->fresh())->not->toBeNull();
    Event::assertNotDispatched(MessageLogged::class, fn (MessageLogged $event): bool => $event->message === 'support.thread_erased');
});

it('opens a new support thread when a user writes again after erasure', function (): void {
    SupportFlow::configure([601]);
    $api = FakeBotApi::install();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $updates = new UpdateFactory;

    SupportFlow::run($this, $updates, $updates->text());
    $firstId = SupportThread::query()->sole()->id;

    app(ErasureService::class)->erase($user, 'bot');
    expect(SupportThread::query()->count())->toBe(0)
        ->and(SupportRelay::query()->count())->toBe(0);
    $api->assertNotSent('deleteMessage');

    $this->travel(2)->seconds();
    SupportFlow::run($this, $updates, $updates->text());
    $reopened = SupportThread::query()->sole();

    expect($reopened->id)->not->toBe($firstId)
        ->and($reopened->user_id)->toBeNull()
        ->and(SupportRelay::query()->where('thread_id', $reopened->id)->where('purpose', 'message')->count())->toBe(1);
    $api->assertSent('copyMessage', ['chat_id' => 601, 'from_chat_id' => UpdateFactory::FIRST_USER_ID]);
});

it('replays an erasure against a restored Telegram-only thread and its ledger update', function (): void {
    SupportFlow::configure([]);
    $chatId = UpdateFactory::FIRST_USER_ID;
    $thread = SupportThread::factory()->create(['telegram_chat_id' => $chatId, 'created_at' => now()->subDay()]);
    SupportRelay::factory()->create(['thread_id' => $thread->id]);
    (new UpdateFactory)->postSupport((new UpdateFactory)->text())->assertOk();
    Log::spy();

    $since = now()->subMinute()->toIso8601String();
    $hash = SubjectKey::hashValue((string) $chatId);
    app(ErasureLedger::class)->record(ErasureLedger::KIND_USER, $hash, ErasureLedger::MODE_DELETE);
    $this->artisan('privacy:replay-erasures', ['--since' => $since])->assertSuccessful();

    expect($thread->fresh())->toBeNull()
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->count())->toBe(0);
    Log::shouldHaveReceived('info')->with('support.thread_erased', ['thread_id' => $thread->id])->once();
});

it('prunes expired relays, closed threads and inactive threads using the applicable windows', function (): void {
    $this->freezeSecond();
    $recent = SupportThread::factory()->create(['last_user_message_at' => now()]);
    $oldRelay = SupportRelay::factory()->create(['thread_id' => $recent->id, 'created_at' => now()->subDays(91)]);
    $newRelay = SupportRelay::factory()->create(['thread_id' => $recent->id, 'created_at' => now()->subDays(89)]);
    $closedFresh = SupportThread::factory()->create(['status' => ThreadStatus::Closed, 'last_user_message_at' => now()->subDays(30)->addSecond()]);
    $closedOperatorRecent = SupportThread::factory()->create(['status' => ThreadStatus::Closed, 'last_user_message_at' => now()->subDays(31), 'last_operator_message_at' => now()->subDays(29)]);
    $closedOld = SupportThread::factory()->create(['status' => ThreadStatus::Closed, 'last_user_message_at' => now()->subDays(31), 'last_operator_message_at' => now()->subDays(30)]);
    $closedOldEmpty = SupportThread::factory()->create(['status' => ThreadStatus::Closed, 'created_at' => now()->subDays(31)]);
    $old = SupportThread::factory()->create(['last_user_message_at' => now()->subDays(180)]);
    $openEdge = SupportThread::factory()->create(['last_user_message_at' => now()->subDays(180)->addSecond()]);
    $lastAnswer = SupportThread::factory()->create(['last_user_message_at' => now()->subDays(181), 'last_operator_message_at' => now()->subDays(179)]);
    $oldBlock = SupportThread::factory()->create(['status' => ThreadStatus::Blocked, 'blocked_at' => now()->subMonths(13), 'created_at' => null, 'updated_at' => null]);
    $newBlock = SupportThread::factory()->create(['status' => ThreadStatus::Blocked, 'blocked_at' => now()->subMonths(11), 'created_at' => null, 'updated_at' => null]);
    $operator = SupportOperator::factory()->create();

    $this->artisan('privacy:purge-operational')->assertSuccessful();
    $this->artisan('telegram:support-prune')->assertSuccessful();

    expect($oldRelay->fresh())->toBeNull()->and($newRelay->fresh())->not->toBeNull()
        ->and($recent->fresh())->not->toBeNull()
        ->and($closedFresh->fresh())->not->toBeNull()
        ->and($closedOperatorRecent->fresh())->not->toBeNull()
        ->and($closedOld->fresh())->toBeNull()
        ->and($closedOldEmpty->fresh())->toBeNull()
        ->and($old->fresh())->toBeNull()
        ->and($openEdge->fresh())->not->toBeNull()
        ->and($lastAnswer->fresh())->not->toBeNull()
        ->and($oldBlock->fresh())->toBeNull()->and($newBlock->fresh())->not->toBeNull()
        ->and($operator->fresh())->not->toBeNull();
});

it('counts the twelve months of a blocked, erased person again from the last message to support', function (): void {
    $this->freezeSecond();
    SupportFlow::configure([601]);
    FakeBotApi::install();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $thread = SupportThread::factory()->create([
        'user_id' => $user->id,
        'telegram_chat_id' => UpdateFactory::FIRST_USER_ID,
        'status' => ThreadStatus::Blocked,
        'blocked_at' => now(),
    ]);
    app(ErasureService::class)->erase($user, 'bot');
    $blocked = now();
    $written = $blocked->addMonthsNoOverflow(11);

    $this->travelTo($written);
    $updates = new UpdateFactory;
    SupportFlow::run($this, $updates, $updates->text());

    $this->travelTo($blocked->addMonthsNoOverflow(12)->addDay());
    $this->artisan('telegram:support-prune')->assertSuccessful();
    expect($thread->fresh())->not->toBeNull();

    $this->travelTo($written->addMonthsNoOverflow(12)->addDay());
    $this->artisan('telegram:support-prune')->assertSuccessful();
    expect($thread->fresh())->toBeNull();
});

it('keeps support conversation content out of storage and logs', function (): void {
    SupportFlow::configure([601]);
    FakeBotApi::install();
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
        $logs[] = [$event->message, $event->context];
    });
    $updates = (new UpdateFactory)->fromUser(username: 'unique_private_handle');
    $update = $updates->photo('unique private caption');
    $update['message']['from']['first_name'] = 'unique private name';
    SupportFlow::run($this, $updates, $update);
    $this->travel(2)->seconds();
    SupportFlow::run($this, $updates->fromUser(601), SupportFlow::reply($updates->text('unique private answer'), 601));

    $diagnostics = json_encode([
        $logs, TelegramUpdate::query()->get()->toArray(), DB::table('failed_jobs')->get(),
        DB::table('support_threads')->get(), DB::table('support_relays')->get(), DB::table('support_operators')->get(),
        DB::table('user_action_log')->get(),
    ], JSON_THROW_ON_ERROR);

    foreach (['unique private caption', 'unique private name', 'unique private answer', 'unique_private_handle'] as $needle) {
        expect($diagnostics)->not->toContain($needle);
    }
});

it('lets a configured operator remove an erased block by thread number', function (): void {
    SupportFlow::configure([601]);
    $api = FakeBotApi::install();
    $thread = SupportThread::factory()->create(['status' => ThreadStatus::Blocked, 'locale' => null, 'chat_state' => null, 'blocked_at' => now()]);

    $updates = (new UpdateFactory)->fromUser($thread->telegram_chat_id);
    $userUnblock = $updates->command('/unblock', 't_'.$thread->id);
    $updates->postSupport($userUnblock)->assertOk();
    expect(TelegramUpdate::query()->where('update_id', $userUnblock['update_id'])->sole()->payload['message'])->not->toHaveKey('argument');
    app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $userUnblock['update_id']), 'handle']);
    expect($thread->fresh()?->status)->toBe(ThreadStatus::Blocked);
    $api->assertNotSent('copyMessage');

    $updates->fromUser(601);
    SupportFlow::run($this, $updates, $updates->command('/unblock', 't_'.$thread->id));
    expect($thread->fresh())->toBeNull();
});
