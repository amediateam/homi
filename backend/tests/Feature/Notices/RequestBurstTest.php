<?php

use App\Enums\ContactRequestStatus;
use App\Enums\NoticeKind;
use App\Events\Requests\ContactRequested;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('folds the sixth request into the hour-end notice and counts only pending overflow', function (bool $hasPending): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 08:15:00 UTC'));
    $first = NoticeFixtures::request();
    $listing = $first->ownerListing;
    ContactRequested::dispatch($first->id);

    for ($i = 2; $i <= 6; $i++) {
        $this->travel(1)->seconds();
        $last = ContactRequest::factory()->on($listing)->create();
        ContactRequested::dispatch($last->id);
    }

    expect(Queue::pushed(SendBotNotice::class, fn ($job) => $job->kind === NoticeKind::RequestNew))->toHaveCount(5);
    $more = Queue::pushed(SendBotNotice::class, fn ($job) => $job->kind === NoticeKind::RequestMore)->sole();
    expect($more->occasion)->toBe('2026121313')->and($more->delay->utc()->format('H:i'))->toBe('09:00');

    if (! $hasPending) {
        ContactRequest::query()->where('owner_listing_id', $listing->id)->update(['status' => ContactRequestStatus::Given]);
    }

    $this->travelTo($more->delay->utc());
    $bot = FakeBotApi::install();
    NoticeFixtures::send($listing->id, $listing->user_id, NoticeKind::RequestMore, $more->occasion);

    expect($bot->calls())->toHaveCount($hasPending ? 1 : 0);
    if ($hasPending) {
        expect($bot->calls()[0][1]['text'])->toContain('Ещё 1 отклик');
    } else {
        $stale = BotNotice::query()->where('kind', NoticeKind::RequestMore)->sole();
        expect($stale)->status->toBe('failed')->fail_reason->toBe('stale');
    }

    $next = ContactRequest::factory()->on($listing)->create();
    ContactRequested::dispatch($next->id);
    expect(Queue::pushed(SendBotNotice::class, fn ($job) => $job->kind === NoticeKind::RequestNew))->toHaveCount(6);
})->with(['pending' => true, 'already answered' => false]);
