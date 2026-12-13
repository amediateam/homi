<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\NoticeKind;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\SendBotNotice;
use App\Services\Requests\RequestAnswers;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NoticeFixtures;

it('dispatches each owner and seeker transition with internal identifiers', function (): void {
    Queue::fake();
    $request = NoticeFixtures::request();

    ContactRequested::dispatch($request->id);
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestNew && $job->userId === $request->owner_id);

    $given = app(RequestAnswers::class)->answer($request->owner, $request->id, OwnerRequestAction::Give);
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestGiven
        && $job->userId === $request->seeker_id && $job->occasion === (string) $given->answered_at->timestamp);

    $request->update(['status' => Status::Cancelled]);
    RequestsCancelledByRent::dispatch($request->owner_listing_id, [$request->id]);
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestFlatLet && $job->userId === $request->seeker_id);

    $request->update(['status' => Status::Expired]);
    RequestExpired::dispatch($request->id);
    Queue::assertPushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestExpired && $job->userId === $request->seeker_id);
});
