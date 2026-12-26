<?php

use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Laravel\Telescope\Telescope;
use Tests\Support\LeakServerConfig;

/*
 * WP-70, "Tests" row 7 and SEC-REQ-034: `security:check` passes on a complete configuration, fails on each broken rule
 * alone and names its setting, and prints neither a value nor the length of one. Pennant stays on the test connection
 * while `LeakServerConfig` makes the synthetic connection the default for the password check.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['pennant.stores.database.connection' => config('database.default')]);
});

it('exits 0 on a complete production configuration and lists every rule', function (): void {
    ['exit' => $exit, 'output' => $output, 'failed' => $failed] = LeakServerConfig::check(LeakServerConfig::production());

    expect($failed)->toBe([])
        ->and($exit)->toBe(0)
        ->and($output)->toMatch('/All \d+ checks passed\./')
        ->toContain('environment', 'app-key', 'required-secret', 'stubs-off', 'metrics', 'bot-token', 'webhook-secret', 'telescope-off', 'owner-cabinet', 'meta-ads');
});

it('fails on one broken rule alone and names its setting', function (array $broken, string $failure, string $environment = 'production'): void {
    Feature::globally()->activate('source.reference', ['everyone' => 'legacy']);
    $config = [...LeakServerConfig::production(), ...$broken];

    ['exit' => $exit, 'output' => $output, 'failed' => $failed] = LeakServerConfig::check($config, $environment);

    expect($failed)->toBe([$failure])
        ->and($exit)->toBe(1)
        ->and($output)->toMatch('/\b1 of \d+ checks failed\./');
})->with([
    'an unknown environment' => [['owner.allowed_ids' => [700100500]], 'environment APP_ENV: not a known environment', 'prod'],
    'no application key' => [['app.key' => ''], 'app-key APP_KEY: missing'],
    'an application key without its prefix' => [['app.key' => str_repeat('a', 32)], 'app-key APP_KEY: not "base64:" and 32 bytes'],
    'an application key of 16 bytes' => [['app.key' => 'base64:'.base64_encode(str_repeat('a', 16))], 'app-key APP_KEY: not "base64:" and 32 bytes'],
    'no database password' => [['database.connections.checked.password' => ''], 'required-secret DB_PASSWORD: missing'],
    'no password of a Redis on another host' => [['database.redis.default.password' => null], 'required-secret REDIS_PASSWORD: missing'],
    'no password of a Redis behind a URL' => [['database.redis.default.password' => null, 'database.redis.default.host' => '127.0.0.1', 'database.redis.default.url' => 'redis://redis.server.test'], 'required-secret REDIS_PASSWORD: missing'],
    'no ledger key' => [['telegram.updates.encryption_key' => ''], 'required-secret TELEGRAM_UPDATES_ENCRYPTION_KEY: missing'],
    'a short pepper' => [['telegram.phone_hmac_pepper' => str_repeat('p', 31)], 'required-secret PHONE_HMAC_PEPPER: shorter than 32 bytes'],
    'no erasure key' => [['erasure.subject_key' => ' '], 'required-secret ERASURE_SUBJECT_KEY: missing'],
    'a short author key' => [['contacts.author_key_secret' => str_repeat('k', 31)], 'required-secret AUTHOR_KEY_SECRET: shorter than 32 bytes'],
    'a short call link key' => [['contacts.call_link_signing_key' => str_repeat('c', 31)], 'required-secret CALL_LINK_SIGNING_KEY: shorter than 32 bytes'],
    'no legacy key while legacy answers' => [['legacy.service_key' => ''], 'required-secret LEGACY_SERVICE_KEY: missing'],
    'no key of the text model' => [['ai.providers.openai.key' => null], 'required-secret the key of AI_DEFAULT_PROVIDER: missing'],
    'no key of the voice model' => [['ai.providers.groq.key' => null], 'required-secret the key of AI_TRANSCRIPTION_PROVIDER: missing'],
    'PostHog without its project id' => [['analytics.posthog.project_id' => null], 'required-secret POSTHOG_PROJECT_ID: missing'],
    'PostHog without its personal key' => [['analytics.posthog.personal_api_key' => ''], 'required-secret POSTHOG_PERSONAL_API_KEY: missing'],
    'no mail user' => [['mail.mailers.smtp.username' => null], 'required-secret MAIL_USERNAME: missing'],
    'no mail password' => [['mail.mailers.smtp.password' => ''], 'required-secret MAIL_PASSWORD: missing'],
    'a mail relay on the loopback with a user and no password' => [['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.password' => null], 'required-secret MAIL_PASSWORD: missing'],
    'no key of the second mailer behind a failover' => [['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['smtp', 'postmark'], 'services.postmark.key' => null], 'required-secret POSTMARK_API_KEY: missing'],
    'no key of Resend' => [['mail.default' => 'resend', 'services.resend.key' => null], 'required-secret RESEND_API_KEY: missing'],
    'no secret of SES' => [['mail.default' => 'ses', 'erasure.ledger_disk' => 'local', 'services.ses.key' => 'synthetic', 'services.ses.secret' => null], 'required-secret AWS_SECRET_ACCESS_KEY: missing'],
    'no storage key of the erasure ledger' => [['filesystems.disks.s3_private.key' => null], 'required-secret AWS_ACCESS_KEY_ID: missing'],
    'no storage secret of the media' => [['erasure.ledger_disk' => 'local', 'media.disks.public' => 's3_public', 'filesystems.disks.s3_public.key' => 'synthetic', 'filesystems.disks.s3_public.secret' => null], 'required-secret AWS_SECRET_ACCESS_KEY: missing'],
    'no Reverb key' => [['broadcasting.connections.reverb.key' => null], 'required-secret REVERB_APP_KEY: missing'],
    'no Reverb secret' => [['broadcasting.connections.reverb.secret' => ''], 'required-secret REVERB_APP_SECRET: missing'],
    'debug mode on' => [['app.debug' => true], 'debug-off APP_DEBUG: must be false on a server'],
    'debug mode on staging' => [['app.debug' => true, 'owner.allowed_ids' => [700100500]], 'debug-off APP_DEBUG: must be false on a server', 'staging'],
    'no origin' => [['cors.allowed_origins' => []], 'cors CORS_ALLOWED_ORIGINS: missing'],
    'every origin' => [['cors.allowed_origins' => ['*']], 'cors CORS_ALLOWED_ORIGINS: not a list of https origins'],
    'a wildcard next to an origin' => [['cors.allowed_origins' => ['https://homi.uz', 'https://*.homi.uz']], 'cors CORS_ALLOWED_ORIGINS: not a list of https origins'],
    'an origin over http' => [['cors.allowed_origins' => ['http://homi.uz']], 'cors CORS_ALLOWED_ORIGINS: not a list of https origins'],
    'an origin with a path' => [['cors.allowed_origins' => ['https://homi.uz/']], 'cors CORS_ALLOWED_ORIGINS: not a list of https origins'],
    'a pattern of origins' => [['cors.allowed_origins_patterns' => ['~homi~']], 'cors CORS_ALLOWED_ORIGINS: patterns are not allowed'],
    'stubs allowed' => [['sources.allow_stub' => true], 'stubs-off SOURCES_ALLOW_STUB: must be false on a server'],
    'no metrics token' => [['metrics.token' => ''], 'metrics METRICS_TOKEN: missing'],
    'a short metrics token' => [['metrics.token' => str_repeat('m', 31)], 'metrics METRICS_TOKEN: shorter than 32 bytes'],
    'no address of the scraper' => [['metrics.allowed_ips' => []], 'metrics METRICS_ALLOWED_IPS: no valid address'],
    'no bot token' => [['telegram.bot.token' => ''], 'bot-token TELEGRAM_BOT_TOKEN: missing'],
    'a bot token without the bot id' => [['telegram.bot.token' => str_repeat('b', 45)], 'bot-token TELEGRAM_BOT_TOKEN: not the shape of a bot token'],
    'a bot token with a line break' => [['telegram.bot.token' => '700100200:'.str_repeat('b', 35)."\n"], 'bot-token TELEGRAM_BOT_TOKEN: not the shape of a bot token'],
    'a support bot token of another shape' => [['telegram.support.token' => '700100300-'.str_repeat('b', 35)], 'bot-token TELEGRAM_SUPPORT_BOT_TOKEN: not the shape of a bot token'],
    'no webhook secret' => [['telegram.webhook.secret' => ''], 'webhook-secret TELEGRAM_WEBHOOK_SECRET: missing'],
    'a webhook secret with a character Telegram refuses' => [['telegram.webhook.secret' => str_repeat('w', 40).'!'], 'webhook-secret TELEGRAM_WEBHOOK_SECRET: not 32 to 256 characters of A-Z a-z 0-9 _ -'],
    'a short previous webhook secret' => [['telegram.webhook.secret_previous' => str_repeat('w', 31)], 'webhook-secret TELEGRAM_WEBHOOK_SECRET_PREVIOUS: not 32 to 256 characters of A-Z a-z 0-9 _ -'],
    'a short support secret' => [['telegram.support.webhook_secret' => str_repeat('w', 31)], 'webhook-secret TELEGRAM_SUPPORT_WEBHOOK_SECRET: not 32 to 256 characters of A-Z a-z 0-9 _ -'],
    'a long previous support secret' => [['telegram.support.webhook_secret_previous' => str_repeat('w', 257)], 'webhook-secret TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS: not 32 to 256 characters of A-Z a-z 0-9 _ -'],
    'Telescope on, the cabinet off' => [['telescope.enabled' => true, 'owner.enabled' => false], 'telescope-off TELESCOPE_ENABLED: must be false on production'],
    'Telescope on by a text that means off elsewhere' => [['telescope.enabled' => 'off'], 'telescope-off TELESCOPE_ENABLED: must be false on production'],
    'no secret of the shown point' => [['owner.shown_point.secret' => ''], 'owner-cabinet SHOWN_POINT_SECRET: missing'],
    'a short secret of the shown point' => [['owner.shown_point.secret' => str_repeat('s', 31)], 'owner-cabinet SHOWN_POINT_SECRET: shorter than 32 bytes'],
    'no moderator' => [['owner.moderator_ids' => []], 'owner-cabinet OWNER_MODERATOR_IDS: missing'],
    'no soft limit of contacts' => [['contacts.soft_limit' => null], 'owner-cabinet CONTACT_SOFT_LIMIT: missing or not a whole number'],
    'no hard limit of contacts' => [['contacts.hard_limit' => null], 'owner-cabinet CONTACT_HARD_LIMIT: missing or not a whole number'],
    'a test group on production' => [['owner.allowed_ids' => [700100500]], 'owner-cabinet OWNER_CABINET_ALLOWED_IDS: must be blank on production'],
    'no test group on staging' => [[], 'owner-cabinet OWNER_CABINET_ALLOWED_IDS: missing', 'staging'],
    'a test group without a user id on staging' => [['owner.allowed_ids' => [0]], 'owner-cabinet OWNER_CABINET_ALLOWED_IDS: holds no user id', 'staging'],
    'no Meta pixel' => [['meta_ads.pixel_id' => null], 'meta-ads META_PIXEL_ID: missing'],
    'no Meta token' => [['meta_ads.access_token' => null], 'meta-ads META_CAPI_ACCESS_TOKEN: missing'],
    'a Meta test code on production' => [['meta_ads.test_event_code' => 'TEST'.str_repeat('7', 5)], 'meta-ads META_TEST_EVENT_CODE: must be blank on production'],
]);

it('needs no legacy key for public landing files or a default of another environment', function (): void {
    Http::fake();
    $features = config('sources.features');
    $features['source.cities']['default'] = ['production' => 'native', '*' => 'legacy'];
    Feature::globally()->activate('source.landing.live', ['everyone' => 'legacy']);

    $result = LeakServerConfig::check([...LeakServerConfig::production(), 'sources.features' => $features, 'legacy.service_key' => '']);

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->not->toContain('LEGACY_SERVICE_KEY');
    Http::assertNothingSent();
});

it('requires the legacy key for the server default even when a rule overrides it', function (): void {
    $features = config('sources.features');
    $features['source.cities']['default'] = ['production' => 'legacy', '*' => 'native'];
    Feature::globally()->activate('source.cities', ['everyone' => 'native']);

    $result = LeakServerConfig::check([...LeakServerConfig::production(), 'sources.features' => $features, 'legacy.service_key' => '']);

    expect($result['failed'])->toBe(['required-secret LEGACY_SERVICE_KEY: missing']);
});

it('requires the legacy key when a listing rule names legacy or cannot be read', function (array|string $rule): void {
    Feature::globally()->activate('source.listings.map', $rule);

    $result = LeakServerConfig::check([...LeakServerConfig::production(), 'legacy.service_key' => '']);

    expect($result['exit'])->toBe(1)
        ->and($result['failed'])->toBe(['required-secret LEGACY_SERVICE_KEY: missing']);
})->with([
    'one user' => [['users' => [42 => 'legacy']]],
    'a share even at zero percent' => [['share' => ['driver' => 'legacy', 'percent' => 0]]],
    'a malformed rule' => ['native'],
]);

it('takes a staging Telescope with the filter of the cabinet and refuses one without it', function (): void {
    $config = [...LeakServerConfig::production(), 'telescope.enabled' => true, 'telescope.record_all' => true, 'owner.allowed_ids' => [700100500]];

    expect(LeakServerConfig::check($config, 'staging')['failed'])->toBe([]);

    Telescope::$filterUsing = [];

    expect(LeakServerConfig::check($config, 'staging')['failed'])->toBe(['owner-cabinet TELESCOPE_ENABLED: on without the filter of the owner cabinet']);
});

it('prints no configured value and no length of one, whether the checks pass or fail', function (array $broken): void {
    Feature::globally()->activate('source.reference', ['everyone' => 'legacy']);
    $config = [...LeakServerConfig::production(), ...$broken];

    ['output' => $output] = LeakServerConfig::check($config);
    $values = LeakServerConfig::values($config);

    expect(count($values))->toBeGreaterThan(20);

    foreach ($values as $value) {
        expect(str_contains($output, $value))->toBeFalse('The output holds a configured value.');

        foreach (array_filter([$value, ...explode(':', $value)], fn (string $part): bool => strlen($part) >= 8) as $part) {
            expect(str_contains($output, substr($part, 0, 8)))->toBeFalse('The output holds the start of a configured value.');
        }

        if (strlen($value) > 40) {
            expect($output)->not->toMatch('/(?<!\d)'.strlen($value).'(?!\d)/');
        }
    }
})->with([
    'every check passes' => [[]],
    'every shaped value is wrong' => [[
        'app.key' => 'plain-'.str_repeat('a', 46),
        'telegram.updates.encryption_key' => 'plain-'.str_repeat('u', 48),
        'telegram.bot.token' => 'plain-'.str_repeat('b', 52),
        'telegram.support.token' => 'plain-'.str_repeat('s', 54),
        'telegram.webhook.secret' => 'plain!'.str_repeat('w', 56),
        'telegram.webhook.secret_previous' => 'plain!'.str_repeat('v', 63),
        'telegram.support.webhook_secret' => 'plain!'.str_repeat('x', 60),
        'telegram.support.webhook_secret_previous' => 'plain!'.str_repeat('y', 62),
        'metrics.token' => 'short-metrics-token',
        'telegram.phone_hmac_pepper' => 'short-pepper-value',
        'erasure.subject_key' => 'short-subject-value',
        'contacts.author_key_secret' => 'short-author-value',
        'contacts.call_link_signing_key' => 'short-call-value',
        'owner.shown_point.secret' => 'short-point-value',
        'owner.allowed_ids' => [700100500],
        'meta_ads.test_event_code' => 'TEST'.str_repeat('7', 5),
    ]],
]);

it('asks for less in local: a key, and the shape of a token that is set', function (): void {
    $blank = array_fill_keys(array_keys(LeakServerConfig::production()), null);
    $local = [
        ...$blank,
        'app.key' => LeakServerConfig::production()['app.key'],
        'sources.allow_stub' => true,
        'telescope.enabled' => true,
        'owner.enabled' => true,
        'owner.moderator_ids' => [],
        'owner.allowed_ids' => [],
        'meta_ads.enabled' => false,
        'metrics.allowed_ips' => [],
        'legacy.fake' => true,
    ];

    ['exit' => $exit, 'output' => $output] = LeakServerConfig::check($local, 'local');

    expect($exit)->toBe(0)
        ->and($output)->toContain('All 2 checks passed.')
        ->and(LeakServerConfig::check([...$local, 'telegram.bot.token' => 'not-a-token'], 'local')['failed'])->toBe(['bot-token TELEGRAM_BOT_TOKEN: not the shape of a bot token'])
        ->and(LeakServerConfig::check([...$local, 'app.key' => null], 'local')['failed'])->toBe(['app-key APP_KEY: missing']);
});

it('does not ask for a secret of a service that is not in use', function (array $unused, string $setting): void {
    Feature::globally()->activate('source.reference', ['everyone' => 'legacy']);
    ['exit' => $exit, 'output' => $output] = LeakServerConfig::check([...LeakServerConfig::production(), ...$unused]);

    expect($exit)->toBe(0)
        ->and($output)->not->toContain($setting);
})->with([
    'a Redis on the loopback' => [['database.redis.default.host' => '127.0.0.1', 'database.redis.default.password' => null], 'REDIS_PASSWORD'],
    'a Redis on a socket' => [['database.redis.default.host' => '/run/redis.sock', 'database.redis.default.password' => null], 'REDIS_PASSWORD'],
    'the fixtures of legacy' => [['legacy.fake' => true, 'legacy.service_key' => ''], 'LEGACY_SERVICE_KEY'],
    'no text model' => [['ai.default' => null], 'AI_DEFAULT_PROVIDER'],
    'no PostHog project' => [['analytics.posthog.project_key' => null, 'analytics.posthog.project_id' => null, 'analytics.posthog.personal_api_key' => null], 'POSTHOG'],
    'the cabinet off' => [['owner.enabled' => false, 'owner.shown_point.secret' => ''], 'SHOWN_POINT_SECRET'],
    'Meta ads off' => [['meta_ads.enabled' => false, 'meta_ads.access_token' => null], 'META_CAPI_ACCESS_TOKEN'],
    'a mailer without a secret' => [['mail.default' => 'log', 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null], 'MAIL_'],
    'a mail relay on the loopback without a user' => [['mail.mailers.smtp.host' => 'localhost', 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null], 'MAIL_'],
    'a mail address that carries the credentials' => [['mail.mailers.smtp.url' => 'smtp://relay.server.test', 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null], 'MAIL_'],
    'every disk local' => [['erasure.ledger_disk' => 'local', 'filesystems.disks.s3_private.key' => null, 'filesystems.disks.s3_private.secret' => null], 'AWS_'],
    'nothing broadcast' => [['broadcasting.default' => 'null', 'broadcasting.connections.reverb.key' => null, 'broadcasting.connections.reverb.secret' => null], 'REVERB_'],
    'no support bot' => [['telegram.support.token' => null, 'telegram.support.webhook_secret' => null, 'telegram.support.webhook_secret_previous' => null], 'TELEGRAM_SUPPORT'],
]);
