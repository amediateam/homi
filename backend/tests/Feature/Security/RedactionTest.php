<?php

use App\Logging\AddRedaction;
use App\Logging\RedactSecrets;
use Illuminate\Support\Facades\Http;
use Psr\Log\LoggerInterface;
use Tests\Support\InitDataSigner;
use Tests\Support\LeakLogChannels;

/*
 * WP-70, "Logging without personal data" (SEC-REQ-013, SEC-REQ-047): each kind of secret or personal value of the
 * specification's table is absent from what every log channel writes — in the message, in the context, and in the
 * message of an exception with its previous one, which becomes text only in the formatter — and a line without one is
 * written as before.
 */

/** The settings of the table's "configured values" row, by name, each with a value of its own. */
$configured = [
    'app.key' => 'base64:'.base64_encode(str_repeat('K', 32)),
    'telegram.webhook.secret' => str_repeat('hook-', 8),
    'telegram.webhook.secret_previous' => str_repeat('prev-', 8),
    'telegram.support.webhook_secret' => str_repeat('shook-', 7),
    'telegram.updates.encryption_key' => 'base64:'.base64_encode(str_repeat('U', 32)),
    'telegram.phone_hmac_pepper' => str_repeat('pepper-', 6),
    'legacy.service_key' => str_repeat('legacy-', 6),
    'analytics.posthog.project_key' => str_repeat('project-', 5),
    'analytics.posthog.personal_api_key' => str_repeat('personal-', 5),
    'metrics.token' => str_repeat('scrape/+', 5),
    'meta_ads.access_token' => str_repeat('meta-', 8),
    'erasure.subject_key' => str_repeat('erase-', 7),
    'contacts.author_key_secret' => str_repeat('author-', 6),
    'contacts.call_link_signing_key' => str_repeat('calling-', 5),
    'owner.shown_point.secret' => str_repeat('point-', 7),
    'database.redis.default.password' => str_repeat('redis-', 7),
    'reverb.apps.apps.0.secret' => str_repeat('reverb-', 6),
];

/** The value of a configured secret as it could be printed: without Laravel's `base64:` prefix. */
$bare = fn (string $value): string => (string) preg_replace('/^base64:/', '', $value);

beforeEach(function () use ($configured): void {
    config([...$configured, 'app.previous_keys' => ['base64:'.base64_encode(str_repeat('P', 32)), 'base64:'.base64_encode(str_repeat('Q', 32))]]);

    foreach (array_keys(config('ai.providers')) as $index => $provider) {
        config(["ai.providers.{$provider}.key" => 'provider-'.$index.'-'.str_repeat('k', 24)]);
    }

    LeakLogChannels::isolate();

    /**
     * What the channel wrote with the value in the message, in a placeholder, in the context and in an exception.
     *
     * @param  array<string, mixed>  $context
     */
    $this->lines = fn (string $channel, string $text, array $context): array => [
        'message' => LeakLogChannels::written($channel, fn (LoggerInterface $log) => $log->warning('Marker one: '.$text)),
        'placeholder' => LeakLogChannels::written($channel, fn (LoggerInterface $log) => $log->warning('Marker one: {value}', ['value' => $text])),
        'context' => LeakLogChannels::written($channel, fn (LoggerInterface $log) => $log->warning('Marker one', [...$context, 'nested' => ['deeper' => [...$context, 'list' => [$text]]]])),
        'exception' => LeakLogChannels::written($channel, fn (LoggerInterface $log) => $log->error('Marker one', ['exception' => new RuntimeException('Outer: '.$text, 0, new LogicException('Inner: '.$text))])),
    ];
});

afterEach(function (): void {
    LeakLogChannels::clean();
});

/** The kinds of the table: a text, a context and what must be absent of both. */
$kinds = function () use ($configured, $bare): array {
    $bot = '700100200:'.str_repeat('Bb4_', 9);
    $launch = InitDataSigner::valid(1_790_000_000);
    $hash = (string) InitDataSigner::field($launch, 'hash');
    $sanctum = '41|'.str_repeat('Ab3', 16);
    $phrase = 'private phrase 7f3a';
    $kinds = [
        'a bot token' => ["token {$bot} refused", ['given' => $bot], [$bot, substr($bot, 10)]],
        'a bot token in an address of the Bot API' => ["GET https://api.telegram.org/bot{$bot}/getMe failed", ['url' => "https://api.telegram.org/file/bot{$bot}/voice/a.oga"], [$bot, substr($bot, 10)]],
        'a URL-encoded bot token' => ['GET /x?t='.rawurlencode($bot), ['url' => '/x?t='.rawurlencode($bot)], [rawurlencode($bot), substr($bot, 10)]],
        'a signed launch value' => ["launch {$launch}", ['given' => $launch], [$launch, $hash, 'dilnoza_k', 'Dilnoza']],
        'a launch value in an address' => ['GET /?tgWebAppData='.rawurlencode($launch), ['url' => '/?tgWebAppData='.rawurlencode($launch)], [rawurlencode($launch), $hash, 'dilnoza_k']],
        'a launch value under its keys' => ['initData='.$launch.' init_data="'.$launch.'"', ['initData' => $launch, 'init_data' => ['raw' => $launch], 'tgWebAppData' => $launch], [$launch, $hash, 'dilnoza_k']],
        'a bearer token' => ["Authorization: Bearer {$sanctum}", ['headers' => ['Authorization' => ["Bearer {$sanctum}"], 'cookie' => "homi_session={$sanctum}"]], [$sanctum, substr($sanctum, 3)]],
        'a Sanctum token alone' => ["token {$sanctum} expired", ['given' => $sanctum], [$sanctum, substr($sanctum, 3)]],
        'the payload of an update' => [
            json_encode(['message' => ['text' => $phrase, 'caption' => $phrase.' two', 'contact' => ['phone_number' => '901234567', 'first_name' => 'Zebulon'], 'voice' => ['file_id' => 'voice-file-9c1']]], JSON_THROW_ON_ERROR),
            ['message' => ['text' => $phrase, 'caption' => $phrase.' two', 'contact' => ['phone_number' => '901234567', 'first_name' => 'Zebulon'], 'voice' => ['file_id' => 'voice-file-9c1']]],
            [$phrase, '901234567', 'Zebulon', 'voice-file-9c1'],
        ],
        'the ad tag of a click' => ['GET /go/a?fbclid=IwAR0-private_tag', ['fbclid' => 'IwAR0-private_tag'], ['IwAR0-private_tag']],
    ];

    foreach (['+998 90 123-45-67', '+998901234567', '998901234567', '90 123 45 67', '(90) 123-45-67', '901234567', '8 916 123 45 67', '+7 (916) 123-45-67'] as $phone) {
        $kinds["the phone {$phone}"] = ["call {$phone} now", ['given' => $phone, 'phone_number' => $phone], [$phone, '123-45-67', '123 45 67', '1234567']];
    }

    foreach ($configured as $setting => $value) {
        $kinds["the value of {$setting}"] = ['using '.$value.' and '.rawurlencode($bare($value)), ['given' => $value], [$bare($value), rawurlencode($bare($value))]];
    }

    foreach (['P', 'Q'] as $letter) {
        $value = base64_encode(str_repeat($letter, 32));
        $kinds["the previous key {$letter}"] = ["using base64:{$value}", ['given' => $value], [$value]];
    }

    return $kinds;
};

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('taps every channel but the two that write nothing of their own', function (): void {
    $untapped = array_keys(array_filter(config('logging.channels'), fn (array $channel): bool => ! in_array(AddRedaction::class, $channel['tap'] ?? [], true)));

    expect($untapped)->toEqualCanonicalizing(['null', 'emergency'], 'A channel without the redaction: give it the tap of config/logging.php.')
        ->and(array_values(array_diff(array_keys(config('logging.channels')), $untapped)))->toEqualCanonicalizing(array_keys(LeakLogChannels::HANDLERS), 'Add the new channel to LeakLogChannels::HANDLERS, so it is tested here.')
        ->and(config('logging.channels.null.handler'))->toBe('Monolog\Handler\NullHandler');
});

it('redacts once per channel, in the processor and in the formatter', function (string $channel): void {
    expect(LeakLogChannels::redactionOf($channel))->toBe([1, 1]);
})->with(array_keys(LeakLogChannels::HANDLERS));

it('writes none of the kinds in the message, a placeholder or the context', function (string $channel) use ($kinds): void {
    $leaks = [];

    foreach ($kinds() as $kind => [$text, $context, $needles]) {
        foreach (array_diff_key(($this->lines)($channel, $text, $context), ['exception' => true]) as $place => $line) {
            expect($line)->toContain('Marker one');

            if (array_any($needles, fn (string $needle): bool => str_contains($line, $needle))) {
                $leaks[] = "{$kind} in the {$place}";
            }
        }
    }

    expect($leaks)->toBe([]);
})->with(array_keys(LeakLogChannels::HANDLERS));

it('writes none of the kinds from the message of an exception or of its previous one', function (string $channel) use ($kinds): void {
    $leaks = [];

    foreach (array_diff_key($kinds(), ['the payload of an update' => true]) as $kind => [$text, $context, $needles]) {
        $line = ($this->lines)($channel, $text, $context)['exception'];
        expect($line)->toContain('Marker one', 'Outer: ');

        if (array_any($needles, fn (string $needle): bool => str_contains($line, $needle))) {
            $leaks[] = $kind;
        }
    }

    expect($leaks)->toBe([]);
})->with(array_keys(LeakLogChannels::HANDLERS));

it('writes no payload of an update from the message of an exception, where its quotes are escaped once more', function (string $channel) use ($kinds): void {
    [$text, $context, $needles] = $kinds()['the payload of an update'];
    $line = ($this->lines)($channel, $text, $context)['exception'];

    expect($line)->toContain('Marker one', 'Outer: ')
        ->and(array_values(array_filter($needles, fn (string $needle): bool => str_contains($line, $needle))))->toBe([]);
})->with(array_keys(LeakLogChannels::HANDLERS));

it('finds the value of a key in a JSON text however often its quotes are escaped, and ends where it ends', function (int $times): void {
    $phrase = 'he said "one\\two" \\'."\n".'end';
    $text = json_encode(['id' => 7, 'text' => $phrase, 'access_token' => 'EAAB-private', 'last_name' => 'Zebulon', 'after' => 'kept'], JSON_THROW_ON_ERROR);

    for ($time = 1; $time < $times; $time++) {
        $text = json_encode(['body' => $text], JSON_THROW_ON_ERROR);
    }

    $clean = app(RedactSecrets::class)->text($text);

    for ($time = 1; $time < $times; $time++) {
        $clean = json_decode($clean, true, flags: JSON_THROW_ON_ERROR)['body'];
    }

    expect(json_decode($clean, true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['id' => 7, 'text' => '[redacted]', 'access_token' => '[redacted]', 'last_name' => '[redacted]', 'after' => 'kept']);
})->with([1, 2, 3, 4]);

it('cleans the forms a value takes in an address', function (string $text, string $clean): void {
    expect(app(RedactSecrets::class)->text($text))->toBe($clean);
})->with([
    'a phone with encoded blanks' => ['GET /x?q=%2B998%2090%20123%2045%2067&a=1', 'GET /x?q=%2B[phone]&a=1'],
    'a phone with encoded brackets' => ['GET /x?q=(90)&p=%28998%2990%20123-45-67', 'GET /x?q=(90)&p=%28[phone]'],
    'a phone encoded twice' => ['GET /x?q=998%252090%2520123%252045%252067', 'GET /x?q=[phone]'],
    'a Sanctum token' => ['GET /x?t=41%7C'.str_repeat('Ab3', 16), 'GET /x?t=[redacted]'],
    'an ordinary address' => ['GET /x?from=2026-12-24%2010:30&rooms=2%203&price=300%20500', 'GET /x?from=2026-12-24%2010:30&rooms=2%203&price=300%20500'],
]);

it('reads a long hostile text in time and keeps the line', function (string $text): void {
    $started = hrtime(true);
    $clean = app(RedactSecrets::class)->text('Marker one '.$text);

    expect($clean)->toStartWith('Marker one')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
})->with([
    'an encoded percent sign repeated' => fn (): string => '123456789%'.str_repeat('25', 100_000),
    'backslashes' => fn (): string => str_repeat('\\', 200_000),
    'keys without an end' => fn (): string => str_repeat('"text":"', 25_000),
    'escaped keys without an end' => fn (): string => str_repeat('\\"text\\":\\"', 15_000),
    'digits and encoded blanks' => fn (): string => str_repeat('99%20', 40_000),
]);

it('writes no key of a provider of config/ai.php', function (): void {
    $keys = array_map(fn (array $provider): string => $provider['key'], config('ai.providers'));
    $line = LeakLogChannels::written('single', fn (LoggerInterface $log) => $log->warning('Marker one '.implode(' ', $keys), ['keys' => array_values($keys)]));

    expect($keys)->not->toBe([])
        ->and($line)->toContain('Marker one')
        ->and(array_values(array_filter($keys, fn (string $key): bool => str_contains($line, $key))))->toBe([]);
});

it('leaves an ordinary line as it was written', function (string $channel): void {
    $message = 'Telegram sign-in refused.';
    $context = [
        'reason' => 'too_many_exchanges', 'user_id' => 987654, 'listing' => 100018, 'price' => '850 000 000 сум', 'ratio' => 0.2, 'ok' => true,
        'none' => null, 'at' => '2026-12-24T09:30:00+05:00', 'url' => 'https://homi.uz/uz/listing/100018?city=tashkent', 'ids' => ['01JH0000000000000000000000'],
    ];
    $log = fn (LoggerInterface $logger) => $logger->info($message, $context);
    $this->freezeTime();

    $redacted = LeakLogChannels::written($channel, $log);

    config(["logging.channels.{$channel}.tap" => [], 'logging.channels.single.tap' => []]);
    app('log')->forgetChannel($channel);
    app('log')->forgetChannel('single');
    $plain = LeakLogChannels::written($channel, $log);
    $withoutTime = fn (string $line): string => (string) preg_replace(['/^\[[^\]]+\]/', '/"ts":\d+/'], '', $line);

    expect($redacted)->toContain($message)
        ->and($withoutTime($redacted))->toBe($withoutTime($plain));
})->with(array_keys(LeakLogChannels::HANDLERS));

it('drops a text it cannot read instead of writing it', function (): void {
    $limit = ini_set('pcre.backtrack_limit', '1');
    $jit = ini_set('pcre.jit', '0');

    try {
        $text = app(RedactSecrets::class)->text('call +998 90 123-45-67 now');
    } finally {
        ini_set('pcre.backtrack_limit', (string) $limit);
        ini_set('pcre.jit', (string) $jit);
    }

    expect($text)->toBe('[redacted: unreadable text]');
});

it('keeps a broken UTF-8 text readable and still redacts it', function (): void {
    $line = LeakLogChannels::written('single', fn (LoggerInterface $log) => $log->warning("Marker one \xC3\x28 call +998 90 123-45-67"));

    expect($line)->toContain('Marker one', '[phone]')->not->toContain('123-45-67');
});
