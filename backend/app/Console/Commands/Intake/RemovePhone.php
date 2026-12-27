<?php

namespace App\Console\Commands\Intake;

use App\Console\Commands\ReadsStandardInput;
use App\Models\ChannelListing;
use App\Models\ChannelPhoneDenial;
use App\Services\Intake\ChannelListingWriter;
use App\Services\Intake\ChannelPrivacy;
use App\Services\Listings\AuthorKey;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\PersonalWrites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('intake:remove-phone {listing? : Channel listing number or ULID} {--stdin : Read the phone from standard input} {--allow} {--by=} {--reason=} {--force : Skip confirmation}')]
#[Description('Remove a phone from channel listings or allow it on future pushes')]
final class RemovePhone extends Command
{
    use ReadsStandardInput;

    public function handle(ChannelListingWriter $writer, OwnerModeration $audit): int
    {
        $by = trim((string) $this->option('by'));
        $reason = trim((string) $this->option('reason'));
        if ($by === '' || $reason === '') {
            $this->error('Give --by and --reason.');

            return self::FAILURE;
        }
        if (strlen((string) config('contacts.author_key_secret')) < AuthorKey::MIN_SECRET_BYTES) {
            $this->error('A usable author key secret is required.');

            return self::FAILURE;
        }

        return PersonalWrites::run(function () use ($writer, $audit, $by, $reason): int {
            $key = $this->namedKey();
            if ($key === null) {
                $this->error('Name one channel listing with a phone or pass a number with --stdin.');

                return self::FAILURE;
            }

            $allow = $this->option('allow') === true;
            $listings = ChannelListing::query()->where('author_key', $key);
            if (! $allow && ! $this->option('force')) {
                if ($this->option('stdin') && ! $this->stdinIsTerminal()) {
                    $this->error('A piped number requires --force.');

                    return self::FAILURE;
                }
                if (! $this->confirm("Remove the phone and purge {$listings->count()} listing(s)?")) {
                    return self::FAILURE;
                }
            }

            $changed = DB::transaction(function () use ($key, $allow, $audit, $by, $reason): int {
                ChannelPrivacy::lock($key);
                $changed = $allow
                    ? ChannelPhoneDenial::query()->whereKey($key)->delete()
                    : ChannelPhoneDenial::query()->insertOrIgnore(['author_key' => $key, 'created_at' => now()]);
                $audit->record(null, $allow ? 'intake_allow' : 'intake_deny', $reason, $by);

                return $changed;
            }, 3);

            if ($allow) {
                $this->info("Removed {$changed} denial(s).");

                return self::SUCCESS;
            }

            [$count, $events] = DB::transaction(fn (): array => $writer->remove($listings), 3);
            $events += ChannelPrivacy::eraseEvents(fn (#[\SensitiveParameter] array $item): bool => in_array($key, ChannelPrivacy::keys($item), true));
            $this->info("Purged {$count} listing(s) and deleted {$events} event(s).");

            return self::SUCCESS;
        });
    }

    private function namedKey(): ?string
    {
        $listing = (string) $this->argument('listing');
        if ($this->option('stdin')) {
            $phone = $listing === '' ? AuthorKey::e164($this->lineOfStdin()) : null;

            return $phone === null ? null : AuthorKey::forPhone($phone)?->key;
        }

        $query = ChannelListing::query();
        if (Str::isUlid($listing)) {
            $query->whereKey($listing);
        } elseif (preg_match('/^\d{7}$/D', $listing)) {
            $query->where('number', $listing);
        } else {
            return null;
        }

        $key = $query->first()?->author_key;

        return $key !== null && str_starts_with($key, AuthorKey::PHONE) ? $key : null;
    }
}
