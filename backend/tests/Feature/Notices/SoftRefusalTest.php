<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\NoticeKind;
use App\Events\Requests\RequestDeclined;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Requests\FinalizeDecline;
use App\Listeners\Notices\SendSoftRefusal;
use App\Services\Owner\OwnerPhone;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('queues the same soft refusal after finalizing a decline or a realtor mark', function (Status $status, ?string $reason): void {
    Queue::fake([SendBotNotice::class]);
    $request = NoticeFixtures::request();
    $request->ownerListing->forceFill(['phone' => OwnerPhone::stored('+998901234567')])->save();
    expect($request->ownerListing->fresh()->hasPhone())->toBeTrue();
    $this->freezeSecond();
    $request->update(['status' => $status, 'reason' => $reason, 'answered_at' => now(), 'undo_until' => now()->addMinutes(10)]);
    $job = (new FinalizeDecline($request->id, now()->timestamp))->withFakeQueueInteractions();

    $job->handle();
    $job->assertReleased();
    Queue::assertNothingPushed();

    $this->travel(10)->minutes();
    $job->handle();
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $notice) => $notice->kind === NoticeKind::RequestSoftRefusal
        && $notice->userId === $request->seeker_id);

    $bot = FakeBotApi::install();
    FakeListingSource::bind()->withItems([123401 => ['title' => 'Similar example']]);
    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestSoftRefusal);

    expect($bot->calls()[0][1]['text'])->toContain('Посмотрите похожие:', '123401. Similar example')
        ->not->toContain('риелтор', '+998901234567', '998901234567', '+998 90 123-45-67');
})->with([
    'decline' => [Status::Declined, null],
    'agent' => [Status::Agent, 'agent'],
]);

it('sends the no-results copy immediately when the source is down', function (): void {
    $bot = FakeBotApi::install();
    FakeListingSource::bind()->failure = new SourceUnavailable('down');
    $request = NoticeFixtures::request();
    $request->update(['status' => Status::Declined]);

    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestSoftRefusal)->assertNotReleased();

    expect($bot->calls()[0][1]['text'])->toContain('Новые квартиры — в приложении.');
});

it('sends no soft refusal for a late mark', function (): void {
    Queue::fake([SendBotNotice::class]);
    $request = NoticeFixtures::request();
    $request->update(['status' => Status::Agent, 'reason' => 'late']);

    RequestDeclined::dispatch($request->id, 'late');

    Queue::assertNothingPushed();
});

it('uses the no-results text for a successful empty feed', function (): void {
    $bot = FakeBotApi::install();
    FakeListingSource::bind()->withItems([]);
    $request = NoticeFixtures::request();
    $request->update(['status' => Status::Declined]);

    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestSoftRefusal);

    expect($bot->calls()[0][1]['text'])->toContain('Новые квартиры — в приложении.')
        ->not->toContain('Посмотрите похожие:');
});

it('queues the soft refusal listener on notifications', function (): void {
    Queue::fake();
    $request = NoticeFixtures::request();
    RequestDeclined::dispatch($request->id, null);

    Queue::assertPushedOn('notifications', CallQueuedListener::class,
        fn (CallQueuedListener $job): bool => $job->class === SendSoftRefusal::class);
});
