<?php

use App\Models\OperatorAction;
use App\Services\Audit\OperatorAudit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * WP-57 part B, G6: `operator_actions` is append-only on PostgreSQL. A trigger refuses an update or a delete of a row;
 * a new row is written as before.
 */

it('refuses to change or delete a recorded operator action', function (string $change): void {
    app(OperatorAudit::class)->record('takedown', '100001', 'operator', 'author request');
    $row = OperatorAction::query()->sole();

    expect(fn () => $change === 'update'
        ? DB::table('operator_actions')->where('id', $row->id)->update(['reason' => 'edited'])
        : DB::table('operator_actions')->where('id', $row->id)->delete())
        ->toThrow(QueryException::class, 'operator_actions is append-only');

    expect(OperatorAction::query()->sole()->reason)->toBe('author request');

    app(OperatorAudit::class)->record('restore', '100001', 'operator', 'mistake');
    expect(OperatorAction::query()->count())->toBe(2);
})->with(['update', 'delete']);
