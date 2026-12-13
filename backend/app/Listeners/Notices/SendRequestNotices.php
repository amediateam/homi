<?php

namespace App\Listeners\Notices;

use App\Enums\ContactRequestStatus;
use App\Enums\NoticeKind;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestAnswered;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EditBotNotice;
use App\Models\ContactRequest;
use App\Services\Notices\NoticeDispatcher;
use App\Services\Notices\NoticeRenderer;
use App\Services\Notices\RequestBurst;

final readonly class SendRequestNotices
{
    public function __construct(private NoticeDispatcher $notices) {}

    public function handleRequested(ContactRequested $event): void
    {
        $request = ContactRequest::query()->whereHas('ownerListing')->find($event->requestId);
        if ($request === null) {
            return;
        }

        $hour = RequestBurst::hour($request->created_at);
        if (RequestBurst::individual($request, $hour)) {
            $this->notices->dispatch(NoticeKind::RequestNew, $request->id, $request->owner_id);

            return;
        }

        $this->notices->dispatch(NoticeKind::RequestMore, $request->owner_listing_id, $request->owner_id, $hour->format('YmdH'), $hour->addHour());
    }

    public function handleAnswered(RequestAnswered $event): void
    {
        if ($event->action !== OwnerRequestAction::Give) {
            return;
        }

        $request = ContactRequest::query()->find($event->requestId);
        if ($request?->status !== ContactRequestStatus::Given || ($occasion = NoticeRenderer::givenOccasion($request)) === null) {
            return;
        }

        $sent = NoticeRenderer::sentGiveToRefresh($request);
        if ($sent !== null) {
            EditBotNotice::dispatch($sent->id, $sent->pacingKey())->afterCommit();

            return;
        }

        $this->notices->dispatch(NoticeKind::RequestGiven, $request->id, $request->seeker_id, $occasion);
    }

    public function handleExpired(RequestExpired $event): void
    {
        $request = ContactRequest::query()->find($event->requestId);
        if ($request !== null) {
            $this->notices->dispatch(NoticeKind::RequestExpired, $request->id, $request->seeker_id);
        }
    }

    public function handleRent(RequestsCancelledByRent $event): void
    {
        foreach (ContactRequest::query()->whereKey($event->requestIds)->get(['id', 'seeker_id']) as $request) {
            $this->notices->dispatch(NoticeKind::RequestFlatLet, $request->id, $request->seeker_id);
        }
    }
}
