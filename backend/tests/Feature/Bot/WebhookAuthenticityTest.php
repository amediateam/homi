<?php

use App\Models\TelegramUpdate;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Feature — WebhookAuthenticityTest" (KV-TG-001, SEC-031): the hook host, the secret header in constant time
 * and fail closed, the previous secret's rotation window, the body limits and the limiter keyed by bot and address.
 * Every refused case leaves the ledger empty and queues nothing; no captured log record names either secret.
 */

const PREVIOUS_SECRET = 'test-previous-secret-9876543210-ZYXWVUTSRQ';

beforeEach(function (): void {
    Queue::fake();
    $this->factory = new UpdateFactory;
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = $record->message.' '.json_encode($record->context);
    });
});

afterEach(function (): void {
    $logged = implode("\n", $this->logged);

    expect($logged)->not->toContain(UpdateFactory::SECRET)
        ->and($logged)->not->toContain(PREVIOUS_SECRET);
});

function expectRefusedWithoutTrace(): void
{
    expect(TelegramUpdate::query()->count())->toBe(0);
    Queue::assertNothingPushed();
}

it('refuses a request without the secret header', function (): void {
    $response = $this->factory->post($this->factory->command(), secret: null);

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('secret');
    expectRefusedWithoutTrace();
});

it('refuses a wrong secret, another environment\'s secret and a secret that differs only in case or length', function (string $header): void {
    $this->factory->post($this->factory->command(), secret: $header)->assertForbidden();

    expectRefusedWithoutTrace();
})->with([
    'wrong' => ['wrong-secret'],
    'another environment' => ['staging-webhook-secret-0123456789-ABCDEFGH'],
    'other case' => [strtoupper(UpdateFactory::SECRET)],
    'prefix' => [substr(UpdateFactory::SECRET, 0, -1)],
    'longer' => [UpdateFactory::SECRET.'x'],
]);

it('compares the secret as bytes, never as numbers', function (): void {
    config(['telegram.webhook.secret' => '1'.str_repeat('0', 40)]);

    $this->factory->post($this->factory->command(), secret: '1e40')->assertForbidden();
    expectRefusedWithoutTrace();
});

it('refuses every request while the secret is not 32 to 256 characters of A-Z a-z 0-9 _ -', function (string $secret): void {
    config(['telegram.webhook.secret' => $secret]);

    $this->factory->post($this->factory->command(), secret: $secret)->assertForbidden();
    expectRefusedWithoutTrace();
})->with([
    'short' => 'short-secret-0123456789',
    'a space' => 'test webhook secret 0123456789 ABCDEFGHIJ',
    'a dot' => 'test.webhook.secret.0123456789.ABCDEFGHIJ',
    'non-ASCII' => 'тест-webhook-secret-0123456789-ABCDEFGHIJ',
    'too long' => str_repeat('a', 257),
]);

it('never takes a previous secret of another format, and keeps taking the current one', function (string $previous): void {
    // A typo in the previous secret of a rotation must not take the webhook down: only the old secret is refused.
    config(['telegram.webhook.secret_previous' => $previous, 'telegram.webhook.secret_rotated_at' => '2026-12-01T10:00:00Z']);
    $this->travelTo('2026-12-01 10:01:00');

    $this->factory->post($this->factory->command(), secret: $previous)->assertForbidden();
    $this->factory->post($this->factory->command())->assertOk();
})->with([
    'short' => 'short-previous',
    'wrong alphabet' => 'test-previous-secret:9876543210/ZYXWVUTSRQ',
]);

it('takes a secret of the allowed alphabet at both ends of the length', function (int $length): void {
    $secret = substr(str_repeat('Az09_-', 50), 0, $length);
    config(['telegram.webhook.secret' => $secret]);

    $this->factory->post($this->factory->command(), secret: $secret)->assertOk();
})->with([32, 256]);

it('runs with a synthetic secret of the allowed format', function (): void {
    expect(preg_match('/^[A-Za-z0-9_-]{32,256}$/D', (string) config('telegram.webhook.secret')))->toBe(1)
        ->and(preg_match('/^[A-Za-z0-9_-]{32,256}$/D', PREVIOUS_SECRET))->toBe(1);
});

it('refuses every request while the secret is not configured', function (?string $configured, ?string $header): void {
    config(['telegram.webhook.secret' => $configured]);

    $this->factory->post($this->factory->command(), secret: $header)->assertForbidden();
    expectRefusedWithoutTrace();
})->with([
    'empty, no header' => ['', null],
    'empty, empty header' => ['', ''],
    'unset, no header' => [null, null],
    'unset, empty header' => [null, ''],
]);

it('answers 404 to the right secret on another host', function (string $host): void {
    $this->factory->post($this->factory->command(), host: $host)->assertNotFound();

    expectRefusedWithoutTrace();
})->with(['api.homi.test', 'homi.test', 'localhost']);

it('refuses a body over the limit, by its length or by its actual size', function (): void {
    $big = $this->factory->text(str_repeat('a', 2 * 1024 * 1024));

    $this->factory->post($big)->assertStatus(413);
    $this->factory->post(json_encode($big, JSON_THROW_ON_ERROR))->assertStatus(413);
    expectRefusedWithoutTrace();
});

it('refuses a media type other than JSON', function (string $type): void {
    $this->factory->post($this->factory->command(), headers: ['Content-Type' => $type])->assertStatus(415);

    expectRefusedWithoutTrace();
})->with(['text/plain', 'application/x-www-form-urlencoded', 'application/jsonp']);

it('takes JSON with a charset parameter', function (): void {
    $this->factory->post($this->factory->command(), headers: ['Content-Type' => 'application/json; charset=utf-8'])
        ->assertOk()->assertExactJson(['ok' => true]);
});

it('limits requests per bot and client address', function (): void {
    config(['telegram.webhook.rate_limit' => 3]);

    foreach (range(1, 3) as $ignored) {
        $this->factory->post($this->factory->command())->assertOk();
    }

    $this->factory->post($this->factory->command())->assertTooManyRequests();
    $this->factory->post($this->factory->command(), secret: null)->assertTooManyRequests();

    config(['telegram.bot.token' => '987654321:TEST-homi-second-synthetic-token']);
    $this->factory->post($this->factory->command())->assertOk();
});

it('accepts the previous secret only inside the rotation window', function (): void {
    config([
        'telegram.webhook.secret_previous' => PREVIOUS_SECRET,
        'telegram.webhook.secret_rotated_at' => '2026-12-01T10:00:00Z',
    ]);

    $this->travelTo('2026-12-01 10:04:00');
    $this->factory->post($this->factory->command(), secret: PREVIOUS_SECRET)->assertOk();
    $this->factory->post($this->factory->command())->assertOk();

    $this->travelTo('2026-12-01 10:06:00');
    $this->factory->post($this->factory->command(), secret: PREVIOUS_SECRET)->assertForbidden();
    $this->factory->post($this->factory->command())->assertOk();

    $this->travelTo('2026-12-01 09:59:00');
    $this->factory->post($this->factory->command(), secret: PREVIOUS_SECRET)->assertForbidden();

    expect(TelegramUpdate::query()->count())->toBe(3);
});

it('refuses the previous secret when the rotation time is missing or unreadable', function (?string $rotatedAt): void {
    config(['telegram.webhook.secret_previous' => PREVIOUS_SECRET, 'telegram.webhook.secret_rotated_at' => $rotatedAt]);
    $this->travelTo('2026-12-01 10:01:00');

    $this->factory->post($this->factory->command(), secret: PREVIOUS_SECRET)->assertForbidden();
    expectRefusedWithoutTrace();
})->with([
    'missing' => [null],
    'blank' => [''],
    'unreadable' => ['yesterday-ish'],
    'relative now' => ['now'],
    'relative today' => ['today'],
    'relative minus a minute' => ['-1 minute'],
    'a date without a time' => ['2026-12-01'],
]);

it('lets the right secret on the hook host through to the ledger', function (): void {
    $this->factory->post($this->factory->command())->assertOk()->assertExactJson(['ok' => true]);

    expect(TelegramUpdate::query()->count())->toBe(1);
});

it('registers no webhook route at all when TELEGRAM_WEBHOOK_URL is empty at boot', function (?string $url): void {
    // The config file is read with the key changed, and the hooks routes are registered again from it: never the whole
    // application, whose boot would load an `.env` file (CI copies `.env.example`) and leave Dotenv owning the key, and
    // overwriting it, for every later test of the process.
    $config = EnvOverride::with('TELEGRAM_WEBHOOK_URL', $url, fn (): array => require config_path('telegram.php'));
    expect($config['webhook']['host'])->toBe('hook.invalid');

    config(['telegram.webhook' => $config['webhook']]);
    app('router')->setRoutes(new RouteCollection);
    Route::middleware('hooks')->group(base_path('routes/hooks.php'));
    Queue::fake();

    foreach ([UpdateFactory::HOST, 'hook.invalid', 'localhost', 'api.homi.test'] as $host) {
        (new UpdateFactory)->post((new UpdateFactory)->command(), host: $host)->assertNotFound();
    }

    Queue::assertNothingPushed();
})->with(['empty' => [''], 'unset' => [null], 'no host' => ['not a url']]);

it('derives the bot id from the token, and 0 from a blank or malformed one', function (?string $token, int $id): void {
    config(['telegram.bot.token' => $token]);

    expect(app(TelegramBotIdentity::class)->id())->toBe($id);
})->with([
    'synthetic' => ['123456789:TEST-homi-synthetic-token', 123456789],
    'unset' => [null, 0],
    'blank' => ['', 0],
    'no colon' => ['123456789', 0],
    'letters in the id' => ['12a:secret', 0],
    'leading zero' => ['0123:secret', 0],
    'space in the secret' => ['123:sec ret', 0],
]);
