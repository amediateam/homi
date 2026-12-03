<?php

namespace App\Console\Commands\Privacy;

use App\Console\Commands\Access\AccessCommand;
use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Services\Listings\PhoneMasker;
use App\Services\Privacy\ErasureService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;

/**
 * `privacy:erase` (WP-47): an operator erases a user on a support request, through the one deletion procedure
 * (`ErasureService::erase($user, 'operator')`). Takes the internal user id, never a Telegram id, and who and why, both
 * required and both free of identifiers: a value that holds a phone number, an e-mail address, Telegram's launch data,
 * a run of six or more digits (a Telegram id) or an `@username` is refused, because both are logged as given. Prints
 * the subject hash prefix and the rows removed per table; one log line with the hash prefix, who and why, never an id.
 */
#[Signature('privacy:erase
    {user : The internal user id (never a Telegram id)}
    {--by= : Who erases (required; no identifiers: no phone, e-mail, Telegram id or @username)}
    {--reason= : Why (required; no identifiers: no phone, e-mail, launch data, Telegram id or @username)}')]
#[Description('Erase everything HOMI holds about a user (the bot\'s «Удалить мои данные»)')]
class EraseUser extends AccessCommand
{
    /** Launch data, a run of six or more digits, an e-mail address or an `@username`. */
    private const string IDENTIFIER = '/tgWebAppData|auth_date=|query_id=|user=|hash=|signature=|\d{6,}|[^\s@]+@[^\s@]+\.[^\s@]+|@[a-z0-9_]{4,}/i';

    public function handle(ErasureService $erasure): int
    {
        $user = $this->targetUser();
        $audit = $this->audit();

        if ($user === null || $audit === null) {
            return self::FAILURE;
        }

        foreach ($audit as $value) {
            if (preg_match(self::IDENTIFIER, $value) === 1 || PhoneMasker::mask($value) !== PhoneMasker::asciiDigits($value)) {
                $this->components->error('--by and --reason are logged as given: no phone, e-mail, launch data, Telegram id or @username.');

                return self::FAILURE;
            }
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
