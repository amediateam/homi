<?php

namespace Database\Seeders;

use App\Models\SupportOperator;
use Illuminate\Database\Seeder;

/** Seeds a synthetic `SupportOperator` in local and test environments only. */
final class SupportOperatorSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            SupportOperator::factory()->create();
        }
    }
}
