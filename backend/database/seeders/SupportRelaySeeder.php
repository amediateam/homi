<?php

namespace Database\Seeders;

use App\Models\SupportRelay;
use Illuminate\Database\Seeder;

final class SupportRelaySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            SupportRelay::factory()->create();
        }
    }
}
