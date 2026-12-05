<?php

use App\Console\Commands\Telegram\WebhookCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-50, "Feature — WebhookCommandTest" (KV-TG-005, DEC-45): `telegram:webhook` is for a developer's own dev bot. It
 * refuses staging and production before the client is resolved, refuses a secret or a URL that would break or point
 * at a server, sends `setWebhook` with the configuration, and no output or log line holds the token or the secret.
 */

const COMMAND_TOKEN = '123456789:TEST-homi-synthetic-token';

const COMMAND_SECRET = 'test-webhook-secret-0123456789-ABCDEFGHIJ';

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = $record->message.' '.json_encode($record->context);
    });
    app()['env'] = 'local';
});

afterEach(function (): void {
    app()['env'] = 'testing';
});

/**
 * Runs the command and answers its exit code and output.
 *
 * @param  array<string, mixed>  $arguments
 * @return array{0: int, 1: string}
 */
function webhookCommand(array $arguments): array
{
    $code = Artisan::call('telegram:webhook', $arguments);

    return [$code, Artisan::output()];
}

/** Asserts no output and no log line of the run holds the token or a secret. */
function assertNoSecretIn(string $output): void
{
    $logged = implode("\n", test()->logged->getArrayCopy());

    foreach ([COMMAND_TOKEN, 'TEST-homi-synthetic-token', COMMAND_SECRET, 'previous-secret-0123456789-abcdefghij'] as $secret) {
        expect($output)->not->toContain($secret)
            ->and($logged)->not->toContain($secret);
    }
}

it('refuses every action under production and staging, before any request', function (string $environment, string $action): void {
    app()['env'] = $environment;

    [$code, $output] = webhookCommand(['action' => $action]);

    expect($code)->toBe(1)
        ->and($output)->toContain(WebhookCommand::REFUSAL);
    $this->api->assertNothingSent();
    assertNoSecretIn($output);
})->with([
    'production, set' => ['production', 'set'],
    'production, info' => ['production', 'info'],
    'staging, info' => ['staging', 'info'],
    'staging, delete' => ['staging', 'delete'],
    'staging, set' => ['staging', 'set'],
]);

it('refuses set without a secret', function (?string $secret): void {
    config(['telegram.webhook.secret' => $secret]);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(1)
        ->and($output)->toContain('secret is not configured');
    $this->api->assertNothingSent();
})->with(['blank' => [''], 'null' => [null], 'spaces' => ['   ']]);

it('refuses set with a secret the webhook would refuse, and never prints it', function (): void {
    config(['telegram.webhook.secret' => 'short secret with spaces!']);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(1)
        ->and($output)->toContain('32 to 256 characters')
        ->and($output)->not->toContain('short secret with spaces!');
    $this->api->assertNothingSent();
});

it('refuses set to a server host or an address that is not https', function (string $url, string $reason): void {
    config(['telegram.webhook.url' => $url]);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(1)
        ->and($output)->toContain($reason);
    $this->api->assertNothingSent();
    assertNoSecretIn($output);
})->with([
    'production' => ['https://hook.homi.uz/telegram/webhook', 'server host'],
    'staging' => ['https://hook.staging.homi.uz/telegram/webhook', 'server host'],
    'production, upper case and a trailing dot' => ['https://HOOK.HOMI.UZ./telegram/webhook', 'server host'],
    'plain http' => ['http://hook.example.dev/telegram/webhook', 'not an https address'],
    'blank' => ['', 'not an https address'],
]);

it('sets the webhook with the URL, the secret, the three update types, 40 connections and no drop', function (): void {
    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(0)
        ->and($output)->toContain('https://hook.homi.test/telegram/webhook');
    $this->api->assertSent('setWebhook', [
        'url' => 'https://hook.homi.test/telegram/webhook',
        'secret_token' => COMMAND_SECRET,
        'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
        'max_connections' => 40,
        'drop_pending_updates' => false,
    ]);
    expect($this->api->methods())->toBe(['setWebhook']);
    assertNoSecretIn($output);
});

it('drops the pending updates with --drop-pending', function (): void {
    [$code] = webhookCommand(['action' => 'set', '--drop-pending' => true]);

    expect($code)->toBe(0);
    $this->api->assertSent('setWebhook', ['drop_pending_updates' => true]);
});

it('warns for a .loc host and still sends the call', function (): void {
    config(['telegram.webhook.url' => 'https://hook.homi.loc/telegram/webhook']);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(0)
        ->and($output)->toContain('Telegram cannot reach a .loc host');
    $this->api->assertSent('setWebhook', ['url' => 'https://hook.homi.loc/telegram/webhook']);
});

it('prints the webhook info with the last error in Asia/Tashkent, and no secret or token', function (): void {
    config(['telegram.webhook.secret_previous' => 'previous-secret-0123456789-abcdefghij']);
    $this->api->answer('getWebhookInfo', FakeBotApi::ok([
        'url' => 'https://hook.homi.test/telegram/webhook',
        'has_custom_certificate' => false,
        'pending_update_count' => 3,
        'last_error_date' => 1_790_000_000,
        'last_error_message' => 'Wrong response from the webhook: 403 Forbidden',
        'max_connections' => 40,
        'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
    ]));

    [$code, $output] = webhookCommand(['action' => 'info']);

    expect($code)->toBe(0)
        ->and($output)->toContain('https://hook.homi.test/telegram/webhook')
        ->and($output)->toContain('3')
        ->and($output)->toContain('2026-09-21 19:13:20 +05')
        ->and($output)->toContain('Wrong response from the webhook: 403 Forbidden')
        ->and($output)->toContain('40')
        ->and($output)->toContain('message, callback_query, my_chat_member');
    expect($this->api->methods())->toBe(['getWebhookInfo']);
    assertNoSecretIn($output);
});

it('scrubs a token, a secret or a phone that Telegram echoes back in the webhook info', function (): void {
    $this->api->answer('getWebhookInfo', FakeBotApi::ok([
        'url' => 'https://hook.homi.test/telegram/webhook?leak='.COMMAND_SECRET,
        'pending_update_count' => 0,
        'last_error_date' => 1_790_000_000,
        'last_error_message' => 'Wrong response from bot'.COMMAND_TOKEN.' with '.COMMAND_SECRET.' for +998000000001',
        'max_connections' => 40,
        'allowed_updates' => ['message'],
    ]));

    [$code, $output] = webhookCommand(['action' => 'info']);

    expect($code)->toBe(0)
        ->and($output)->toContain('Wrong response from bot***')
        ->and($output)->not->toContain('998000000001');
    assertNoSecretIn($output);
});

it('deletes the webhook', function (): void {
    [$code] = webhookCommand(['action' => 'delete']);

    expect($code)->toBe(0)
        ->and($this->api->methods())->toBe(['deleteWebhook']);
});

it('ends with exit 1 and a message without the token when the Bot API refuses', function (string $action): void {
    $this->api->answer('setWebhook', FakeBotApi::error(401, 'Unauthorized: bot'.COMMAND_TOKEN));
    $this->api->answer('getWebhookInfo', FakeBotApi::unauthorized());
    $this->api->answer('deleteWebhook', FakeBotApi::unauthorized());

    [$code, $output] = webhookCommand(['action' => $action]);

    expect($code)->toBe(1)
        ->and($output)->toContain('Unauthorized');
    assertNoSecretIn($output);
})->with(['set', 'info', 'delete']);

it('refuses an unknown action without a request', function (): void {
    [$code, $output] = webhookCommand(['action' => 'reset']);

    expect($code)->toBe(1)
        ->and($output)->toContain('set, info or delete');
    $this->api->assertNothingSent();
});

it('runs only where both the environment and app.env are exactly local or testing', function (string $environment, string $appEnv): void {
    app()['env'] = $environment;
    config(['app.env' => $appEnv]);

    [$code, $output] = webhookCommand(['action' => 'delete']);

    expect($code)->toBe(1)
        ->and($output)->toContain(WebhookCommand::REFUSAL);
    $this->api->assertNothingSent();
})->with([
    'APP_ENV=Production' => ['Production', 'Production'],
    'prod' => ['prod', 'prod'],
    'stage' => ['stage', 'stage'],
    'staging2' => ['staging2', 'staging2'],
    'blank' => ['', ''],
    'LOCAL' => ['LOCAL', 'LOCAL'],
    '--env=local on a server: environment local, app.env production' => ['local', 'production'],
    'environment testing, app.env staging' => ['testing', 'staging'],
    'environment production, app.env local' => ['production', 'local'],
]);

it('runs where both are local, or both are testing', function (string $environment): void {
    app()['env'] = $environment;
    config(['app.env' => $environment]);

    [$code] = webhookCommand(['action' => 'delete']);

    expect($code)->toBe(0)
        ->and($this->api->methods())->toBe(['deleteWebhook']);
})->with(['local', 'testing']);

it('refuses set to a URL with userinfo or an encoded host, and never prints them', function (string $url): void {
    config(['telegram.webhook.url' => $url]);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(1)
        ->and($output)->not->toContain('hunter2')
        ->and($output)->not->toContain('%2E');
    $this->api->assertNothingSent();
})->with([
    'user and password' => ['https://dev:hunter2@hook.example.dev/telegram/webhook'],
    'a user' => ['https://hunter2@hook.example.dev/telegram/webhook'],
    'a percent-encoded server host' => ['https://hook%2Ehomi%2Euz/telegram/webhook'],
]);

it('scrubs the URL it prints after set', function (): void {
    config(['telegram.webhook.url' => 'https://hook.example.dev/telegram/webhook?leak='.COMMAND_SECRET]);

    [$code, $output] = webhookCommand(['action' => 'set']);

    expect($code)->toBe(0)
        ->and($output)->toContain('https://hook.example.dev/telegram/webhook?leak=***');
    assertNoSecretIn($output);
});

it('reads TELEGRAM_WEBHOOK_MAX_CONNECTIONS within 1 to 100, else 40', function (?string $raw, int $expected): void {
    $config = EnvOverride::with('TELEGRAM_WEBHOOK_MAX_CONNECTIONS', $raw, fn (): array => require config_path('telegram.php'));

    expect($config['webhook']['max_connections'])->toBe($expected);
})->with([
    'unset' => [null, 40],
    'blank' => ['', 40],
    'not a number' => ['many', 40],
    'a fraction' => ['40.5', 40],
    'zero' => ['0', 40],
    'negative' => ['-5', 40],
    'above 100' => ['101', 40],
    'one' => ['1', 1],
    'one hundred' => ['100', 100],
    'in range' => ['55', 55],
    'true, which env() reads as a bool' => ['true', 40],
    'false' => ['false', 40],
    '(true)' => ['(true)', 40],
]);

/** Registers `telegram:webhook` as a run outside PHPUnit would see it: the PHPUnit seam answers false. */
function webhookCommandOutsidePhpUnit(): void
{
    app(Kernel::class)->registerCommand(new class extends WebhookCommand
    {
        protected static function underPhpUnit(): bool
        {
            return false;
        }
    });
}

it('refuses testing outside PHPUnit: APP_ENV=testing in a server shell opens nothing', function (string $action): void {
    webhookCommandOutsidePhpUnit();
    app()['env'] = 'testing';
    config(['app.env' => 'testing']);

    [$code, $output] = webhookCommand(['action' => $action]);

    expect($code)->toBe(1)
        ->and($output)->toContain(WebhookCommand::REFUSAL);
    $this->api->assertNothingSent();
})->with(['set', 'info', 'delete']);

it('still runs under local outside PHPUnit', function (): void {
    webhookCommandOutsidePhpUnit();
    config(['app.env' => 'local']);

    [$code] = webhookCommand(['action' => 'delete']);

    expect($code)->toBe(0)
        ->and($this->api->methods())->toBe(['deleteWebhook']);
});

it('refuses every action while the configured URL is on a server host, also under local', function (string $action, string $url): void {
    config(['app.env' => 'local', 'telegram.webhook.url' => $url]);

    [$code, $output] = webhookCommand(['action' => $action]);

    expect($code)->toBe(1)
        ->and($output)->toContain('server host');
    $this->api->assertNothingSent();
})->with(['info', 'delete', 'set'])->with([
    'production' => ['https://hook.homi.uz/telegram/webhook'],
    'staging, upper case, trailing dot' => ['https://HOOK.Staging.HOMI.uz./telegram/webhook'],
]);

it('refuses every action while the configured host is not plain ASCII, and never prints it', function (string $action, string $url): void {
    config(['app.env' => 'local', 'telegram.webhook.url' => $url]);

    [$code, $output] = webhookCommand(['action' => $action]);

    expect($code)->toBe(1)
        ->and($output)->toContain('plain https host')
        ->and($output)->not->toContain('homi.uz');
    $this->api->assertNothingSent();
})->with(['info', 'delete', 'set'])->with([
    'a full-width dot' => ['https://hook。homi.uz/x'],
    'a space' => ['https://hook.homi.uz /x'],
    'a percent' => ['https://hook%2Ehomi%2Euz/x'],
    'a Cyrillic letter' => ['https://hооk.homi.uz/x'],
]);

it('lets info and delete through with no webhook URL configured', function (string $action): void {
    config(['app.env' => 'local', 'telegram.webhook.url' => '']);

    [$code] = webhookCommand(['action' => $action]);

    expect($code)->toBe(0)
        ->and($this->api->methods())->toHaveCount(1);
})->with(['info', 'delete']);
