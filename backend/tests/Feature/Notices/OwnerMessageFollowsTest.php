<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\NoticeKind;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotNotice;
use App\Services\Requests\RequestAnswers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

it('edits the sent owner message after an answer through the Mini App and reads current state for late edits', function (): void {
    Queue::fake();
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);

    Sanctum::actingAs($request->owner, ['app:write']);
    $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => 'give'])->assertOk();
    $first = Queue::pushed(EditBotNotice::class)->sole();
    $this->travel(1)->seconds();
    NoticeFixtures::edit($first);
    expect($bot->calls()[1][1]['text'])->toContain('Номер дали');

    app(RequestAnswers::class)->answer($request->owner, $request->id, OwnerRequestAction::Undo);
    $this->travel(1)->seconds();
    NoticeFixtures::edit($first);
    expect($bot->calls()[2][1]['text'])->not->toContain('Номер дали')
        ->and($bot->calls()[2][1]['reply_markup']['inline_keyboard'][0][0]['text'])->toBe('Дать номер');
});

it('updates the owner copy when a request expires or is cancelled by rent', function (Status $status, string $copy): void {
    Queue::fake();
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $request->update(['status' => $status]);

    if ($status === Status::Expired) {
        RequestExpired::dispatch($request->id);
    } else {
        RequestsCancelledByRent::dispatch($request->owner_listing_id, [$request->id]);
    }

    $this->travel(1)->seconds();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());
    expect($bot->calls()[1][1]['text'])->toContain($copy)
        ->and($bot->calls()[1][1]['reply_markup']['inline_keyboard'])->toBe([]);
})->with([
    'expired' => [Status::Expired, 'Без ответа'],
    'rented' => [Status::Cancelled, 'Квартира сдана'],
]);

it('treats message is not modified as a successful owner edit', function (): void {
    Queue::fake();
    $bot = FakeBotApi::install()->answer('editMessageText', FakeBotApi::notModified());
    Log::spy();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $notice = BotNotice::query()->sole();
    $job = (new EditBotNotice($notice->id, $notice->user_id))->withFakeQueueInteractions();
    $this->travel(1)->seconds();
    $job->middleware()[1]->handle($job, static fn (EditBotNotice $job) => app()->call([$job, 'handle']));

    $job->assertNotReleased()->assertNotFailed();
    Log::shouldNotHaveReceived('warning', ['bot.notice.edit_refused', ['kind' => 'request_new', 'count' => 1]]);
    expect($bot->methods())->toBe(['sendMessage', 'editMessageText']);
});

it('gives the seeker one outcome per transition when a give is undone on a rented flat', function (): void {
    Queue::fake();
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    NoticeFixtures::send($request->id, $request->owner_id);
    $answers = app(RequestAnswers::class);
    $given = $answers->answer($request->owner, $request->id, OwnerRequestAction::Give);
    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestGiven, (string) $given->answered_at->timestamp);
    $request->ownerListing->update(['status' => OwnerListingStatus::Rented]);

    $answers->answer($request->owner, $request->id, OwnerRequestAction::Undo);

    expect($request->refresh()->status)->toBe(Status::Cancelled);
    $queued = Queue::pushed(SendBotNotice::class);
    expect($queued->pluck('kind')->all())->toBe([NoticeKind::RequestGiven, NoticeKind::RequestFlatLet]);
    $this->travel(1)->seconds();
    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestFlatLet);
    $this->travel(1)->seconds();
    $given = BotNotice::query()->where('kind', NoticeKind::RequestGiven)->sole();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class, fn (EditBotNotice $job) => $job->noticeId === $given->id)->sole());
    expect($bot->calls()[2][1]['text'])->toContain('уже сдали')
        ->and($bot->calls()[3][1]['text'])->toContain('Хозяин отменил ответ');
});

it('follows an answer committed while the pending owner message is being sent', function (): void {
    Queue::fake();
    $request = NoticeFixtures::request();
    $bot = FakeBotApi::install()->during('sendMessage', static function () use ($request): void {
        app(RequestAnswers::class)->answer($request->owner, $request->id, OwnerRequestAction::Give);
        Queue::assertNotPushed(EditBotNotice::class);
    });

    NoticeFixtures::send($request->id, $request->owner_id);
    $this->travel(1)->seconds();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());

    expect($bot->calls()[0][1]['text'])->not->toContain('Номер дали')
        ->and($bot->calls()[1][1]['text'])->toContain('Номер дали')
        ->and($bot->calls()[1][1]['message_id'])->toBe(1001);
});
