<?php

namespace App\Console\Commands\Matching;

use App\Services\Matching\MergeLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('matching:revert {number}')]
#[Description('Restore a repeat to the feed and exclude this pair from automatic matching')]
final class RevertMatch extends Command
{
    public function handle(MergeLog $log): int
    {
        $number = filter_var($this->argument('number'), FILTER_VALIDATE_INT);
        if ($number === false || ! $log->revert($number)) {
            $this->error('No current merge for that number.');

            return self::FAILURE;
        }

        $this->info('Merge reverted.');

        return self::SUCCESS;
    }
}
