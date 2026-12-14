<?php

use App\Enums\Support\ThreadStatus;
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
    $user = User::factory()->telegram()->create();
    $thread = SupportThread::factory()->create([
        'user_id' => $linked ? $user->id : null,
        'telegram_chat_id' => $user->telegram_user_id,
        'status' => $blocked ? ThreadStatus::Blocked : ThreadStatus::Open,
        'blocked_at' => $blocked ? now() : null,
        'listing_number' => 51358,
    ]);
    SupportRelay::factory()->create(['thread_id' => $thread->id]);
    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect($receipt->tables['support_threads'])->toBe(1)
        ->and(SupportRelay::query()->count())->toBe(0);
    if ($blocked) {
        expect($thread->refresh())->status->toBe(ThreadStatus::Blocked)
            ->and($thread->blocked_at)->not->toBeNull();
        foreach (['user_id', 'locale', 'listing_number', 'chat_state', 'last_user_message_at', 'last_operator_message_at', 'created_at', 'updated_at'] as $column) {
            expect($thread->{$column})->toBeNull();
        }
    } else {
        expect($thread->fresh())->toBeNull();
    }
})->with([[true, false], [false, false], [true, true]]);

it('replays an erasure against a restored Telegram-only thread and its ledger update', function (): void {
    SupportFlow::configure([]);
    $chatId = UpdateFactory::FIRST_USER_ID;
    $thread = SupportThread::factory()->create(['telegram_chat_id' => $chatId, 'created_at' => now()->subDay()]);
    SupportRelay::factory()->create(['thread_id' => $thread->id]);
    (new UpdateFactory)->postSupport((new UpdateFactory)->text())->assertOk();

    $since = now()->subMinute()->toIso8601String();
    $hash = SubjectKey::hashValue((string) $chatId);
    app(ErasureLedger::class)->record(ErasureLedger::KIND_USER, $hash, ErasureLedger::MODE_DELETE);
    $this->artisan('privacy:replay-erasures', ['--since' => $since])->assertSuccessful();

    expect($thread->fresh())->toBeNull()
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->count())->toBe(0);
});

it('prunes expired relays, closed threads and inactive threads using the applicable windows', function (): void {
    $recent = SupportThread::factory()->create(['last_user_message_at' => now()]);
    $oldRelay = SupportRelay::factory()->create(['thread_id' => $recent->id, 'created_at' => now()->subDays(91)]);
    $newRelay = SupportRelay::factory()->create(['thread_id' => $recent->id, 'created_at' => now()->subDays(89)]);
    $closed = SupportThread::factory()->create(['status' => ThreadStatus::Closed]);
    $old = SupportThread::factory()->create(['last_user_message_at' => now()->subDays(181)]);
    $lastAnswer = SupportThread::factory()->create(['last_user_message_at' => now()->subDays(181), 'last_operator_message_at' => now()->subDays(179)]);
    $oldBlock = SupportThread::factory()->create(['status' => ThreadStatus::Blocked, 'blocked_at' => now()->subMonths(13), 'created_at' => null, 'updated_at' => null]);
    $newBlock = SupportThread::factory()->create(['status' => ThreadStatus::Blocked, 'blocked_at' => now()->subMonths(11), 'created_at' => null, 'updated_at' => null]);
    $operator = SupportOperator::factory()->create();

    $this->artisan('privacy:purge-operational')->assertSuccessful();
    $this->artisan('telegram:support-prune')->assertSuccessful();

    expect($oldRelay->fresh())->toBeNull()->and($newRelay->fresh())->not->toBeNull()
        ->and($recent->fresh())->not->toBeNull()->and($closed->fresh())->toBeNull()
        ->and($old->fresh())->toBeNull()->and($lastAnswer->fresh())->not->toBeNull()
        ->and($oldBlock->fresh())->toBeNull()->and($newBlock->fresh())->not->toBeNull()
        ->and($operator->fresh())->not->toBeNull();
});

it('keeps support conversation content out of storage, logs and Telescope', function (): void {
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
        DB::table('user_action_log')->get(), DB::table('telescope_entries')->get(),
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
    SupportFlow::run($this, $updates, $updates->command('/unblock', 't_'.$thread->id));
    expect($thread->fresh()?->status)->toBe(ThreadStatus::Blocked);
    $api->assertNotSent('copyMessage');

    $updates->fromUser(601);
    SupportFlow::run($this, $updates, $updates->command('/unblock', 't_'.$thread->id));
    expect($thread->fresh())->toBeNull();
});
