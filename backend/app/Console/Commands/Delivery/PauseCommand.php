<?php

namespace App\Console\Commands\Delivery;

use App\Services\Delivery\DeliveryPause;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('delivery:pause {action=status : on, off or status}')]
#[Description('Control the incident pause for paced Telegram sends')]
final class PauseCommand extends Command
{
    public function handle(DeliveryPause $pause): int
    {
        switch ($this->argument('action')) {
            case 'on':
                $pause->on();
                break;
            case 'off':
                $pause->off();
                break;
            case 'status':
                break;
            default:
                $this->error('Expected on, off or status.');

                return self::INVALID;
        }

        $this->info($pause->isOn() ? 'Delivery is paused.' : 'Delivery is enabled.');

        return self::SUCCESS;
    }
}
