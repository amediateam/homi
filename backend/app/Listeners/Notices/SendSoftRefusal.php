<?php

namespace App\Listeners\Notices;

use App\Enums\NoticeKind;
use App\Events\Requests\RequestDeclined;
use App\Models\ContactRequest;
use App\Services\Notices\NoticeDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;

final readonly class SendSoftRefusal implements ShouldQueue
{
    public function __construct(private NoticeDispatcher $notices) {}

    public function viaQueue(): string
    {
        return 'notifications';
    }

    public function handle(RequestDeclined $event): void
    {
        if ($event->reason === ContactRequest::REASON_LATE) {
            return;
        }

        $request = ContactRequest::query()->find($event->requestId, ['id', 'seeker_id']);
        if ($request !== null) {
            $this->notices->dispatch(NoticeKind::RequestSoftRefusal, $request->id, $request->seeker_id);
        }
    }
}
