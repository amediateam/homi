<?php

namespace App\Console\Commands\Privacy;

use App\Console\Commands\Access\AccessCommand;
use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Services\Privacy\ErasureService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;

/**
 * `privacy:erase` (WP-47): an operator erases a user on a support request, through the one deletion procedure
 * (`ErasureService::erase($user, 'operator')`). Takes the internal user id, never a Telegram id, and who and why, both
 * required. Prints the subject hash prefix and the rows removed per table; one log line with the hash prefix, who and
 * why, never an id.
 */
#[Signature('privacy:erase
    {user : The internal user id (never a Telegram id)}
    {--by= : Who erases (required)}
    {--reason= : Why (required)}')]
#[Description('Erase everything HOMI holds about a user (the bot\'s «Удалить мои данные»)')]
class EraseUser extends AccessCommand
{
    public function handle(ErasureService $erasure): int
    {
        $user = $this->targetUser();
        $audit = $this->audit();

        if ($user === null || $audit === null) {
            return self::FAILURE;
        }

        try {
            $receipt = $erasure->erase($user, 'operator');
        } catch (ErasureKeyMissing $missing) {
            $this->components->error($missing->getMessage());

            return self::FAILURE;
        }

        [$by, $reason] = $audit;
        Log::notice('Erasure by an operator.', ['subject' => $receipt->subjectPrefix(), 'by' => $by, 'reason' => $reason]);

        $this->components->info("Erased subject {$receipt->subjectPrefix()}.");
        $this->table(['table', 'rows'], array_map(fn (string $table, int $rows): array => [$table, $rows], array_keys($receipt->tables), $receipt->tables));

        return self::SUCCESS;
    }
}
