<?php

use App\Models\ErasedSeekerLimit;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use Tests\Support\ErasureLockRace;

/*
 * A seeker and an owner who closed his flats to him erase their accounts at the same time. The seeker's erasure keeps the
 * owner's block for a while, so it needs the owner's row: whichever transaction holds it first, both erasures end at
 * their first attempt and no kept block names an owner who is gone.
 */

beforeEach(function (): void {
    $this->flag = sys_get_temp_dir().'/homi-erased-limit-'.bin2hex(random_bytes(16));
    $this->seeker = User::factory()->telegram()->create();
    $this->owner = User::factory()->create();
    OwnerSeekerBlock::factory()->create(['owner_id' => $this->owner->id, 'seeker_id' => $this->seeker->id]);
});

afterEach(function (): void {
    if (is_file($this->flag ?? '')) { // unset where the suite is skipped
        unlink($this->flag);
    }
});

it('ends both erasures and keeps no block of the erased owner', function (string $first): void {
    [$flag, $seekerId, $ownerId] = [$this->flag, $this->seeker->id, $this->owner->id];
    [$firstId, $secondId, $at] = $first === 'owner'
        ? [$ownerId, $seekerId, 'from "users" where "id" = ? limit 1 for update']
        : [$seekerId, $ownerId, 'insert into "erased_seeker_limits"'];

    $outcomes = concurrently([
        static fn (): array => ErasureLockRace::inOrder($firstId, holding: $flag, at: $at),
        static fn (): array => ErasureLockRace::inOrder($secondId, after: $flag),
    ]);

    expect($outcomes)->toBe([['erased', 1], ['erased', 1]])
        ->and(User::query()->whereKey([$seekerId, $ownerId])->count())->toBe(0)
        ->and(ErasedSeekerLimit::query()->count())->toBe(0);
})->with(['the owner first' => ['owner'], 'the seeker first' => ['seeker']]);
