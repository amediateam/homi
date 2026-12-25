<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/** Loads the committed reference data into a development database; servers run `reference:load` themselves. */
class ReferenceSeeder extends Seeder
{
    public function run(): void
    {
        if (Artisan::call('reference:load') !== 0) {
            throw new RuntimeException('reference:load failed: '.Artisan::output());
        }
    }
}
