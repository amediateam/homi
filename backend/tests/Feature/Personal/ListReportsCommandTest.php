<?php

use App\Enums\Personal\ReportDetail;
use App\Enums\Personal\ReportReason;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\OwnerListing;
use App\Models\User;
use App\Models\VoteDecision;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\TakedownListingSource;
use App\Services\Personal\VoteService;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

/*
 * `reports:list`: a `fraud` or `wrong_data` report of a legacy listing changes nothing by itself, so an operator reads
 * it here, by listing and without the voters. `fraud_reports_total` counts the new fraud reports for the daily look.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 08:00:00', 'UTC'));
    config(['brand.bot_username' => 'homi_test_bot']);
    $this->columns = ['Listing', 'Reports', 'Voters', 'Weight', 'First (UTC)', 'Last (UTC)', 'Taken down', 'Link'];
});

it('groups the live reports by listing: reasons, details, distinct voters, weight, times, takedown and link', function (): void {
    [$one, $two, $three] = User::factory()->count(3)->create()->all();
    ListingVote::factory()->for($one)->create(['listing_number' => 100012, 'reason' => 'fraud', 'weight' => '1.50', 'created_at' => now()->subDays(3)]);
    ListingVote::factory()->for($one)->create(['listing_number' => 100012, 'reason' => 'wrong_data', 'detail' => 'price', 'weight' => '1.50', 'created_at' => now()->subDays(2)]);
    ListingVote::factory()->for($two)->create(['listing_number' => 100012, 'reason' => 'fraud', 'weight' => '1.00', 'created_at' => now()->subHour()]);
    ListingVote::factory()->for($three)->create(['listing_number' => 100013, 'reason' => 'wrong_data', 'detail' => 'photos', 'created_at' => now()->subDay()]);
    ListingVote::factory()->for($three)->create(['listing_number' => 10000601, 'reason' => 'fraud', 'created_at' => now()->subDays(2)]);
    OwnerListing::factory()->active()->create(['number' => 10000601, 'held_at' => now(), 'hold_reason' => 'moderator']);
    ListingMark::factory()->create(['listing_number' => 100013, 'rented_at' => null, 'taken_down_at' => now()]);
    // Left out: withdrawn, and older than the window.
    ListingVote::factory()->create(['listing_number' => 100014, 'reason' => 'fraud', 'withdrawn_at' => now()]);
    ListingVote::factory()->create(['listing_number' => 100015, 'reason' => 'fraud', 'created_at' => now()->subDays(8)]);

    $this->artisan('reports:list')->expectsTable($this->columns, [
        ['100012', 'fraud 2, wrong_data 1 (price 1)', '2', '4.00', '2026-12-22 08:00', '2026-12-25 07:00', 'no', 'https://t.me/homi_test_bot?startapp=l_100012'],
        ['100013', 'wrong_data 1 (photos 1)', '1', '1.00', '2026-12-24 08:00', '2026-12-24 08:00', 'yes', 'https://t.me/homi_test_bot?startapp=l_100013'],
        ['10000601', 'fraud 1', '1', '1.00', '2026-12-23 08:00', '2026-12-23 08:00', 'on hold', 'https://t.me/homi_test_bot?startapp=l_10000601'],
    ])->assertSuccessful();
});

it('narrows the list by reason, voters and days', function (array $options, array $listings): void {
    [$one, $two] = User::factory()->count(2)->create()->all();
    foreach ([$one, $two] as $user) {
        ListingVote::factory()->for($user)->create(['listing_number' => 100021, 'reason' => 'fraud']);
    }
    // One person with two reasons is one voter.
    ListingVote::factory()->for($one)->create(['listing_number' => 100022, 'reason' => 'rented']);
    ListingVote::factory()->for($one)->create(['listing_number' => 100022, 'reason' => 'wrong_data']);
    ListingVote::factory()->for($one)->create(['listing_number' => 100023, 'reason' => 'fraud', 'created_at' => now()->subDays(20)]);

    Artisan::call('reports:list', $options);
    preg_match_all('/^\| (\d+)/m', Artisan::output(), $found);

    expect($found[1])->toEqualCanonicalizing($listings);
})->with([
    'fraud only' => [['--reason' => 'fraud'], ['100021']],
    'two voters' => [['--min' => '2'], ['100021']],
    'thirty days' => [['--days' => '30'], ['100021', '100022', '100023']],
]);

it('leaves out the votes an operator judged with a release, of the listing and of the author, and lists the ones after it', function (): void {
    $key = 'phone:0123456789abcdef0123456789abcdef';
    foreach ([['subject' => '10000611', 'reason' => 'fraud'], ['subject_type' => 'author', 'subject' => $key, 'reason' => 'agent']] as $release) {
        VoteDecision::factory()->create([...$release, 'outcome' => 'released', 'created_at' => now()->subHours(2)]);
    }
    VoteDecision::factory()->create(['subject' => '10000612', 'reason' => 'fraud', 'outcome' => 'marked', 'created_at' => now()]);
    ListingVote::factory()->create(['listing_number' => 10000611, 'reason' => 'fraud', 'created_at' => now()->subHours(3)]);
    ListingVote::factory()->create(['listing_number' => 10000611, 'reason' => 'wrong_data', 'created_at' => now()->subHours(3)]);
    ListingVote::factory()->create(['listing_number' => 100031, 'reason' => 'agent', 'author_key' => $key, 'created_at' => now()->subHours(3)]);
    ListingVote::factory()->create(['listing_number' => 100032, 'reason' => 'agent', 'author_key' => $key, 'created_at' => now()->subHour()]);
    ListingVote::factory()->create(['listing_number' => 10000612, 'reason' => 'fraud', 'created_at' => now()->subHours(3)]);

    Artisan::call('reports:list');
    preg_match_all('/^\| (\d+)\s*\| (.+?)\s*\|/m', Artisan::output(), $found, PREG_SET_ORDER);

    expect(array_map(fn (array $row): string => "{$row[1]}: {$row[2]}", $found))
        ->toEqualCanonicalizing(['10000611: wrong_data 1', '100032: agent 1', '10000612: fraud 1']);
});

it('shows a listing merged after the takedown of its survivor as taken down', function (): void {
    ListingRef::factory()->create(['listing_number' => 100041]);
    ListingRef::factory()->create(['listing_number' => 100042, 'merged_into' => 100041]);
    ListingRef::factory()->create(['listing_number' => 100043]);
    ListingMark::factory()->create(['listing_number' => 100041, 'rented_at' => null, 'taken_down_at' => now()]);
    foreach ([100042, 100043] as $number) {
        ListingVote::factory()->create(['listing_number' => $number, 'reason' => 'fraud']);
    }

    Artisan::call('reports:list');
    preg_match_all('/^\| (\d+) .*\| (yes|on hold|no)\s*\|/m', Artisan::output(), $found);

    expect(array_combine($found[1], $found[2]))->toEqual(['100042' => 'yes', '100043' => 'no'])
        ->and(TakedownListingSource::isTakenDown(100042))->toBeTrue();
});

it('prints no voter and no author', function (): void {
    $voter = User::factory()->telegram()->create(['id' => 7654321, 'telegram_user_id' => 700300412]);
    ListingVote::factory()->for($voter)->create(['listing_number' => 100041, 'reason' => 'agent', 'author_key' => 'phone:feedfacefeedfacefeedfacefeedface', 'source_channel' => 'some_channel']);

    Artisan::call('reports:list');

    expect(Artisan::output())->toContain('100041')->not->toContain('7654321')->not->toContain('700300412')
        ->not->toContain('feedface')->not->toContain('some_channel');
});

it('refuses an option it cannot read, and says when nothing matches', function (): void {
    foreach ([['--days' => '0'], ['--days' => '366'], ['--days' => 'week'], ['--min' => '0'], ['--reason' => 'scam']] as $options) {
        $this->artisan('reports:list', $options)->expectsOutputToContain(array_key_first($options).' is')->assertFailed();
    }

    $this->artisan('reports:list')->expectsOutputToContain('No report matches in the last 7 days.')->assertSuccessful();
});

it('counts each new fraud report once, of a legacy and of a native listing, and no other reason', function (): void {
    $user = User::factory()->create();
    $votes = app(VoteService::class);

    foreach ([100051, 100051, 10000651] as $number) {
        $votes->report($user, new ListingPointer($number, null, null), ReportReason::Fraud);
    }
    $votes->report($user, new ListingPointer(100052, null, null), ReportReason::WrongData, ReportDetail::Price);

    expect(app(BotMetrics::class)->read('fraud_reports_total'))->toBe(['_' => 2]);
});
