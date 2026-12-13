<?php

namespace App\Console\Commands\Delivery;

use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Services\Audit\OperatorAudit;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\TakedownMarks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * HOMI's takedown (WP-57, B8, G5, G6). `delivery:withdraw {number} --cause=takedown --by=<operator> --reason=<why>`
 * marks the number, the survivor it is merged into and every number merged into that survivor
 * (`listing_marks.taken_down_at`), writes one `operator_actions` row and — after the commit — raises
 * `ListingWithdrawn(…, 'takedown')` for each marked number and runs that fan-out once more five minutes later
 * (`RepeatTakedownFanOut`). `--restore` clears the marks of the same numbers (edited messages stay edited) and fails
 * when the number given is not marked or any number in the set is native. `--by` and `--reason` are required for both.
 */
#[Signature('delivery:withdraw {number} {--cause=takedown} {--by=} {--reason=} {--restore}')]
#[Description('Take a listing down in HOMI or restore its visibility')]
final class WithdrawListing extends Command
{
    /** The delay of the second takedown fan-out (G4). */
    private const int REPEAT_MINUTES = 5;

    public function handle(OperatorAudit $audit): int
    {
        $argument = $this->argument('number');
        $operator = $this->option('by');
        $reason = $this->option('reason');

        if (preg_match('/^'.ListingNumber::ROUTE_PATTERN.'$/D', $argument) !== 1 || $this->option('cause') !== 'takedown'
            || ! $audit->validOperator(is_string($operator) ? trim($operator) : null) || ! $audit->validReason(is_string($reason) ? trim($reason) : null)) {
            $this->error('Supply a valid listing number, --cause=takedown, --by (1–64 characters) and --reason (1–255 characters).');

            return self::INVALID;
        }

        $number = (int) $argument;
        $restore = $this->option('restore') === true;

        $numbers = DB::transaction(function () use ($audit, $number, $restore, $operator, $reason): array|false|null {
            $survivor = ListingRef::query()->find($number)->merged_into ?? $number;
            $aliases = ListingRef::query()->where('merged_into', $survivor)->pluck('listing_number')->map(fn (mixed $alias): int => (int) $alias)->all();
            $numbers = array_values(array_unique([$number, $survivor, ...$aliases]));
            sort($numbers);

            if ($restore) {
                if (array_any($numbers, ListingNumber::isNative(...))) {
                    return false;
                }

                if (ListingMark::query()->lockForUpdate()->find($number)?->taken_down_at === null) {
                    return null;
                }

                ListingMark::query()->whereKey($numbers)->update(['taken_down_at' => null]);
            } else {
                TakedownMarks::mark($numbers);
            }

            $audit->record($restore ? 'delivery.restore' : 'delivery.withdraw', (string) $number, (string) $operator, (string) $reason);

            return $numbers;
        }, attempts: 3);

        if ($numbers === false) {
            $this->error('Native listing takedowns cannot be restored.');

            return self::FAILURE;
        }

        if ($numbers === null) {
            $this->error('The listing is not marked for takedown.');

            return self::FAILURE;
        }

        if (! $restore) {
            foreach ($numbers as $entry) {
                ListingWithdrawn::dispatch($entry, 'takedown');
                RepeatTakedownFanOut::dispatch($entry)->delay(now()->addMinutes(self::REPEAT_MINUTES));
            }
        }

        $this->info($restore ? 'Listing restored.' : 'Listing taken down.');

        return self::SUCCESS;
    }
}
