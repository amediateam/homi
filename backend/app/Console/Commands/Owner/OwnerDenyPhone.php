<?php

namespace App\Console\Commands\Owner;

use App\Services\Owner\OwnerModeration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The deny list of owner numbers (WP-84 part B): from a listing's own number, or one number read from standard input
 * (`--stdin`) — never from an argument, so no number lands in the shell history, the process list or Telescope's
 * command entries. Only the author key is stored; every listing with it that has not left is withdrawn.
 *
 * It says how many listings that is and asks first, unless `--force`. Without a terminal the answer is no, and a number
 * piped into `--stdin` leaves nobody to ask, so such a run needs `--force`. The way back is `owner:allow-phone`.
 */
#[Signature('owner:deny-phone {listing? : The native number or the ULID whose owner number is denied} {--stdin : Read one phone number from standard input instead} {--reason= : Why} {--by= : Who decided} {--force : Do not ask for a confirmation}')]
#[Description('Put an owner number on the deny list and withdraw its listings (WP-84).')]
class OwnerDenyPhone extends Command
{
    use NamesOwnerPhone;

    public function handle(OwnerModeration $moderation): int
    {
        $reason = trim((string) $this->option('reason'));
        $by = trim((string) $this->option('by'));

        if ($reason === '' || $by === '') {
            $this->error('Give --reason and --by.');

            return self::FAILURE;
        }

        [$key, $listingId] = $this->namedPhone();

        if ($key === null) {
            $this->error('No number to deny: name a listing with a confirmed number, or pass one on standard input.');

            return self::FAILURE;
        }

        if ($this->option('force') !== true && ! $this->confirmed($moderation->countWithPhone($key))) {
            return self::FAILURE;
        }

        $withdrawn = $moderation->denyPhone($key, $reason, $by, $listingId);
        $this->info("Denied; {$withdrawn} listing(s) withdrawn.");

        return self::SUCCESS;
    }

    private function confirmed(int $listings): bool
    {
        $question = "Deny the number and withdraw {$listings} listing(s) with it?";

        if ($this->option('stdin') === true && ! $this->stdinIsTerminal()) {
            $this->warn("{$question} Nothing changed: a piped number needs --force.");

            return false;
        }

        if (! $this->confirm($question)) {
            $this->warn('Nothing changed.');

            return false;
        }

        return true;
    }
}
