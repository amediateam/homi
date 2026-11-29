<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database-wide scans of the erasure tests (WP-47, SEC-REQ-039): `find()` looks for each value as text in every
 * column of every table — numbers, text, `json`/`jsonb`, uuids — not only in the columns named `user_id`; `copy()` and
 * `restore()` stand in for a dump and its restore in `ErasureReplayTest`.
 */
final class DatabaseScan
{
    /**
     * The `table.column` places that hold any of the values as text, with the value found.
     *
     * @param  list<string|int>  $needles
     * @return list<string>
     */
    public static function find(array $needles): array
    {
        $hits = [];
        $grammar = DB::connection()->getQueryGrammar();

        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];

            foreach (Schema::getColumnListing($name) as $column) {
                foreach ($needles as $needle) {
                    $found = DB::table($name)->whereRaw('cast('.$grammar->wrap($column).' as text) like ?', ['%'.$needle.'%'])->exists();

                    if ($found) {
                        $hits[] = "{$name}.{$column} = {$needle}";
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * Every row of every table but the schema history, partitions read through their parent; `user_action_log.id` is
     * left out (`generated always` on PostgreSQL refuses it back).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function copy(): array
    {
        $copy = [];

        foreach (self::ordered() as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all();

            if (array_key_exists($table, Config::array('partitions.tables'))) {
                $rows = array_map(fn (array $row): array => array_diff_key($row, ['id' => true]), $rows);
            }

            $copy[$table] = array_values($rows);
        }

        return $copy;
    }

    /**
     * Empties every table of the copy, children first, and puts its rows back, parents first.
     *
     * @param  array<string, list<array<string, mixed>>>  $copy
     */
    public static function restore(array $copy): void
    {
        foreach (array_reverse(array_keys($copy)) as $table) {
            DB::table($table)->delete();
        }

        foreach ($copy as $table => $rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    /**
     * The tables but the schema history and the partitions, each after the tables its foreign keys name.
     *
     * @return list<string>
     */
    private static function ordered(): array
    {
        $tables = array_values(array_diff(SchemaRegistry::tables(), ['migrations']));
        $parents = [];

        foreach ($tables as $table) {
            $parents[$table] = array_values(array_diff(array_unique(array_column(Schema::getForeignKeys($table), 'foreign_table')), [$table]));
        }

        $ordered = [];

        while (count($ordered) < count($tables)) {
            foreach ($tables as $table) {
                if (! in_array($table, $ordered, true) && array_diff($parents[$table], $ordered) === []) {
                    $ordered[] = $table;
                }
            }
        }

        return $ordered;
    }
}
