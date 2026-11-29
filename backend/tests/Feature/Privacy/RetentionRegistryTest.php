<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SchemaRegistry;

/*
 * WP-47, "Guards against forgetting": every table has a retention rule or a `kept` reason (config/retention.php), a
 * monthly partition counting as its parent, and every rule names a command that exists.
 */

it('finds a rule or a kept reason for every table of the current schema', function (): void {
    expect(SchemaRegistry::unregisteredRetention())->toBe([]);
});

it('fails on a new table without a retention entry', function (): void {
    Schema::create('retention_probe', function (Blueprint $table): void {
        $table->id();
        $table->timestampTz('created_at');
    });

    expect(SchemaRegistry::unregisteredRetention())->toBe(['retention_probe']);
});

it('fails on an entry with neither a rule with an executor nor a reason', function (array $entry): void {
    Config::set('retention.tables.favorites', $entry);

    expect(SchemaRegistry::unregisteredRetention())->toBe(['favorites']);
})->with([
    'blank reason' => [['kept' => ' ']],
    'rule without executor' => [['rule' => ['action' => 'delete', 'column' => 'created_at', 'days' => 1]]],
]);

it('names an existing command as the executor of every rule, and only known actions', function (): void {
    $commands = array_keys(Artisan::all());

    foreach (Config::array('retention.tables') as $table => $entry) {
        if (! is_array($entry['rule'] ?? null)) {
            continue;
        }

        expect($commands)->toContain($entry['rule']['executor'])
            ->and(['delete', 'null_columns', 'drop_partition'])->toContain($entry['rule']['action']);
    }
});

it('lists no table that does not exist', function (): void {
    expect(array_values(array_diff(array_keys(Config::array('retention.tables')), SchemaRegistry::tables())))->toBe([]);
});
