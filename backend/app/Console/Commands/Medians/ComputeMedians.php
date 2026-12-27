<?php

namespace App\Console\Commands\Medians;

use App\Services\Medians\ChannelMedians;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('medians:compute')]
#[Description('Update city and district medians from channel listings')]
final class ComputeMedians extends Command
{
    public function handle(ChannelMedians $medians): int
    {
        $this->info('Medians updated: '.$medians->compute());

        return self::SUCCESS;
    }
}
