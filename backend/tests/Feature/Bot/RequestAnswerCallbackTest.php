<?php

use App\Enums\ContactRequestStatus as Status;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Requests\FinalizeDecline;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Bot\Conversation;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\UpdateFactory;

it('routes each request answer through the real cabinet service with the switch off', function (string $code, Status $start, Status $end, ?string $reason): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    config(['owner.enabled' => false]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $request->update([
        'status' => $start,
        'answered_at' => $start === Status::Pending ? null : now(),
        'undo_until' => now()->addMinutes(5),
        'previous_status' => Status::Pending,
        'late_until' => now()->addDay(),
    ]);

    (new Conversation)->known()->pressData(CallbackCodec::encode('rq', $request->id, $code))->expectSilent()->expectNothing();

    expect($request->refresh()->status)->toBe($end)->and($request->reason)->toBe($reason);
})->with([
    'give' => ['gv', Status::Pending, Status::Given, null],
    'decline' => ['dc', Status::Pending, Status::Declined, null],
    'found' => ['rf', Status::Declined, Status::Declined, 'found'],
    'agent' => ['ra', Status::Declined, Status::Agent, 'agent'],
    'undo' => ['ud', Status::Given, Status::Pending, null],
    'late' => ['lt', Status::Given, Status::Agent, 'late'],
]);

it('refuses a forged or another owner request id', function (bool $forged): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    $request = NoticeFixtures::request();

    (new Conversation)->known()->pressData(CallbackCodec::encode('rq', $forged ? (string) Str::ulid() : $request->id, 'gv'))
        ->expectAlert('bot.stale.alert')->expectNothing();

    expect($request->refresh()->status)->toBe(Status::Pending);
})->with([true, false]);

it('alerts on a closed undo window and schedules the pressed copy to be refreshed', function (): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $conversation = new Conversation;
    NoticeFixtures::send($request->id, $request->owner_id);
    $conversation->captureNotices();
    $conversation->expectNew(null);
    $request->update(['status' => Status::Given, 'undo_until' => now()->subSecond()]);

    $conversation->pressData(CallbackCodec::encode('rq', $request->id, 'ud'))
        ->expectAlert('bot.requests.answer_closed')->expectNothing();

    expect($request->refresh()->status)->toBe(Status::Given);
    Queue::assertPushed(EditBotNotice::class, 1);
});
