<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;

/**
 * A complete configuration of a server for `security:check` (WP-70), every value synthetic and built at run time. Each
 * value has a length of its own that no message of the command names, so a printed length is found too; the number of
 * its checks (41 on this configuration) is printed, so no value may be that long. The default connection stays the one
 * of the suite (SQLite): the command only reads the password entry of whatever it is.
 */
final class LeakServerConfig
{
    /**
     * The configuration of production with everything switched on; every value the command reads is in it.
     *
     * @return array<string, mixed>
     */
    public static function production(): array
    {
        return [
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'app.debug' => false,
            'cors.allowed_origins' => ['https://homi.uz', 'https://app.homi.uz'],
            'cors.allowed_origins_patterns' => [],
            'database.default' => 'checked',
            'database.connections.checked.password' => self::value('db', 45),
            'database.redis.default.host' => 'redis.server.test',
            'database.redis.default.url' => null,
            'database.redis.default.password' => self::value('redis', 43),
            'telegram.updates.encryption_key' => 'base64:'.base64_encode(str_repeat('u', 32)),
            'telegram.phone_hmac_pepper' => self::value('pepper', 47),
            'erasure.subject_key' => self::value('subject', 53),
            'contacts.author_key_secret' => self::value('author', 59),
            'contacts.call_link_signing_key' => self::value('call', 61),
            'contacts.soft_limit' => 20,
            'contacts.hard_limit' => 50,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => 'smtp.server.test',
            'mail.mailers.smtp.username' => self::value('mailuser', 137),
            'mail.mailers.smtp.password' => self::value('mailpass', 139),
            // The one role on object storage here: a test of the storage keys can switch it off alone.
            'erasure.ledger_disk' => 's3_private',
            'filesystems.disks.s3_private.key' => self::value('objectkey', 149),
            'filesystems.disks.s3_private.secret' => self::value('objectsecret', 151),
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => self::value('socketkey', 157),
            'broadcasting.connections.reverb.secret' => self::value('socketsecret', 163),
            'legacy.fake' => false,
            'legacy.service_key' => self::value('legacy', 67),
            'ai.default' => 'openai',
            'ai.default_for_transcription' => 'groq',
            'ai.providers.openai.key' => self::value('text', 71),
            'ai.providers.groq.key' => self::value('voice', 73),
            'analytics.posthog.project_key' => self::value('project', 79),
            'analytics.posthog.project_id' => str_repeat('9', 11),
            'analytics.posthog.personal_api_key' => self::value('personal', 83),
            'sources.allow_stub' => false,
            'metrics.token' => self::value('metrics', 89),
            'metrics.allowed_ips' => ['192.0.2.10'],
            'telegram.bot.token' => '700100200'.':'.self::value('bot', 87),
            'telegram.webhook.secret' => self::value('hook', 101),
            'telegram.webhook.secret_previous' => self::value('hookprev', 103),
            'telegram.support.token' => '700100300'.':'.self::value('support', 97),
            'telegram.support.webhook_secret' => self::value('shook', 109),
            'telegram.support.webhook_secret_previous' => self::value('shookprev', 113),
            'telescope.enabled' => false,
            'owner.enabled' => true,
            'owner.shown_point.secret' => self::value('point', 127),
            'owner.moderator_ids' => [700100400],
            'owner.allowed_ids' => [],
            'meta_ads.enabled' => true,
            'meta_ads.pixel_id' => str_repeat('8', 17),
            'meta_ads.access_token' => self::value('meta', 131),
            'meta_ads.test_event_code' => null,
        ];
    }

    /**
     * Runs the command as `$environment` with the configuration and gives the exit code, the output and the failed rows
     * as `rule setting: problem`. The default connection is given back after it: the test's own transaction ends on it.
     *
     * @param  array<string, mixed>  $config
     * @return array{exit: int, output: string, failed: list<string>}
     */
    public static function check(array $config, string $environment = 'production'): array
    {
        $connection = config('database.default');
        config($config);
        app()->instance('env', $environment);

        try {
            $exit = Artisan::call('security:check');
        } finally {
            config(['database.default' => $connection]);
        }

        $output = Artisan::output();
        preg_match_all('/^\|\s*(\S+)\s*\|\s*(.+?)\s*\|\s*FAIL: (.+?)\s*\|$/m', $output, $rows, PREG_SET_ORDER);

        return ['exit' => $exit, 'output' => $output, 'failed' => array_map(fn (array $row): string => "{$row[1]} {$row[2]}: {$row[3]}", $rows)];
    }

    /**
     * The secrets and ids of a configuration as texts: every text and number but switches, names of drivers and hosts,
     * and the two limits.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function values(array $config): array
    {
        $named = ['database.default', 'database.redis.default.host', 'ai.default', 'ai.default_for_transcription', 'mail.default', 'mail.mailers.smtp.host', 'erasure.ledger_disk', 'broadcasting.default', 'contacts.soft_limit', 'contacts.hard_limit'];
        $values = [];

        array_walk_recursive($config, function (mixed $value, int|string $key) use (&$values, $named): void {
            if ((is_string($value) || is_int($value)) && ! in_array($key, $named, true)) {
                $values[] = (string) $value;
            }
        });

        return $values;
    }

    /** A value of the length that starts with its label. */
    private static function value(string $label, int $length): string
    {
        return substr(str_repeat($label.'-', $length), 0, $length - 1).'z';
    }
}
