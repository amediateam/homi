<?php

namespace Database\Seeders;

use App\Models\SupportOperator;
use Illuminate\Database\Seeder;

final class SupportOperatorSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            SupportOperator::factory()->create();
        }
    }
}
