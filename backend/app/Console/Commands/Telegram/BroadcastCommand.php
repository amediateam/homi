<?php

namespace App\Console\Commands\Telegram;

use App\Services\Audit\OperatorAudit;
use App\Services\Delivery\BroadcastService;
use DomainException;
use Illuminate\Console\Command;

/**
 * `telegram:broadcast` (WP-57, B11). Every action that changes state — `draft`, `dry-run` (it stores a confirmation
 * token), `confirm`, `pause`, `resume` — requires `--by=<operator>` and, once it succeeded, writes one
 * `operator_actions` row through `OperatorAudit` (G6); `status` only reads.
 */
final class BroadcastCommand extends Command
{
    /** The actions that change state, with the audit action each writes. */
    private const array AUDITED = [
        'draft' => 'broadcast.draft',
        'dry-run' => 'broadcast.dry_run',
        'confirm' => 'broadcast.confirm',
        'pause' => 'broadcast.pause',
        'resume' => 'broadcast.resume',
    ];

    protected $signature = 'telegram:broadcast
        {action : draft, dry-run, confirm, status, pause or resume}
        {id? : The broadcast ULID}
        {--audience= : The audience for the draft}
        {--ru= : Russian HTML text}
        {--uz= : Uzbek HTML text}
        {--en= : English HTML text}
        {--by= : Operator handle}
        {--token= : One-time confirmation token}
        {--i-understand : Acknowledge sending to the live audience}';

    protected $description = 'Draft, confirm and manage a Telegram service-news broadcast';

    public function handle(BroadcastService $broadcasts, OperatorAudit $audit): int
    {
        $action = $this->argument('action');
        $id = $this->argument('id');
        $operator = $this->option('by');
        $operator = is_string($operator) ? trim($operator) : null;

        try {
            if (isset(self::AUDITED[$action]) && ! $audit->validOperator($operator)) {
                throw new DomainException('Provide --by=<operator> (1–64 characters).');
            }

            if ($action === 'draft') {
                $broadcast = $broadcasts->draft((string) $this->option('audience'), [
                    'ru' => $this->option('ru'),
                    'uz' => $this->option('uz'),
                    'en' => $this->option('en'),
                ], (string) $operator);
                $audit->record(self::AUDITED['draft'], $broadcast->id, (string) $operator);
                $this->line("Draft {$broadcast->id}");

                return self::SUCCESS;
            }

            if (! is_string($id) || $id === '') {
                throw new DomainException('Provide a broadcast id.');
            }

            match ($action) {
                'dry-run' => $this->dryRun($broadcasts, $id),
                'confirm' => $this->confirmBroadcast($broadcasts, $id),
                'status' => $this->status($broadcasts, $id),
                'pause' => $broadcasts->pause($id),
                'resume' => $broadcasts->resume($id),
                default => throw new DomainException('Choose draft, dry-run, confirm, status, pause or resume.'),
            };

            if (isset(self::AUDITED[$action])) {
                $audit->record(self::AUDITED[$action], $id, (string) $operator);
            }
        } catch (DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function dryRun(BroadcastService $broadcasts, string $id): void
    {
        $result = $broadcasts->dryRun($id);
        $this->line("Dry run: {$result['count']}");
        $this->line("Confirmation token: {$result['token']}");
    }

    /** Without `--token` the token is asked for with a hidden prompt (WP-57 G16), so it stays out of the shell history. */
    private function confirmBroadcast(BroadcastService $broadcasts, string $id): void
    {
        $token = $this->option('token');

        if (! is_string($token) || $token === '') {
            $token = $this->secret('Confirmation token');
        }

        $result = $broadcasts->confirm($id, is_string($token) ? $token : '', $this->option('i-understand') === true);
        $this->line("Dry run: {$result['dry_run_count']}");
        $this->line("Starting audience: {$result['count']}");
    }

    private function status(BroadcastService $broadcasts, string $id): void
    {
        $result = $broadcasts->status($id);
        $this->line('Status: '.$result['status']->value);

        if ($result['dry_run_count'] !== null) {
            $this->line("Dry run: {$result['dry_run_count']}");
        }

        foreach ($result['recipients'] as $status => $count) {
            $this->line("{$status}: {$count}");
        }
    }
}
