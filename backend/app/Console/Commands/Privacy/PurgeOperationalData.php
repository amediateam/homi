<?php

namespace App\Console\Commands\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * `privacy:purge-operational` (WP-47), scheduled daily at 04:30 Asia/Tashkent on one server without overlapping: applies
 * the rules of the retention registry (`config/retention.php`) whose executor it is — a row older than its rule's
 * `days` by its `column` is deleted (`delete`) or has its `columns` set to null (`null_columns`). Each rule runs in
 * batches of `retention.batch` (10 000) rows: the keys of the next batch are read in the order of the table's primary
 * key `key` from the last batch on (the age columns have no index of their own, so the primary key bounds each read),
 * then that batch is changed in one statement that checks the age again. The other rules are named with the command
 * that applies them; nothing is changed for them here. Prints counts per table.
 */
#[Signature('privacy:purge-operational')]
#[Description('Delete or redact the operational data older than the retention registry allows')]
class PurgeOperationalData extends Command
{
    public const string NAME = 'privacy:purge-operational';

    public function handle(): int
    {
        $now = CarbonImmutable::now()->utc();
        $batch = max(1, Config::integer('retention.batch', 10_000));

        foreach (self::rules() as $table => $rule) {
            if (($rule['executor'] ?? null) !== self::NAME) {
                $this->line("{$table}: applied by ".(is_string($rule['executor'] ?? null) ? $rule['executor'] : 'nothing').'.');

                continue;
            }

            $rows = $this->apply($table, $rule, $now, $batch);
            $this->components->info("{$table}: {$rows} rows ".(($rule['action'] ?? null) === 'delete' ? 'deleted' : 'redacted').'.');
        }

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $rule */
    private function apply(string $table, array $rule, CarbonImmutable $now, int $batch): int
    {
        $column = is_string($rule['column'] ?? null) ? $rule['column'] : throw new LogicException("The retention rule of {$table} names no column.");
        $key = is_string($rule['key'] ?? null) ? $rule['key'] : throw new LogicException("The retention rule of {$table} names no key.");
        $days = is_int($rule['days'] ?? null) ? $rule['days'] : throw new LogicException("The retention rule of {$table} names no days.");
        /** @var list<string> $columns */
        $columns = is_array($rule['columns'] ?? null) ? array_values(array_filter($rule['columns'], is_string(...))) : [];
        $action = $rule['action'] ?? null;
        $cutoff = $now->subDays($days);

        if ($action === 'null_columns' && $columns === []) {
            throw new LogicException("The retention rule of {$table} names no columns to null.");
        }

        $due = function (Builder $query) use ($column, $cutoff, $action, $columns): Builder {
            $query->where($column, '<', $cutoff);

            if ($action === 'null_columns') {
                $query->where(function (Builder $any) use ($columns): void {
                    foreach ($columns as $nulled) {
                        $any->orWhereNotNull($nulled);
                    }
                });
            }

            return $query;
        };

        $total = 0;
        $after = null;

        do {
            $keys = $due(DB::table($table))->when($after !== null, fn (Builder $query): Builder => $query->where($key, '>', $after))
                ->orderBy($key)->limit($batch)->pluck($key)->all();

            if ($keys === []) {
                break;
            }

            $after = end($keys);
            $target = $due(DB::table($table)->whereIn($key, $keys));
            $total += match ($action) {
                'delete' => $target->delete(),
                'null_columns' => $target->update(array_fill_keys($columns, null)),
                default => throw new LogicException("privacy:purge-operational cannot apply the action of {$table}."),
            };
        } while (count($keys) === $batch);

        return $total;
    }

    /** @return array<string, array<string, mixed>> */
    private static function rules(): array
    {
        $rules = [];

        foreach (Config::array('retention.tables') as $table => $entry) {
            if (is_string($table) && is_array($entry) && is_array($entry['rule'] ?? null)) {
                $rules[$table] = $entry['rule'];
            }
        }

        return $rules;
    }
}
