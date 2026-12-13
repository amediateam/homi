<?php

namespace Tests\Support\Bot;

use App\Enums\ContactRequestStatus as Status;
use App\Enums\Identity\BotChatState;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Requests\RequestAnswers;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\RequestFixtures;

final class RequestNoticeScene
{
    private ContactRequest $request;

    private int $edits = 0;

    public function run(string $action, int $viewer, string $locale): void
    {
        match ($action) {
            'new' => $this->newRequest($viewer, $locale),
            'edit' => $this->edit(),
            'given', 'rented', 'expired', 'refused' => $this->outcome($action, $viewer, $locale),
            default => throw new LogicException("Unknown request notice scene {$action}."),
        };
    }

    private function prepare(int $viewer, string $locale, bool $asOwner): void
    {
        config(['erasure.subject_key' => ErasureFixtures::KEY]);
        Queue::fake([SendBotNotice::class, EditBotNotice::class, FinalizeDecline::class]);
        $actor = User::factory()->telegram()->create([
            'telegram_user_id' => $viewer, 'bot_chat_state' => BotChatState::Active, 'language_code' => $locale,
        ]);
        $other = RequestFixtures::stranger();
        $listing = RequestFixtures::listing(['number' => 10000889], $asOwner ? $actor : $other);
        $this->request = ContactRequest::factory()->on($listing)->for($asOwner ? $other : $actor, 'seeker')->create();
    }

    private function newRequest(int $viewer, string $locale): void
    {
        $this->prepare($viewer, $locale, asOwner: true);
        ContactRequested::dispatch($this->request->id);
        $this->send();
    }

    private function outcome(string $action, int $viewer, string $locale): void
    {
        $this->prepare($viewer, $locale, asOwner: false);
        $request = $this->request;
        switch ($action) {
            case 'given':
                app(RequestAnswers::class)->answer($request->owner, $request->id, OwnerRequestAction::Give);
                break;
            case 'rented':
                $request->update(['status' => Status::Cancelled]);
                RequestsCancelledByRent::dispatch($request->owner_listing_id, [$request->id]);
                break;
            case 'expired':
                $request->update(['status' => Status::Expired]);
                RequestExpired::dispatch($request->id);
                break;
            case 'refused':
                FakeListingSource::bind()->withItems([123401 => ['title' => 'Alternative']]);
                $request->update(['status' => Status::Declined, 'answered_at' => now()]);
                (new FinalizeDecline($request->id, now()->timestamp))->handle();
                break;
        }
        $this->send();
    }

    private function send(): void
    {
        $job = Queue::pushed(SendBotNotice::class)->sole()->withFakeQueueInteractions();
        $job->middleware()[0]->handle($job, static fn () => app()->call([$job, 'handle']));
    }

    private function edit(): void
    {
        $job = Queue::pushed(EditBotNotice::class)[$this->edits++]->withFakeQueueInteractions();
        [$overlap, $pacer] = $job->middleware();
        $overlap->handle($job, static fn () => $pacer->handle($job, static fn () => app()->call([$job, 'handle'])));
    }
}
