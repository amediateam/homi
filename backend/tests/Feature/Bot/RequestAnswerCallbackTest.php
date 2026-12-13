<?php

use App\Enums\ContactRequestStatus as Status;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\BotNotice;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Bot\Conversation;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;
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

it('recovers delivery from a press of an unknown owner notice and edits that copy', function (bool $closed): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $notice = BotNotice::factory()->create(['user_id' => $request->owner_id, 'subject' => $request->id, 'status' => 'unknown']);
    if ($closed) {
        $request->update(['status' => Status::Given, 'undo_until' => now()->subSecond()]);
    }
    $conversation = new Conversation;
    $conversation->known()->pressData(CallbackCodec::encode('rq', $request->id, $closed ? 'ud' : 'gv'));
    if ($closed) {
        $conversation->expectAlert('bot.requests.answer_closed');
    } else {
        $conversation->expectSilent();
    }
    $conversation->expectNothing();

    expect($notice->refresh())->status->toBe('sent')->chat_id->toBe($request->owner->telegram_user_id);
    $bot = FakeBotApi::install();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());
    expect($bot->calls()[0][1]['message_id'])->toBe($notice->message_id)
        ->and($bot->calls()[0][1]['text'])->toContain('Номер дали');
})->with(['answer accepted' => false, 'closed window' => true]);

it('edits the owner notice after marking the seeker as a realtor', function (): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $conversation = new Conversation;
    NoticeFixtures::send($request->id, $request->owner_id);
    $conversation->captureNotices()->expectNew(null);
    $request->update(['status' => Status::Declined]);
    $conversation->pressData(CallbackCodec::encode('rq', $request->id, 'ra'))->expectSilent()->expectNothing();
    $bot = FakeBotApi::install();
    $this->travel(1)->seconds();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());

    expect($bot->calls()[0][1]['text'])->toContain('Отмечен как риелтор')
        ->and($bot->calls()[0][1]['reply_markup']['inline_keyboard'])->toBe([]);
});

it('limits request answer callbacks per user', function (): void {
    Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
    config(['bot.limits.interactive_per_minute' => 1]);
    $request = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID);
    $other = NoticeFixtures::request(UpdateFactory::FIRST_USER_ID + 1);
    $conversation = new Conversation;
    $conversation->known()->pressData(CallbackCodec::encode('rq', $request->id, 'gv'))->expectSilent();
    $conversation->pressData(CallbackCodec::encode('rq', $request->id, 'ud'))->expectToast('bot.common.slow_down');
    $conversation->as('B')->known()->pressData(CallbackCodec::encode('rq', $other->id, 'gv'))->expectSilent()->expectNothing();

    expect($request->refresh()->status)->toBe(Status::Given)->and($other->refresh()->status)->toBe(Status::Given);
});
