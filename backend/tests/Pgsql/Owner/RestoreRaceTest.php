<?php

use App\Events\Owner\OwnerListingWithdrawn;
use App\Models\ListingMark;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerModeration;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\OwnerBlockRace;

/*
 * A restore of a withdrawn listing against another takedown of its number, which is marked already, with the audit row
 * of `delivery:withdraw` (the command refuses such a number today, the rows of earlier releases stay): both lock the
 * mark's row, so whichever goes first, the takedown on record holds and the number stays hidden.
 */

beforeEach(function (): void {
    Queue::fake();
    Event::fake([OwnerListingWithdrawn::class]);
    $this->flag = sys_get_temp_dir().'/homi-restore-'.bin2hex(random_bytes(16));
    $this->listing = OwnerListing::factory()->active()->create();
    app(OwnerModeration::class)->withdraw($this->listing, 'fraud', 'op');
});

afterEach(function (): void {
    if (is_file($this->flag ?? '')) { // unset where the suite is skipped
        unlink($this->flag);
    }
});

it('refuses a restore while a takedown of the number is under way', function (): void {
    [$id, $number, $flag] = [$this->listing->id, (int) $this->listing->number, $this->flag];

    $answers = concurrently([
        static fn (): int|string => OwnerBlockRace::takeDown($number, holding: $flag, after: null),
        static fn (): string => OwnerBlockRace::restore($id, holding: null, after: $flag),
    ]);

    expect($answers[0])->toBe(0)
        ->and($answers[1])->toContain('delivery:withdraw')
        ->and(ListingMark::query()->findOrFail($number)->taken_down_at)->not->toBeNull()
        ->and($this->listing->refresh()->withdrawn_at)->not->toBeNull();
});

it('takes the number down again when the takedown waited for a restore', function (): void {
    [$id, $number, $flag] = [$this->listing->id, (int) $this->listing->number, $this->flag];

    $answers = concurrently([
        static fn (): string => OwnerBlockRace::restore($id, holding: $flag, after: null),
        static fn (): int|string => OwnerBlockRace::takeDown($number, holding: null, after: $flag),
    ]);

    expect($answers)->toBe(['restored', 0])
        ->and(ListingMark::query()->findOrFail($number)->taken_down_at)->not->toBeNull();
});
