<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * The two guards against forgetting a table (WP-47), over the live schema (`Schema::getTables()`, `getColumns()`,
 * `getForeignKeys()`): `ErasureRegistryTest` and `RetentionRegistryTest` call them on the migrated schema and on a
 * temporary table. A monthly partition `<table>_y2026m11` of a table of `config/partitions.php` counts as its parent.
 */
final class SchemaRegistry
{
    /** The columns that link a row to a user: an internal id, a Telegram id or chat, an analytics id. */
    public const array USER_LINKS = ['user_id', 'tokenable_id', 'owner_id', 'telegram_user_id', 'telegram_id', 'chat_id', 'analytics_distinct_id', 'distinct_id'];

    /**
     * Every table of the schema, partitions folded into their parent.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $names = array_map(fn (array $table): string => (string) $table['name'], Schema::getTables());

        return array_values(array_unique(array_map(self::parentOf(...), $names)));
    }

    /** The table a partition belongs to, or the name itself. */
    public static function parentOf(string $table): string
    {
        $partitioned = array_keys(Config::array('partitions.tables'));

        if (preg_match('/^(.+)_y\d{4}m\d{2}$/', $table, $match) === 1 && in_array($match[1], $partitioned, true)) {
            return $match[1];
        }

        return $table;
    }

    /**
     * The tables with a user link (a column of `USER_LINKS` or a foreign key to `users`), to the links found.
     *
     * @return array<string, list<string>>
     */
    public static function userLinked(): array
    {
        $linked = [];

        foreach (self::tables() as $table) {
            $links = array_values(array_intersect(self::USER_LINKS, Schema::getColumnListing($table)));

            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] === 'users') {
                    $links = [...$links, ...array_map(fn (string $column): string => "{$column} → users", $key['columns'])];
                }
            }

            if ($links !== []) {
                $linked[$table] = array_values(array_unique($links));
            }
        }

        return $linked;
    }

    /**
     * The tables with a user link that are neither in `config('erasure.tables')` nor in its allow-list.
     *
     * @return list<string>
     */
    public static function unregisteredErasure(): array
    {
        $known = [...array_keys(Config::array('erasure.tables')), ...array_keys(Config::array('erasure.allow'))];

        return array_values(array_diff(array_keys(self::userLinked()), $known));
    }

    /**
     * The tables with neither a retention rule nor a `kept` reason.
     *
     * @return list<string>
     */
    public static function unregisteredRetention(): array
    {
        $entries = Config::array('retention.tables');
        $missing = [];

        foreach (self::tables() as $table) {
            $entry = $entries[$table] ?? null;
            $kept = is_array($entry) && is_string($entry['kept'] ?? null) && trim($entry['kept']) !== '';
            $rule = is_array($entry) && is_array($entry['rule'] ?? null) && is_string($entry['rule']['executor'] ?? null);

            if (! $kept && ! $rule) {
                $missing[] = $table;
            }
        }

        return $missing;
    }
}
