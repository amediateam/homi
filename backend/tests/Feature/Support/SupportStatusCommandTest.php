<?php

use App\Enums\Support\ChatState;
use App\Enums\Telegram\TelegramBotKey;
use App\Models\SupportOperator;
use App\Models\SupportThread;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    SupportFlow::configure();
    $this->api = FakeBotApi::install();
});

it('reports exact operator states including blocked, prunes removed operators, verifies username and hides message text', function (): void {
    $this->freezeTime();
    Queue::fake();
    $seenAt = now()->subMinutes(5);
    SupportOperator::factory()->create(['telegram_user_id' => 601, 'chat_state' => ChatState::Active, 'last_seen_at' => $seenAt]);
    SupportOperator::factory()->create(['telegram_user_id' => 602, 'chat_state' => ChatState::Blocked, 'last_seen_at' => null]);
    SupportOperator::factory()->create(['telegram_user_id' => 603]);
    SupportThread::factory()->create(['last_user_message_at' => now()->subDays(2)]);
    config(['telegram.support.username' => 'support_test']);

    $updates = new UpdateFactory;
    SupportFlow::run($this, $updates, $updates->text('unique private status probe text'));

    $this->api->answer('getMe', FakeBotApi::ok(['id' => UpdateFactory::SUPPORT_BOT_ID, 'username' => 'SUPPORT_TEST']));

    $this->artisan('telegram:support', ['operation' => 'status', '--prune' => true])
        ->expectsOutput('Removed operators: 1')
        ->expectsOutput("601 active {$seenAt->toIso8601String()}")
        ->expectsOutput('602 blocked never')
        ->expectsOutput('Open threads: 2')
        ->expectsOutput('Unanswered for over 24 hours: 1')
        ->expectsOutput('Verified @SUPPORT_TEST.')
        ->assertSuccessful();
    expect(SupportOperator::query()->find(603))->toBeNull();

    $this->api->answer('getMe', FakeBotApi::ok(['id' => UpdateFactory::SUPPORT_BOT_ID, 'username' => 'SUPPORT_TEST']));
    expect(Artisan::call('telegram:support', ['operation' => 'status']))->toBe(0);
    $output = Artisan::output();
    expect(explode("\n", trim($output)))->toBe([
        "601 active {$seenAt->toIso8601String()}",
        '602 blocked never',
        'Open threads: 2',
        'Unanswered for over 24 hours: 1',
        'Verified @SUPPORT_TEST.',
    ])
        ->and($output)->not->toContain('unique private status probe text');

    // Operator 602 becomes active again after a successful send.
    $this->travel(2)->seconds();
    $updates->fromUser(602);
    SupportFlow::run($this, $updates, $updates->command('/start'));
    $reseen = now()->toIso8601String();
    $this->api->answer('getMe', FakeBotApi::ok(['id' => UpdateFactory::SUPPORT_BOT_ID, 'username' => 'SUPPORT_TEST']));
    $this->artisan('telegram:support', ['operation' => 'status'])
        ->expectsOutput("601 active {$seenAt->toIso8601String()}")
        ->expectsOutput("602 active {$reseen}")
        ->expectsOutput('Open threads: 2')
        ->expectsOutput('Unanswered for over 24 hours: 1')
        ->expectsOutput('Verified @SUPPORT_TEST.')
        ->assertSuccessful();

    $this->api->answer('getMe', FakeBotApi::ok(['username' => 'someone_else']));
    $this->artisan('telegram:support', ['operation' => 'status'])->assertFailed();
});

it('syncs the support profile with its own token before publication', function (): void {
    config(['telegram.support.username' => null, 'telegram.support.webhook_url' => '', 'telegram.support.webhook_secret' => '']);
    Sleep::fake();
    $this->api->answer('getMe', FakeBotApi::ok([
        'username' => 'support_test', 'supports_inline_queries' => false, 'can_join_groups' => false,
    ]));
    $this->artisan('telegram:profile', ['operation' => 'sync', '--bot' => 'support'])->assertSuccessful();
    $this->api->assertSent('setMyCommands', fn (array $args): bool => array_column($args['commands'], 'command') === ['start']);
    expect(collect($this->api->bots())->uniqueStrict()->all())->toBe([TelegramBotKey::Support]);
});

it('refuses support diff and sync without the support token', function (string $operation): void {
    config(['telegram.support.token' => '']);
    $this->artisan('telegram:profile', ['operation' => $operation, '--bot' => 'support'])->assertFailed();
    $this->api->assertNothingSent();
})->with(['diff', 'sync']);
