<?php

namespace App\Console\Commands\Security;

use App\Services\Listings\AuthorKey;
use App\Services\Listings\CallLinkService;
use App\Services\Privacy\SubjectKey;
use App\Services\Sources\SourceRuleStore;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Client\TelegramBotIdentity;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Checks the secrets and the security switches of an environment (WP-70, SEC-REQ-034); the production track runs it
 * after every change of a server env file. It reads the configuration the application runs with, so a cached one is
 * checked as it is, and prints the names of rules and settings with a verdict, never a value or the length of one.
 *
 * | Rule              | Where                              | Passes when                                                 |
 * | ----------------- | ---------------------------------- | ----------------------------------------------------------- |
 * | `environment`     | everywhere                         | `APP_ENV` is one of the four known names                    |
 * | `app-key`         | everywhere                         | a `base64:` key of 32 bytes                                 |
 * | `required-secret` | servers                            | set, and as long as the code that reads it asks             |
 * | `bot-token`       | servers; elsewhere once it is set  | the shape of a Bot API token                                |
 * | `webhook-secret`  | servers; elsewhere once it is set  | `TelegramBotIdentity::SECRET_FORMAT`                        |
 * | `telescope-off`   | production                         | Telescope is off                                            |
 * | `debug-off`       | servers                            | `APP_DEBUG` is false: a `500` would show the exception      |
 * | `cors`            | servers                            | every origin is an explicit `https` one, never `*`          |
 * | `stubs-off`       | servers                            | `SOURCES_ALLOW_STUB` is false                               |
 * | `metrics`         | servers                            | a token of 32 bytes and at least one valid address          |
 * | `owner-cabinet`   | servers, with the cabinet on       | its secret, moderators, limits and test group are right     |
 * | `meta-ads`        | everywhere, with Meta ads on       | both keys are set; no test event code on production         |
 *
 * Servers are every environment but `local` and `testing`. They need `LEGACY_SERVICE_KEY` only when `legacy.fake` is off
 * and a reference or listing feature names `legacy` in this environment's default or a stored rule. An unreadable rule
 * also requires the key. The landing reads public files.
 *
 * Other secrets are skipped for services that do not use them, including Redis on the loopback, an unconfigured
 * language model, PostHog without a project, a mailer without a password (`log`, `sendmail`, a relay on the loopback),
 * local storage and Reverb when nothing broadcasts through it.
 */
#[Signature('security:check')]
#[Description('Check the secrets and the security switches of this environment (prints names only, never a value)')]
class SecurityCheck extends Command
{
    /** A Bot API token: the bot's id, a colon and the secret part (35 characters today, no documented length). */
    private const string BOT_TOKEN_FORMAT = '/^[1-9]\d{4,18}:[A-Za-z0-9_-]{30,}$/D';

    private const int METRICS_TOKEN_BYTES = 32;

    private const int SHOWN_POINT_SECRET_BYTES = 32;

    /** @var list<array{0: string, 1: string, 2: string|null}> rule, setting, problem (`null` = passed) */
    private array $results = [];

    public function handle(SourceRuleStore $rules): int
    {
        $this->results = [];
        $server = ! app()->environment(['local', 'testing']);
        $production = app()->isProduction();

        $this->add('environment', 'APP_ENV', app()->environment(['local', 'testing', 'staging', 'production']) ? null : 'not a known environment');
        $this->add('app-key', 'APP_KEY', self::encryptionKey('app.key'));

        if ($server) {
            $this->requiredSecrets($rules);
            $this->add('debug-off', 'APP_DEBUG', Config::get('app.debug') === false ? null : 'must be false on a server');
            $this->add('cors', 'CORS_ALLOWED_ORIGINS', self::origins());
            $this->add('stubs-off', 'SOURCES_ALLOW_STUB', Config::get('sources.allow_stub') === false ? null : 'must be false on a server');
            $this->add('metrics', 'METRICS_TOKEN', self::missingOrShort('metrics.token', self::METRICS_TOKEN_BYTES));
            $this->add('metrics', 'METRICS_ALLOWED_IPS', is_array($addresses = Config::get('metrics.allowed_ips')) && $addresses !== [] ? null : 'no valid address');
        }

        $this->telegram($server);

        if ($production) {
            $this->add('telescope-off', 'TELESCOPE_ENABLED', self::telescopeIsOff() ? null : 'must be false on production');
        }

        if ($server && Config::boolean('owner.enabled')) {
            $this->ownerCabinet($production);
        }

        if (Config::boolean('meta_ads.enabled')) {
            $this->metaAds($production);
        }

        return $this->report();
    }

    private function requiredSecrets(SourceRuleStore $rules): void
    {
        $rule = 'required-secret';
        $connection = Config::string('database.default');

        $this->add($rule, 'DB_PASSWORD', self::missingOrShort("database.connections.{$connection}.password"));

        if (! self::redisIsLocal()) {
            $this->add($rule, 'REDIS_PASSWORD', self::missingOrShort('database.redis.default.password'));
        }

        $this->add($rule, 'TELEGRAM_UPDATES_ENCRYPTION_KEY', self::encryptionKey('telegram.updates.encryption_key'));
        $this->add($rule, 'PHONE_HMAC_PEPPER', self::missingOrShort('telegram.phone_hmac_pepper', PhoneHmac::MIN_PEPPER_BYTES));
        $this->add($rule, 'ERASURE_SUBJECT_KEY', self::missingOrShort('erasure.subject_key', SubjectKey::MIN_BYTES));
        $this->add($rule, 'AUTHOR_KEY_SECRET', self::missingOrShort('contacts.author_key_secret', AuthorKey::MIN_SECRET_BYTES));
        $this->add($rule, 'CALL_LINK_SIGNING_KEY', self::missingOrShort('contacts.call_link_signing_key', CallLinkService::MIN_SECRET_BYTES));

        if (! Config::boolean('legacy.fake') && $rules->usesLegacyApi()) {
            $this->add($rule, 'LEGACY_SERVICE_KEY', self::missingOrShort('legacy.service_key'));
        }

        foreach (['AI_DEFAULT_PROVIDER' => 'ai.default', 'AI_TRANSCRIPTION_PROVIDER' => 'ai.default_for_transcription'] as $setting => $config) {
            $provider = Config::get($config);

            if (is_string($provider) && $provider !== '') {
                $this->add($rule, "the key of {$setting}", self::missingOrShort("ai.providers.{$provider}.key"));
            }
        }

        if (! self::blank('analytics.posthog.project_key')) {
            $this->add($rule, 'POSTHOG_PROJECT_ID', self::missingOrShort('analytics.posthog.project_id'));
            $this->add($rule, 'POSTHOG_PERSONAL_API_KEY', self::missingOrShort('analytics.posthog.personal_api_key'));
        }

        foreach ([...self::mailSecrets(), ...self::storageSecrets(), ...self::broadcastSecrets()] as $setting => $config) {
            $this->add($rule, $setting, self::missingOrShort($config));
        }
    }

    /**
     * The secrets of the default mailer, and of each mailer behind a `failover` or `roundrobin` one.
     *
     * @return array<string, string> the config key by setting
     */
    private static function mailSecrets(): array
    {
        $default = Config::get('mail.default');
        $mailers = [is_string($default) ? $default : ''];
        $secrets = [];

        if (in_array(Config::get("mail.mailers.{$mailers[0]}.transport"), ['failover', 'roundrobin'], true)) {
            $mailers = array_values(array_filter(Config::array("mail.mailers.{$mailers[0]}.mailers", []), is_string(...)));
        }

        foreach ($mailers as $mailer) {
            $secrets += match (Config::get("mail.mailers.{$mailer}.transport")) {
                'smtp' => self::smtpSecrets("mail.mailers.{$mailer}"),
                'ses', 'ses-v2' => ['AWS_ACCESS_KEY_ID' => 'services.ses.key', 'AWS_SECRET_ACCESS_KEY' => 'services.ses.secret'],
                'postmark' => ['POSTMARK_API_KEY' => 'services.postmark.key'],
                'resend' => ['RESEND_API_KEY' => 'services.resend.key'],
                default => [],
            };
        }

        return $secrets;
    }

    /** @return array<string, string> */
    private static function smtpSecrets(string $mailer): array
    {
        if (! self::blank("{$mailer}.url")) {
            // The address carries the user and the password (`MAIL_URL`).
            return [];
        }

        $local = self::isLoopback(Config::get("{$mailer}.host")) && self::blank("{$mailer}.username");

        return $local ? [] : ['MAIL_USERNAME' => "{$mailer}.username", 'MAIL_PASSWORD' => "{$mailer}.password"];
    }

    /**
     * The keys of the object storage once a disk of HOMI is an `s3` one; all of them share one pair.
     *
     * @return array<string, string> the config key by setting
     */
    private static function storageSecrets(): array
    {
        $disks = [Config::get('filesystems.default'), Config::get('erasure.ledger_disk'), ...array_values(Config::array('media.disks', []))];
        $disk = array_find($disks, static fn (mixed $disk): bool => is_string($disk) && Config::get("filesystems.disks.{$disk}.driver") === 's3');

        return is_string($disk)
            ? ['AWS_ACCESS_KEY_ID' => "filesystems.disks.{$disk}.key", 'AWS_SECRET_ACCESS_KEY' => "filesystems.disks.{$disk}.secret"]
            : [];
    }

    /** @return array<string, string> the config key by setting */
    private static function broadcastSecrets(): array
    {
        $connection = Config::get('broadcasting.default');

        return is_string($connection) && Config::get("broadcasting.connections.{$connection}.driver") === 'reverb'
            ? ['REVERB_APP_KEY' => "broadcasting.connections.{$connection}.key", 'REVERB_APP_SECRET' => "broadcasting.connections.{$connection}.secret"]
            : [];
    }

    private function telegram(bool $server): void
    {
        $tokens = ['TELEGRAM_BOT_TOKEN' => 'telegram.bot.token', 'TELEGRAM_SUPPORT_BOT_TOKEN' => 'telegram.support.token'];
        $secrets = [
            'TELEGRAM_WEBHOOK_SECRET' => 'telegram.webhook.secret',
            'TELEGRAM_WEBHOOK_SECRET_PREVIOUS' => 'telegram.webhook.secret_previous',
            'TELEGRAM_SUPPORT_WEBHOOK_SECRET' => 'telegram.support.webhook_secret',
            'TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS' => 'telegram.support.webhook_secret_previous',
        ];

        foreach ($tokens as $setting => $config) {
            if (! self::blank($config) || ($server && $setting === 'TELEGRAM_BOT_TOKEN')) {
                $this->add('bot-token', $setting, self::shaped($config, self::BOT_TOKEN_FORMAT, 'not the shape of a bot token'));
            }
        }

        foreach ($secrets as $setting => $config) {
            if (! self::blank($config) || ($server && $setting === 'TELEGRAM_WEBHOOK_SECRET')) {
                $this->add('webhook-secret', $setting, self::shaped($config, TelegramBotIdentity::SECRET_FORMAT, 'not 32 to 256 characters of A-Z a-z 0-9 _ -'));
            }
        }
    }

    /** The switch-on list of the cabinet (WP-89); `AUTHOR_KEY_SECRET` is a required secret of every server already. */
    private function ownerCabinet(bool $production): void
    {
        $rule = 'owner-cabinet';

        $this->add($rule, 'SHOWN_POINT_SECRET', self::missingOrShort('owner.shown_point.secret', self::SHOWN_POINT_SECRET_BYTES));
        $this->add($rule, 'OWNER_MODERATOR_IDS', Config::array('owner.moderator_ids') !== [] ? null : 'missing');
        $this->add($rule, 'TELESCOPE_ENABLED', self::telescopeIsOff() || self::telescopeDropsCabinet() ? null : 'on without the filter of the owner cabinet');

        $allowed = Config::array('owner.allowed_ids');

        if ($production) {
            $this->add($rule, 'CONTACT_SOFT_LIMIT', Config::get('contacts.soft_limit') !== null ? null : 'missing or not a whole number');
            $this->add($rule, 'CONTACT_HARD_LIMIT', Config::get('contacts.hard_limit') !== null ? null : 'missing or not a whole number');
            $this->add($rule, 'OWNER_CABINET_ALLOWED_IDS', $allowed === [] ? null : 'must be blank on production');

            return;
        }

        $this->add($rule, 'OWNER_CABINET_ALLOWED_IDS', match ($allowed) {
            [] => 'missing',
            [0] => 'holds no user id',
            default => null,
        });
    }

    private function metaAds(bool $production): void
    {
        $this->add('meta-ads', 'META_PIXEL_ID', self::missingOrShort('meta_ads.pixel_id'));
        $this->add('meta-ads', 'META_CAPI_ACCESS_TOKEN', self::missingOrShort('meta_ads.access_token'));

        if ($production) {
            $this->add('meta-ads', 'META_TEST_EVENT_CODE', self::blank('meta_ads.test_event_code') ? null : 'must be blank on production');
        }
    }

    private function add(string $rule, string $setting, ?string $problem): void
    {
        $this->results[] = [$rule, $setting, $problem];
    }

    private function report(): int
    {
        $failed = count(array_filter($this->results, static fn (array $result): bool => $result[2] !== null));

        $this->table(['Rule', 'Setting', 'Result'], array_map(
            static fn (array $result): array => [$result[0], $result[1], $result[2] === null ? 'ok' : 'FAIL: '.$result[2]],
            $this->results,
        ));

        if ($failed > 0) {
            $this->components->error("{$failed} of ".count($this->results).' checks failed.');

            return self::FAILURE;
        }

        $this->components->info('All '.count($this->results).' checks passed.');

        return self::SUCCESS;
    }

    private static function blank(string $config): bool
    {
        $value = Config::get($config);

        return ! is_scalar($value) || trim((string) $value) === '';
    }

    /** The problem of a value that must be set and hold at least `$bytes`. */
    private static function missingOrShort(string $config, int $bytes = 1): ?string
    {
        $value = Config::get($config);

        return match (true) {
            self::blank($config) || ! is_scalar($value) => 'missing',
            strlen((string) $value) < $bytes => "shorter than {$bytes} bytes",
            default => null,
        };
    }

    private static function shaped(string $config, string $format, string $problem): ?string
    {
        $value = Config::get($config);

        return match (true) {
            self::blank($config) || ! is_string($value) => 'missing',
            preg_match($format, $value) !== 1 => $problem,
            default => null,
        };
    }

    /** The problem of an AES-256 key in Laravel's `base64:` form. */
    private static function encryptionKey(string $config): ?string
    {
        $value = Config::get($config);

        if (self::blank($config) || ! is_string($value)) {
            return 'missing';
        }

        $key = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : false;

        return $key !== false && strlen($key) === 32 ? null : 'not "base64:" and 32 bytes';
    }

    /** The problem of the origins that may read the API's answers in a browser: each is a scheme and a host, no more. */
    private static function origins(): ?string
    {
        $origins = Config::array('cors.allowed_origins');

        return match (true) {
            $origins === [] => 'missing',
            Config::array('cors.allowed_origins_patterns') !== [] => 'patterns are not allowed',
            array_all($origins, static fn (mixed $origin): bool => is_string($origin) && preg_match('~^https://[a-z0-9.-]+$~D', $origin) === 1) => null,
            default => 'not a list of https origins',
        };
    }

    /** Whether Redis is on this host, where it may have no password: the loopback or a socket, and no address in a URL. */
    private static function redisIsLocal(): bool
    {
        $host = Config::get('database.redis.default.host');

        return self::blank('database.redis.default.url') && is_string($host) && (self::isLoopback($host) || str_starts_with($host, '/'));
    }

    private static function isLoopback(mixed $host): bool
    {
        return is_string($host) && in_array(strtolower($host), ['127.0.0.1', '::1', 'localhost'], true);
    }

    /** Read as Telescope reads it: any text but a blank one or `0` is on, `off` too. */
    private static function telescopeIsOff(): bool
    {
        return ! Config::get('telescope.enabled');
    }

    /** Whether the registered filters drop a failed request of the owner cabinet, which Telescope would keep otherwise. */
    private static function telescopeDropsCabinet(): bool
    {
        $entry = IncomingEntry::make(['uri' => '/api/v1/owner/listings', 'response_status' => 500])->type(EntryType::REQUEST);

        return array_any(Telescope::$filterUsing, static fn (Closure $keeps): bool => ! $keeps($entry));
    }
}
