<?php

use App\Console\Commands\Owner\OwnerAllowPhone;
use App\Console\Commands\Owner\OwnerDenyPhone;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * `owner:deny-phone` asks before it withdraws, and `owner:allow-phone` is its undo: the number leaves the deny list, the
 * listings it withdrew are named and come back one by one with `owner:restore`.
 */

const ALLOW_PHONE = '+998000172839';

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    Event::fake([OwnerListingPublished::class, OwnerListingWithdrawn::class]);
    Queue::fake([WritePublicPhotos::class]);
});

/**
 * Runs the command with the number on standard input, as a pipe gives it.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function pipePhone(Command $command, string $phone, array $options = []): array
{
    $stdin = fopen('php://memory', 'r+') ?: throw new LogicException('No memory stream.');
    fwrite($stdin, "{$phone}\nyes\n");
    rewind($stdin);
    $command->setLaravel(app());
    $input = new ArrayInput(['--stdin' => true, '--reason' => 'checked', '--by' => 'op', ...$options], $command->getDefinition());
    $input->setStream($stdin);
    $output = new BufferedOutput;

    return [$command->run($input, $output), $output->fetch()];
}

it('denies nothing unless the operator confirms the number of listings', function (): void {
    $listing = OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create();

    $this->artisan('owner:deny-phone', ['listing' => $listing->id, '--reason' => 'fraud', '--by' => 'op'])
        ->expectsConfirmation('Deny the number and withdraw 1 listing(s) with it?', 'no')
        ->expectsOutputToContain('Nothing changed.')->assertFailed();

    expect($listing->fresh()?->withdrawn_at)->toBeNull()
        ->and(OwnerPhoneDenial::query()->count())->toBe(0)
        ->and(OwnerModerationAction::query()->count())->toBe(0);
});

it('denies nothing without a terminal unless --force is given', function (): void {
    $listing = OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create();

    // `Artisan::call()` and not `artisan()`, whose mock answers for a terminal.
    $this->withoutMockingConsoleOutput();
    $deny = fn (array $options = []): int => Artisan::call('owner:deny-phone', ['listing' => $listing->id, '--reason' => 'fraud', '--by' => 'op', '--no-interaction' => true, ...$options]);

    expect($deny())->toBe(1)->and(Artisan::output())->toContain('Nothing changed.');
    [$code, $output] = pipePhone(app(OwnerDenyPhone::class), ALLOW_PHONE);
    expect($code)->toBe(1)->and($output)->toContain('withdraw 1 listing(s)')->toContain('needs --force')
        ->and(OwnerPhoneDenial::query()->count())->toBe(0)
        ->and($listing->fresh()?->withdrawn_at)->toBeNull();

    expect($deny(['--force' => true]))->toBe(0)
        ->and($listing->fresh()?->withdrawn_at)->not->toBeNull();
});

it('takes a number off the deny list, names what stays down with its reason, and lets owner:restore bring it back', function (): void {
    $denied = OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create(['number' => 10000401]);
    $fraud = OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create(['number' => 10000402, 'withdrawn_at' => now(), 'withdraw_reason' => 'fraud']);
    OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create(['number' => 10000403, 'withdrawn_at' => now(), 'withdraw_reason' => 'old', 'purged_at' => now()]);
    OwnerListing::factory()->active()->withPhone('+998000283941')->create(['number' => 10000404, 'withdrawn_at' => now(), 'withdraw_reason' => 'other']);
    $rejected = OwnerListing::factory()->withPhone(ALLOW_PHONE)->create(['status' => 'rejected', 'reject_reason' => 'denied']);
    $limited = OwnerListing::factory()->withPhone(ALLOW_PHONE)->create(['status' => 'rejected', 'reject_reason' => 'limit']);
    $restore = fn () => $this->artisan('owner:restore', ['listing' => $denied->id, '--reason' => 'a mistake', '--by' => 'op'])
        ->expectsConfirmation("Restore the listing {$denied->id} (number 10000401)?", 'yes');

    $this->artisan('owner:deny-phone', ['listing' => $denied->id, '--reason' => 'fraud', '--by' => 'op', '--force' => true])->assertSuccessful();
    $restore()->expectsOutputToContain('on the deny list')->assertFailed();

    $this->artisan('owner:allow-phone', ['listing' => '10000401', '--reason' => 'checked 00 017 28 39', '--by' => 'op2'])
        ->expectsOutputToContain('Still withdrawn, bring each back with owner:restore: 10000401 (deny_phone), 10000402 (fraud).')
        ->expectsOutputToContain("Drafts still rejected, return each with owner:release: {$rejected->id}.")
        ->doesntExpectOutputToContain($limited->id)
        ->doesntExpectOutputToContain('0172839')
        ->assertSuccessful();

    expect(OwnerPhoneDenial::query()->count())->toBe(0)
        ->and($denied->fresh()?->withdrawn_at)->not->toBeNull()
        ->and($rejected->fresh()?->status->value)->toBe('rejected')
        ->and(OwnerModerationAction::query()->where('action', 'allow_phone')->sole()->only(['owner_listing_id', 'by']))
        ->toBe(['owner_listing_id' => $denied->id, 'by' => 'op2']);
    Event::assertNotDispatched(OwnerListingPublished::class);

    $restore()->assertSuccessful();
    expect($denied->fresh()?->withdrawn_at)->toBeNull()
        ->and($fraud->fresh()?->withdrawn_at)->not->toBeNull();
});

it('allows a number read from standard input, whose listings may be purged, and prints no digit of it', function (): void {
    pipePhone(app(OwnerDenyPhone::class), ALLOW_PHONE, ['--force' => true]);
    expect(OwnerPhoneDenial::query()->count())->toBe(1);

    [$code, $output] = pipePhone(app(OwnerAllowPhone::class), '+998 00 017-28-39');

    expect($code)->toBe(0)->and($output)->toContain('off the deny list')->not->toContain('28-39')->not->toContain('2839')
        ->and(OwnerPhoneDenial::query()->count())->toBe(0);
});

it('changes and records nothing for a number that is not denied, a listing without one, or without who and why', function (array $options, string $why): void {
    $listing = OwnerListing::factory()->active()->withPhone(ALLOW_PHONE)->create();
    OwnerPhoneDenial::factory()->create();

    $this->artisan('owner:allow-phone', ['listing' => $listing->id, '--reason' => 'checked', '--by' => 'op', ...$options])
        ->expectsOutputToContain($why)->assertFailed();

    expect(OwnerPhoneDenial::query()->count())->toBe(1)->and(OwnerModerationAction::query()->count())->toBe(0);
})->with([
    'not denied' => [[], 'not on the deny list'],
    'an unknown listing' => [['listing' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'No number to allow'],
    'no reason' => [['--reason' => ' '], 'Give --reason and --by.'],
    'no operator' => [['--by' => null], 'Give --reason and --by.'],
]);
