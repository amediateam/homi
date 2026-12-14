<?php

namespace Database\Seeders;

use App\Models\SupportThread;
use Illuminate\Database\Seeder;

final class SupportThreadSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            SupportThread::factory()->create();
        }
    }
}
