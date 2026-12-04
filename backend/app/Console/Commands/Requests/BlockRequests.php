<?php

namespace App\Console\Commands\Requests;

use App\Console\Commands\Access\AccessCommand;
use App\Models\RequestBlock;
use App\Services\Listings\PhoneMasker;
use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;

/**
 * The global block of a seeker's contact requests (WP-85, BR-API-185): legacy's `blocked` and `harvest` both become
 * `403 requests_blocked`, set by an operator because HOMI has no rule of its own for them (Q-API-089). The row names
 * who decided and the system user the command ran as; a second block changes nothing. The reason is typed by hand,
 * so it goes through `PhoneMasker` before it is stored or logged.
 */
#[Signature('requests:block
    {user : The internal user id (never a Telegram id)}
    {--reason= : Why (required, at most 64 characters)}
    {--by= : Who blocks (required)}')]
#[Description('Block a seeker from sending contact requests (WP-85)')]
class BlockRequests extends AccessCommand
{
    public function handle(): int
    {
        $user = $this->targetUser();
        $by = trim((string) $this->option('by'));
        $reason = trim((string) $this->option('reason'));

        if ($user === null) {
            return self::FAILURE;
        }

        if ($by === '' || mb_strlen($by) > 64 || $reason === '' || mb_strlen($reason) > 64) {
            $this->components->error('--by and --reason are required, each at most 64 characters.');

            return self::FAILURE;
        }

        $reason = PhoneMasker::mask($reason);
        $created = RequestBlock::query()->insertOrIgnore([
            'user_id' => $user->id,
            'reason' => $reason,
            'by' => $by,
            'system_user' => OwnerModeration::systemUser(),
            'created_at' => now(),
        ]);

        if ($created === 0) {
            $this->components->warn("User {$user->id} is blocked from requests already.");

            return self::SUCCESS;
        }

        Log::notice('Requests blocked.', ['user_id' => $user->id, 'by' => $by, 'reason' => $reason]);
        $this->components->info("User {$user->id} is blocked from requests.");

        return self::SUCCESS;
    }
}
