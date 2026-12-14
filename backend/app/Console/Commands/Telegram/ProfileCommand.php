<?php

namespace App\Console\Commands\Telegram;

use App\Enums\Telegram\TelegramBotKey;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Client\TelegramException;
use App\Telegram\Profile\BotProfileSync;
use App\Telegram\Profile\ProfileChange;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class ProfileCommand extends Command
{
    protected $signature = 'telegram:profile {operation : dump, diff or sync} {--bot=main : main or support} {--approved : Approve writes outside local and testing} {--by= : Operator approving the sync}';

    protected $description = 'Dump, compare or sync the Telegram bot profile';

    public function handle(TelegramBot $bot, BotProfileSync $profiles): int
    {
        $operation = $this->argument('operation');

        if (! in_array($operation, ['dump', 'diff', 'sync'], true)) {
            $this->error('Choose dump, diff or sync.');

            return self::INVALID;
        }

        $key = TelegramBotKey::tryFromMixed($this->option('bot'));

        if ($key === null) {
            $this->error('Choose --bot=main or --bot=support.');

            return self::INVALID;
        }

        $local = app()->environment('local', 'testing');
        $by = $this->option('by');
        $by = is_string($by) && trim($by) !== '' ? trim($by) : null;

        if ($by !== null && preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $by) !== 1) {
            $this->error('--by takes a short operator handle: letters, digits and . _ @ -, at most 64.');

            return self::INVALID;
        }

        if ($operation === 'sync' && ! $local && (! $this->option('approved') || ! Config::boolean('telegram.profile_sync_allowed'))) {
            $this->error('Sync requires --approved and TELEGRAM_PROFILE_SYNC_ALLOWED=true in this environment.');

            return self::FAILURE;
        }

        if ($operation === 'sync' && ! $local && $by === null) {
            $this->error('Sync requires --by=<who> in this environment.');

            return self::FAILURE;
        }

        try {
            if ($key === TelegramBotKey::Support) {
                $bot = new TelegramBot(TelegramBot::fromConfig($key)->client()->forSupportProfile());
                $profiles = new BotProfileSync($bot, app(BotCommandList::class));
            }

            $desired = $operation === 'dump' ? null : $profiles->desired();
            $desired?->validate();

            $support = Config::get('telegram.support.username');
            if ($key === TelegramBotKey::Main && $desired !== null && (! is_string($support) || trim($support) === '')) {
                $message = 'Set TELEGRAM_SUPPORT_USERNAME before comparing or syncing the profile.';
                if (! $local) {
                    $this->error($message);

                    return self::FAILURE;
                }

                $this->warn($message);
            }

            $me = $bot->getMe();
            $username = $me['username'] ?? null;

            if (! is_string($username) || preg_match('/^[A-Za-z0-9_]{1,32}$/D', $username) !== 1) {
                throw new InvalidArgumentException('Telegram did not return a valid bot username.');
            }

            if ($desired === null) {
                return $this->dump($username, $profiles->current($me)->toArray(), $key);
            }

            if ($operation === 'sync' && $local && self::protectedUsername($username)) {
                $this->error('This bot username is protected in this environment.');

                return self::FAILURE;
            }

            $changes = $profiles->diff($desired, $me);

            foreach ($changes as $change) {
                $this->line($change->label());
            }

            if ($changes === []) {
                $this->info('No changes.');
            }

            if ($operation === 'diff') {
                $this->manualChecklist($key);

                return $changes === [] ? self::SUCCESS : self::FAILURE;
            }

            $applied = [];
            $complete = false;
            try {
                $profiles->apply($changes, static function (ProfileChange $change) use (&$applied): void {
                    $applied[] = $change->label();
                });
                $complete = true;
            } finally {
                if (! $complete && $applied === []) {
                    Log::warning('telegram.profile.sync_failed', [
                        'username' => $username,
                        'by' => $by,
                        'environment' => app()->environment(),
                        'failed' => $changes === [] ? null : $changes[0]->label(),
                    ]);
                }

                if ($complete || $applied !== []) {
                    Log::info('telegram.profile.synced', [
                        'username' => $username,
                        'by' => $by,
                        'environment' => app()->environment(),
                        'settings' => $applied,
                        'partial' => ! $complete,
                    ]);
                }
            }

            return self::SUCCESS;
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());
        } catch (TelegramException $error) {
            $this->error('Telegram profile request failed ('.$error->metricResult().').');
        }

        return self::FAILURE;
    }

    private static function protectedUsername(string $username): bool
    {
        foreach (Config::array('telegram.profile_protected_usernames') as $protected) {
            if (is_string($protected) && strcasecmp(ltrim(trim($protected), '@'), $username) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $profile */
    private function dump(string $username, array $profile, TelegramBotKey $key): int
    {
        $name = 'telegram-profile-'.$username.'-'.now()->toDateString().'.json';
        $token = Config::string(TelegramBotIdentity::for($key)->tokenKey());

        try {
            $json = json_encode($profile, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (File::put(storage_path('app/'.$name), str_replace($token, '[redacted]', $json).PHP_EOL, true) === false) {
                throw new InvalidArgumentException('Could not write the profile dump.');
            }
        } catch (Throwable) {
            $this->error('Could not write the profile dump.');

            return self::FAILURE;
        }

        $this->info('Wrote storage/app/'.$name);

        return self::SUCCESS;
    }

    private function manualChecklist(TelegramBotKey $key): void
    {
        $this->line('Manual profile checklist');
        $this->line('• Avatar and description picture · use the approved HOMI assets in BotFather.');
        if ($key === TelegramBotKey::Main) {
            $this->line('• Main Mini App · use the Mini App address for this environment.');
        }
        $this->line('• Privacy policy · link the HOMI landing privacy page.');
        $this->line($key === TelegramBotKey::Support
            ? '• Username · verify it with telegram:support status before publishing the support link.'
            : '• Username · verify it matches TELEGRAM_BOT_USERNAME and GET /api/v1/reference.');
    }
}
