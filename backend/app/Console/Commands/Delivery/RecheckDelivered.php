<?php

namespace App\Console\Commands\Delivery;

use App\Jobs\Delivery\RecheckDeliveredListings;
use App\Services\Audit\OperatorAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs the recheck of delivered listings now (WP-57, B2, G7); the scheduler runs it every 15 minutes without options.
 * `--accept-anomaly` runs it once with the anomaly guard off, after the operator has checked some of the stopped batch's
 * numbers at the source (G26). The flag needs `--by` and `--reason` and writes one `operator_actions` row before the
 * run. The pause, the breaker and both caps still apply.
 */
#[Signature('delivery:recheck-delivered {--accept-anomaly} {--by=} {--reason=}')]
#[Description('Check recently delivered listings for confirmed source withdrawals')]
final class RecheckDelivered extends Command
{
    public function handle(OperatorAudit $audit): int
    {
        $accept = $this->option('accept-anomaly') === true;

        if ($accept) {
            $operator = $this->option('by');
            $reason = $this->option('reason');
            $operator = is_string($operator) ? trim($operator) : null;
            $reason = is_string($reason) ? trim($reason) : null;

            if (! $audit->validOperator($operator) || ! $audit->validReason($reason)) {
                $this->error('--accept-anomaly needs --by (1–64 characters) and --reason (1–255 characters).');

                return self::INVALID;
            }

            $audit->record('delivery.recheck_accept_anomaly', 'recheck', (string) $operator, $reason);
        }

        RecheckDeliveredListings::dispatchSync($accept);

        return self::SUCCESS;
    }
}
