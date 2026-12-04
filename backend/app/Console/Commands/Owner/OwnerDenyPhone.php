<?php

namespace App\Console\Commands\Owner;

use App\Services\Listings\AuthorKey;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\OwnerPhone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/**
 * The deny list of owner numbers (WP-84 part B): from a listing's own number, or one number read from standard input
 * (`--stdin`) — never from an argument, so no number lands in the shell history, the process list or Telescope's
 * command entries. Only the author key is stored; every listing with it that has not left is withdrawn.
 */
#[Signature('owner:deny-phone {listing? : The native number or the ULID whose owner number is denied} {--stdin : Read one phone number from standard input instead} {--reason= : Why} {--by= : Who decided}')]
#[Description('Put an owner number on the deny list and withdraw its listings (WP-84).')]
class OwnerDenyPhone extends Command
{
    use ResolvesOwnerListing;

    public function handle(OwnerModeration $moderation): int
    {
        $reason = trim((string) $this->option('reason'));
        $by = trim((string) $this->option('by'));

        if ($reason === '' || $by === '') {
            $this->error('Give --reason and --by.');

            return self::FAILURE;
        }

        $listingId = null;

        if ($this->option('stdin') === true) {
            $phone = OwnerPhone::fromContact(trim((string) fgets($this->stdin())));
            $key = $phone === null ? null : AuthorKey::forPhone($phone->reveal())?->key;
        } else {
            $listing = $this->ownerListing((string) $this->argument('listing'));
            $key = $listing?->phone_author_key;
            $listingId = $listing?->id;
        }

        if ($key === null) {
            $this->error('No number to deny: name a listing with a confirmed number, or pass one on standard input.');

            return self::FAILURE;
        }

        $withdrawn = $moderation->denyPhone($key, $reason, $by, $listingId);
        $this->info("Denied; {$withdrawn} listing(s) withdrawn.");

        return self::SUCCESS;
    }

    /**
     * The stream of `--stdin`: the input's own stream when one is set (a test feeds it through `setStream()`), else the
     * process's standard input.
     *
     * @return resource
     */
    private function stdin(): mixed
    {
        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;

        return is_resource($stream) ? $stream : STDIN;
    }
}
