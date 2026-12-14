<?php

namespace Database\Seeders;

use App\Models\SupportThread;
use Illuminate\Database\Seeder;

/** Seeds a synthetic `SupportThread` in local and test environments only. */
final class SupportThreadSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            SupportThread::factory()->create();
        }
    }
}
