<?php

use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Services\Delivery\SqlState;
use Illuminate\Database\QueryException;

/*
 * The SQLSTATE that decides a retry (WP-46, WP-47): read from the first PDO exception of the chain, and from
 * `PersonalDataWriteFailed`, which replaces a failed query on a personal table and keeps only its state — so an
 * erasure step that writes through `PersonalWrites` is run again after a deadlock like any other (WP-50).
 */

function sqlStateQueryFailure(string $state): QueryException
{
    $pdo = new PDOException('SQLSTATE['.$state.']: synthetic');
    $pdo->errorInfo = [$state, 7, 'synthetic'];

    return new QueryException('pgsql', 'delete from telegram_updates where chat_id = ?', [20_000_001], $pdo);
}

it('reads the state of a failed query and of the exception that wraps it', function (): void {
    expect(SqlState::of(sqlStateQueryFailure('40P01')))->toBe('40P01')
        ->and(SqlState::of(new RuntimeException('outer', previous: sqlStateQueryFailure('40001'))))->toBe('40001');
});

it('reads the state a personal-data failure keeps, without its bindings', function (): void {
    $mapped = PersonalDataWriteFailed::from(sqlStateQueryFailure('40P01'));

    expect($mapped->getPrevious())->toBeNull()
        ->and(SqlState::of($mapped))->toBe('40P01')
        ->and(SqlState::of(new RuntimeException('outer', previous: $mapped)))->toBe('40P01');
});

it('answers null when nothing in the chain has a state', function (): void {
    expect(SqlState::of(new RuntimeException('no state')))->toBeNull()
        ->and(SqlState::of(new PersonalDataWriteFailed('delete from contact_requests', null)))->toBeNull();
});
