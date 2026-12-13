<?php

namespace App\Console\Commands\Telegram;

use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Profile\BotProfileSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Throwable;

class ProfileCommand extends Command
{
    protected $signature = 'telegram:profile {operation : dump, diff or sync} {--approved : Approve writes in staging or production}';

    protected $description = 'Dump, compare or sync the Telegram bot profile';

    public function handle(TelegramBot $bot, BotProfileSync $profiles): int
    {
        $operation = $this->argument('operation');

        if (! in_array($operation, ['dump', 'diff', 'sync'], true)) {
            $this->error('Choose dump, diff or sync.');

            return self::INVALID;
        }

        $protectedEnvironment = app()->environment('staging', 'production');

        if ($operation === 'sync' && $protectedEnvironment && (! $this->option('approved') || ! Config::boolean('telegram.profile_sync_allowed'))) {
            $this->error('Sync requires --approved and TELEGRAM_PROFILE_SYNC_ALLOWED=true in this environment.');

            return self::FAILURE;
        }

        try {
            $desired = $operation === 'dump' ? null : $profiles->desired();
            $desired?->validate();

            $me = $bot->getMe();
            $username = $me['username'] ?? null;

            if (! is_string($username) || preg_match('/^[A-Za-z0-9_]{1,32}$/D', $username) !== 1) {
                throw new InvalidArgumentException('Telegram did not return a valid bot username.');
            }

            if ($desired === null) {
                return $this->dump($username, $profiles->current($me)->toArray());
            }

            if ($operation === 'sync' && ! $protectedEnvironment && self::protectedUsername($username)) {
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
                $this->manualChecklist();

                return $changes === [] ? self::SUCCESS : self::FAILURE;
            }

            $profiles->apply($changes);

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
    private function dump(string $username, array $profile): int
    {
        $name = 'telegram-profile-'.$username.'-'.now()->toDateString().'.json';
        $token = Config::string('telegram.bot.token');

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

    private function manualChecklist(): void
    {
        $this->line('Manual profile checklist');
        $this->line('• Avatar and description picture · use the approved HOMI assets in BotFather.');
        $this->line('• Main Mini App · use the Mini App address for this environment.');
        $this->line('• Privacy policy · link the HOMI landing privacy page.');
        $this->line('• Username · verify it matches TELEGRAM_BOT_USERNAME and GET /api/v1/reference.');
    }
}
