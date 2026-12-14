<?php

use App\Enums\Telegram\TelegramBotKey;
use App\Models\SupportOperator;
use App\Models\SupportThread;
use Illuminate\Support\Sleep;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    SupportFlow::configure();
    $this->api = FakeBotApi::install();
});

it('reports operator states, prunes removed operators, and verifies the public username', function (): void {
    SupportOperator::factory()->create(['telegram_user_id' => 601, 'chat_state' => 'active']);
    SupportOperator::factory()->create(['telegram_user_id' => 603]);
    SupportThread::factory()->create(['last_user_message_at' => now()->subDays(2)]);
    config(['telegram.support.username' => 'support_test']);
    $this->api->answer('getMe', FakeBotApi::ok(['id' => UpdateFactory::SUPPORT_BOT_ID, 'username' => 'SUPPORT_TEST']));

    $this->artisan('telegram:support', ['operation' => 'status', '--prune' => true])
        ->expectsOutputToContain('601')
        ->expectsOutputToContain('active')
        ->expectsOutputToContain('602')
        ->expectsOutputToContain('unknown')
        ->expectsOutputToContain('Open threads: 1')
        ->expectsOutputToContain('Unanswered for over 24 hours: 1')
        ->assertSuccessful();
    expect(SupportOperator::query()->find(603))->toBeNull();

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
