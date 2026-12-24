<?php

namespace App\Console\Commands\Delivery;

use App\Services\Audit\OperatorAudit;
use App\Services\Delivery\DeliveryPause;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * The incident pause of the paced sends. `on` and `off` need `--by` and `--reason` and write one `operator_actions` row
 * (`delivery.pause`, `delivery.resume`), also when the state was that already. `on` pauses first and records after, so a
 * database that is down never keeps the sends running; `off` records first, so no send starts again without a trace.
 */
#[Signature('delivery:pause
    {action=status : on, off or status}
    {--by= : Who decides (required for on and off, at most 64 characters)}
    {--reason= : Why (required for on and off, at most 255 characters)}')]
#[Description('Control the incident pause for paced Telegram sends')]
final class PauseCommand extends Command
{
    private const string SUBJECT = 'delivery';

    public function handle(DeliveryPause $pause, OperatorAudit $audit): int
    {
        $action = $this->argument('action');

        if (! in_array($action, ['on', 'off', 'status'], true)) {
            $this->error('Expected on, off or status.');

            return self::INVALID;
        }

        $by = trim((string) $this->option('by'));
        $reason = trim((string) $this->option('reason'));

        if ($action !== 'status' && (! $audit->validOperator($by) || ! $audit->validReason($reason))) {
            $this->error("Nothing changed. Run: php artisan delivery:pause {$action} --by=<name, 1–64 characters> --reason=<text, 1–255 characters>");

            return self::INVALID;
        }

        return match ($action) {
            'on' => $this->pause($pause, $audit, $by, $reason),
            'off' => $this->resume($pause, $audit, $by, $reason),
            default => $this->state($pause),
        };
    }

    private function pause(DeliveryPause $pause, OperatorAudit $audit, string $by, string $reason): int
    {
        $pause->on($by);
        $this->state($pause);

        if (! $pause->isOn()) {
            $this->error('The cache did not keep the pause: the sends go on.');

            return self::FAILURE;
        }

        try {
            $audit->record('delivery.pause', self::SUBJECT, $by, $reason);
        } catch (Throwable $e) {
            $this->error('The sends are paused, but the audit row was not written ('.class_basename($e).'): note who, when and why by hand.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resume(DeliveryPause $pause, OperatorAudit $audit, string $by, string $reason): int
    {
        try {
            $audit->record('delivery.resume', self::SUBJECT, $by, $reason);
        } catch (Throwable $e) {
            $this->error('Nothing changed: the audit row was not written ('.class_basename($e).').');

            return self::FAILURE;
        }

        $pause->off();

        return $this->state($pause);
    }

    private function state(DeliveryPause $pause): int
    {
        if (! $pause->isOn()) {
            $this->info('Delivery is enabled.');

            return self::SUCCESS;
        }

        $this->info('Delivery is paused.');
        $at = $pause->startedAt();
        $this->line($at === null
            ? 'Since when and by whom is not recorded.'
            : 'Since '.CarbonImmutable::createFromTimestampUTC($at)->format('Y-m-d H:i').' UTC, by '.($pause->startedBy() ?? 'nobody on record').'.');

        return self::SUCCESS;
    }
}
