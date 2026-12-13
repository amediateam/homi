<?php

namespace App\Console\Commands\Telegram;

use App\Services\Delivery\BroadcastService;
use DomainException;
use Illuminate\Console\Command;

final class BroadcastCommand extends Command
{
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

    public function handle(BroadcastService $broadcasts): int
    {
        $action = $this->argument('action');
        $id = $this->argument('id');

        try {
            if ($action === 'draft') {
                $broadcast = $broadcasts->draft((string) $this->option('audience'), [
                    'ru' => $this->option('ru'),
                    'uz' => $this->option('uz'),
                    'en' => $this->option('en'),
                ], (string) $this->option('by'));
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
