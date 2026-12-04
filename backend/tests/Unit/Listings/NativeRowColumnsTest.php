<?php

use App\Services\Listings\Native\NativeRow;

/*
 * WP-86: the mixed feed never reads what a seeker must not learn — `NativeRow::COLUMNS` selects neither the true point
 * nor the owner's number or its author key, so no presenter change can put them into an answer by mistake.
 */

it('selects neither the true point nor the owner\'s number or author key', function (string $column): void {
    expect(NativeRow::COLUMNS)->not->toContain($column);
})->with(['location', 'phone', 'phone_author_key', 'phone_consented_at']);

it('selects the shown point', function (): void {
    expect(NativeRow::COLUMNS)->toContain('shown_location');
});
