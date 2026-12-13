<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EditBotNotice;
use App\Services\Requests\RequestAnswers;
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
