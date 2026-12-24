<?php

use App\Enums\ContactRequestStatus as Status;
use App\Enums\NoticeKind;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\ContactRequested;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\SendBotNotice;
use App\Models\ContactRequest;
use App\Services\Requests\RequestAnswers;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\FakeBotApi;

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

it('queues a flat-let notice for each of three cancelled requests', function (): void {
    Queue::fake();
    $first = NoticeFixtures::request();
    $second = ContactRequest::factory()->on($first->ownerListing)->status(Status::Cancelled)->create();
    $third = ContactRequest::factory()->on($first->ownerListing)->status(Status::Cancelled)->create();
    $first->update(['status' => Status::Cancelled]);
    $ids = [$first->id, $second->id, $third->id];

    RequestsCancelledByRent::dispatch($first->owner_listing_id, $ids);

    $queued = Queue::pushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::RequestFlatLet);
    expect($queued->pluck('subject')->all())->toEqualCanonicalizing($ids)
        ->and($queued->pluck('userId')->all())->toEqualCanonicalizing([$first->seeker_id, $second->seeker_id, $third->seeker_id]);
});

it('links the expired notice to the listing retry start parameter', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $request->update(['status' => Status::Expired]);
    NoticeFixtures::send($request->id, $request->seeker_id, NoticeKind::RequestExpired);

    expect($bot->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['url'])
        ->toBe('https://t.me/homi_test_bot?startapp=c_'.$request->listing_number);
});

it('shows the owner no contact a seeker wrote into his request, in the app or in the bot, and stores what he wrote', function (): void {
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $written = ['seeker_first_name' => 'Anna t.me/homi_test_user', 'move_in' => '1 декабря, @homi_test_user', 'message' => 'Звоните 9O 123 45 67 или _instagram.com/homi_test_user'];
    $request->update($written);

    Sanctum::actingAs($request->owner, ['app:read']);
    $this->getJson("/api/v1/owner/listings/{$request->owner_listing_id}/requests")->assertOk()
        ->assertJsonPath('data.0.name', 'Anna ***')
        ->assertJsonPath('data.0.move_in', '1 декабря, ***')
        ->assertJsonPath('data.0.message', 'Звоните +998 ** *** ** 67 или _***');

    NoticeFixtures::send($request->id, $request->owner_id);
    $text = $bot->calls()[0][1]['text'];

    expect($text)->toContain('1 декабря, ***')->toContain('+998 ** *** ** 67')
        ->not->toContain('homi_test_user')->not->toContain('instagram')->not->toContain('123 45')
        ->and($request->refresh()->only(array_keys($written)))->toBe($written);
});
