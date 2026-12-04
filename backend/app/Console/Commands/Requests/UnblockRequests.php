<?php

namespace App\Console\Commands\Requests;

use App\Console\Commands\Access\AccessCommand;
use App\Models\RequestBlock;
use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;

/**
 * Lifts the global block of a seeker's contact requests (WP-85): the row goes, and the log names who lifted it and the
 * system user the command ran as.
 */
#[Signature('requests:unblock
    {user : The internal user id (never a Telegram id)}
    {--by= : Who lifts the block (required)}
    {--reason= : Why (optional)}')]
#[Description('Let a blocked seeker send contact requests again (WP-85)')]
class UnblockRequests extends AccessCommand
{
    public function handle(): int
    {
        $user = $this->targetUser();
        $by = trim((string) $this->option('by'));

        if ($user === null) {
            return self::FAILURE;
        }

        if ($by === '' || mb_strlen($by) > 64) {
            $this->components->error('--by is required: who lifts the block, at most 64 characters.');

            return self::FAILURE;
        }

        if (RequestBlock::query()->whereKey($user->id)->delete() === 0) {
            $this->components->warn("User {$user->id} is not blocked from requests.");

            return self::SUCCESS;
        }

        Log::notice('Requests unblocked.', ['user_id' => $user->id, 'by' => $by, 'reason' => mb_substr(trim((string) $this->option('reason')), 0, 255), 'system_user' => OwnerModeration::systemUser()]);
        $this->components->info("User {$user->id} may send requests again.");

        return self::SUCCESS;
    }
}
