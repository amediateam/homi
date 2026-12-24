<?php

namespace App\Console\Commands\Security;

use App\Services\Identity\TokenIssuer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `security:end-sessions` (WP-70, `docs/security/incident.md`): ends every session of the Mini App after the bot token
 * leaked, since a session does not depend on the bot token and would live on for up to `access.token_ttl_minutes`. Run it
 * once the new token is in place: before that a launch signed with the stolen one still opens a new session. The next
 * request of each user answers `401`, and the Mini App signs in again by itself.
 *
 * It deletes the Sanctum tokens named `TokenIssuer::NAME` that exist when it starts, in batches; a token of another name
 * (a collector's) stays. It asks first, unless `--force`; `--reason` is logged as given, so it holds no personal data.
 */
#[Signature('security:end-sessions
    {--reason= : Why (required; no personal data)}
    {--force : Do not ask for a confirmation}')]
#[Description('End every session of the Mini App, for example after the bot token leaked')]
class EndSessions extends Command
{
    private const int CHUNK = 1000;

    public function handle(): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '' || mb_strlen($reason) > 255) {
            $this->components->error('--reason is required: why, at most 255 characters.');

            return self::FAILURE;
        }

        $last = self::sessions()->max('id');

        if ($last === null) {
            $this->components->info('There is no session to end.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('End all '.self::sessions()->count().' sessions of the Mini App?')) {
            $this->components->warn('Nothing was changed.');

            return self::FAILURE;
        }

        $ended = 0;

        try {
            do {
                $ids = self::sessions()->where('id', '<=', $last)->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
                $ended += $ids === [] ? 0 : self::sessions()->whereKey($ids)->delete();
            } while ($ids !== []);
        } finally {
            // Also when a batch failed: the ones before it are gone.
            Log::notice('Mini App sessions ended by an operator.', ['sessions' => $ended, 'reason' => $reason]);
        }

        $this->components->info("{$ended} sessions ended.");

        return self::SUCCESS;
    }

    /** @return Builder<PersonalAccessToken> */
    private static function sessions(): Builder
    {
        return PersonalAccessToken::query()->where('name', TokenIssuer::NAME);
    }
}
