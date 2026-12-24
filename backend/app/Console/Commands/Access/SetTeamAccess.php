<?php

namespace App\Console\Commands\Access;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;

/**
 * `access:team`: the one writer of `users.is_team`, the accounts `AccessGate` lets through while `ACCESS_PAUSED` is on
 * (DEC-106), so an operator can check a repair before the service opens again. It lifts the pause only: a blocked team
 * account stays blocked, and the mode of the gate decides for it as for anyone else. The gate reads the column with the
 * user on every request, so there is no cached decision to drop. One log line without any Telegram id, as `access:block`
 * writes; nothing is written when the account already is what the command asks for.
 */
#[Signature('access:team
    {user : The internal user id (never a Telegram id)}
    {--by= : Who makes the change (required)}
    {--reason= : Why (required)}
    {--remove : Take the account out of the team}')]
#[Description('Make a user a team account, which passes ACCESS_PAUSED, or take that back with --remove')]
class SetTeamAccess extends AccessCommand
{
    public function handle(): int
    {
        $user = $this->targetUser();
        $audit = $this->audit();

        if ($user === null || $audit === null) {
            return self::FAILURE;
        }

        $team = $this->option('remove') !== true;

        // Conditional, so of two runs at once only the one that changed the row is logged.
        if (User::query()->whereKey($user->id)->where('is_team', ! $team)->update(['is_team' => $team]) === 0) {
            $this->components->warn($team ? "User {$user->id} is a team account already." : "User {$user->id} is not a team account.");

            return self::SUCCESS;
        }

        [$by, $reason] = $audit;
        Log::notice($team ? 'Team access given.' : 'Team access removed.', ['user_id' => $user->id, 'by' => $by, 'reason' => $reason]);
        $this->components->info($team ? "User {$user->id} is a team account now." : "User {$user->id} is not a team account any more.");

        return self::SUCCESS;
    }
}
