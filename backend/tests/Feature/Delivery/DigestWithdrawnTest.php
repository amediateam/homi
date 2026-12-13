<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\RadarMode;
use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Services\Delivery\DigestComposer;
use App\Telegram\Rendering\Html;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\RadarSending;

beforeEach(function (): void {
    $this->travelTo(RadarSending::at('18:00:00'));
    $this->api = RadarSending::bot();
    $this->user = RadarSending::user();
    $this->radar = RadarSending::radar($this->user, RadarMode::Digest);
    RadarSending::settings($this->user, ['digest_hours' => [19]]);
});

it('writes the exact sent digest snapshot alongside its logged copies', function (): void {
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);

    $snapshot = BotDigestSnapshot::query()->sole();
    $params = $this->api->calls()[0][1];
    $copies = BotListingMessage::query()->get();
    $rendered = DigestComposer::renderSnapshot($snapshot->body, $snapshot->locale, []);

    expect($snapshot->user_id)->toBe($this->user->id)
        ->and($snapshot->chat_id)->toBe((int) $this->user->telegram_user_id)
        ->and($snapshot->message_id)->toBe($this->api->result(0)['message_id'])
        ->and($copies->pluck('message_id')->unique()->all())->toBe([$snapshot->message_id])
        ->and(array_column($snapshot->body['rows'], 'number'))->toEqualCanonicalizing([100001, 100002])
        ->and($rendered)->toBe(['text' => $params['text'], 'keyboard' => $params['reply_markup']]);
});

it('coalesces two withdrawals, preserving the remainder of the digest and removing both buttons', function (): void {
    foreach ([100001, 100002, 100003] as $number) {
        RadarSending::plan($this->radar, $number);
    }
    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);
    Queue::fake([EditDigestWithdrawn::class]);

    ListingWithdrawn::dispatch(100001, 'source');
    ListingWithdrawn::dispatch(100002, 'takedown');

    Queue::assertPushed(EditDigestWithdrawn::class, 1);
    $job = Queue::pushed(EditDigestWithdrawn::class)->sole();
    expect($job->delay->timestamp)->toBe(now()->addMinute()->timestamp)
        ->and(BotListingMessage::query()->where('state', CardMessageState::WithdrawPending)->count())->toBe(2);
    $this->travel(1)->minutes();

    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditDigestWithdrawn $job) => $job->handle());

    expect($this->api->methods())->toBe(['sendMessage', 'editMessageText'])
        ->and(BotListingMessage::query()->where('state', CardMessageState::EditedWithdrawn)->count())->toBe(2);
    $params = $this->api->calls()[1][1];
    expect(substr_count($params['text'], '🚫 снято'))->toBe(2)
        ->and($params['reply_markup']['inline_keyboard'])->toHaveCount(1)
        ->and($params['reply_markup']['inline_keyboard'][0])->toHaveCount(1)
        ->and($params['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toContain(base_convert('100003', 10, 36));
});

it('finishes an old digest with no snapshot without a Telegram request', function (): void {
    $copy = BotListingMessage::factory()->for($this->user)->create(['origin' => CardOrigin::Digest, 'is_photo' => false]);
    Queue::fake([EditDigestWithdrawn::class]);

    ListingWithdrawn::dispatch($copy->listing_number, 'source');
    Queue::pushed(EditDigestWithdrawn::class)->sole()->handle();

    $this->api->assertNothingSent();
    expect($copy->refresh()->state)->toBe(CardMessageState::EditFailed);
});

it('keeps a withdrawal that arrives while the first edit is in flight', function (): void {
    RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);
    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);
    $this->travel(1)->minutes();
    Queue::fake([EditDigestWithdrawn::class]);
    ListingWithdrawn::dispatch(100001, 'source');
    $job = Queue::pushed(EditDigestWithdrawn::class)->sole()->withFakeQueueInteractions();
    (new UniqueLock(app(Repository::class)))->release($job);
    $this->api->during('editMessageText', fn () => ListingWithdrawn::dispatch(100002, 'source'));
    $job->middleware()[1]->handle($job, fn (EditDigestWithdrawn $job) => $job->handle());

    expect(BotListingMessage::query()->where('listing_number', 100002)->sole()->state)->toBe(CardMessageState::WithdrawPending);

    Queue::assertPushed(EditDigestWithdrawn::class, 2);
    $this->travel(1)->minutes();
    $next = Queue::pushed(EditDigestWithdrawn::class)->last()->withFakeQueueInteractions();
    $next->middleware()[1]->handle($next, fn (EditDigestWithdrawn $job) => $job->handle());

    expect($this->api->methods())->toBe(['sendMessage', 'editMessageText', 'editMessageText'])
        ->and(substr_count($this->api->calls()[2][1]['text'], '🚫 снято'))->toBe(2);
});

it('prunes snapshots at the same cutoff as the copies and drops them when their user is erased', function (): void {
    $old = BotDigestSnapshot::factory()->for($this->user)->create(['created_at' => now()->subDays(31)]);
    $recent = BotDigestSnapshot::factory()->for($this->user)->create(['created_at' => now()->subDays(29)]);

    $this->artisan('radar:prune')->assertSuccessful();

    expect($old->fresh())->toBeNull()->and($recent->fresh())->not->toBeNull();

    $this->user->delete();
    expect($recent->fresh())->toBeNull();
});

it('keeps the full row list when a withdrawal notice is longer than the original row', function (): void {
    $rows = [['number' => 100001, 'html' => '1. x']];
    foreach (range(2, 28) as $index) {
        $prefix = $index.'. ';
        $rows[] = ['number' => 100000 + $index, 'html' => $prefix.str_repeat('x', 150 - strlen($prefix))];
    }
    $body = ['header' => '<b>Header</b>', 'rows' => $rows, 'headings' => [], 'footer' => 'More', 'keyboard' => []];

    $original = DigestComposer::renderSnapshot($body, 'uz', [])['text'];
    $edited = DigestComposer::renderSnapshot($body, 'uz', [100001 => true])['text'];

    expect(Html::length($original))->toBeLessThan(Html::TEXT_LIMIT)
        ->and(Html::length($edited))->toBe(Html::TEXT_LIMIT)
        ->and($edited)->toContain('1. 🚫 olib tashlandi', '28. ')
        ->and($edited)->toEndWith("\nMore");
});

it('shows an edit_failed row withdrawn in the re-render with both buttons gone', function (): void {
    foreach ([100001, 100002, 100003] as $number) {
        RadarSending::plan($this->radar, $number);
    }
    $this->travelTo(RadarSending::at('19:00:00'));
    RadarSending::deliver($this->user);
    BotListingMessage::query()->where('listing_number', 100001)->update(['state' => CardMessageState::EditFailed]);
    Queue::fake([EditDigestWithdrawn::class]);

    ListingWithdrawn::dispatch(100002, 'source');
    $job = Queue::pushed(EditDigestWithdrawn::class)->sole();
    $this->travel(1)->minutes();
    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditDigestWithdrawn $job) => $job->handle());

    $params = $this->api->calls()[1][1];
    expect($this->api->methods())->toBe(['sendMessage', 'editMessageText'])
        ->and(substr_count($params['text'], '🚫 снято'))->toBe(2)
        ->and($params['reply_markup']['inline_keyboard'])->toHaveCount(1)
        ->and($params['reply_markup']['inline_keyboard'][0])->toHaveCount(1)
        ->and($params['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toContain(base_convert('100003', 10, 36));
});
