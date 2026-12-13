<?php

use App\Enums\ContactMode;
use App\Enums\NoticeKind;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerRequestAction;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotListingMessage;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Services\Listings\ContactService;
use App\Services\Listings\ListingOpens;
use App\Services\Requests\RequestAnswers;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Pennant\Feature;
use Tests\Support\NoticeFixtures;
use Tests\Support\RequestFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('discloses only on press without changing the notice or counting an open, and keeps the phone reply on undo', function (): void {
    config(['owner.public' => true, 'logging.default' => 'null']);
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Queue::fake([EditBotNotice::class, SendBotNotice::class]);
    $bot = FakeBotApi::install();
    $phone = '+998901234567';
    $seeker = RequestFixtures::seeker(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $listing = RequestFixtures::listing();
    $request = ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->create();
    $factory = (new UpdateFactory)->fromUser($seeker->telegram_user_id);
    $answers = app(RequestAnswers::class);
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36($request->listing_number), 'ct', $request->id);
    app(ListingOpens::class)->count($seeker, 123);

    $this->freezeSecond();
    $given = $answers->answer($listing->user, $request->id, OwnerRequestAction::Give);
    NoticeFixtures::send($request->id, $seeker->id, NoticeKind::RequestGiven, (string) $given->answered_at->timestamp);

    $first = BotNotice::query()->sole();
    expect($bot->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe($data)
        ->and($bot->calls()[0][1]['text'])->not->toContain($phone, '234567');
    $factory->post($factory->callback($data, $first->message_id))->assertOk();
    expect($bot->methods())->toBe(['sendMessage', 'answerCallbackQuery', 'sendMessage'])
        ->and($bot->calls()[2][1]['text'])->toContain('+998 90 123-45-67')
        ->and(BotListingMessage::query()->sole()->origin->value)->toBe('phone');

    expect(RateLimiter::attempts(ListingOpens::counter($seeker)))->toBe(1);

    $answers->answer($listing->user, $request->id, OwnerRequestAction::Undo);
    $listing->update(['contact_mode' => ContactMode::Phone]);
    $factory->post($factory->callback($data, $first->message_id))->assertOk();
    expect($bot->methods())->toBe(['sendMessage', 'answerCallbackQuery', 'sendMessage', 'answerCallbackQuery'])
        ->and(RateLimiter::attempts(ListingOpens::counter($seeker)))->toBe(1);

    $this->travel(1)->seconds();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());
    expect($bot->calls()[4][1]['text'])->toContain('Хозяин отменил ответ')
        ->and($bot->calls()[4][1]['reply_markup']['inline_keyboard'])->toBe([])
        ->and($bot->calls()[4][1]['message_id'])->toBe($first->message_id)
        ->and(BotListingMessage::query()->sole()->origin->value)->toBe('phone');
});

it('gives, undoes and gives again with the expected number of seeker messages', function (int $seconds, int $gives, int $copies): void {
    Queue::fake();
    $bot = FakeBotApi::install();
    $request = NoticeFixtures::request();
    $answers = app(RequestAnswers::class);
    $this->freezeSecond();
    $start = now()->toImmutable();
    $sent = 0;
    $edited = 0;
    for ($i = 0; $i < $gives; $i++) {
        $this->travelTo($start->addSeconds($seconds * $i));
        $given = $answers->answer($request->owner, $request->id, OwnerRequestAction::Give);
        expect($given->answered_at->timestamp)->toBe($start->timestamp + $seconds * $i);
        $jobs = Queue::pushed(SendBotNotice::class);
        if (isset($jobs[$sent])) {
            $job = $jobs[$sent++];
            $job->usePacedTelegramBot(new TelegramBot(app(TelegramClient::class)));
            app()->call([$job, 'handle']);
        }
        foreach (Queue::pushed(EditBotNotice::class)->slice($edited) as $edit) {
            $edit->usePacedTelegramBot(new TelegramBot(app(TelegramClient::class)));
            app()->call([$edit, 'handle']);
            $edited++;
        }

        if ($i < $gives - 1) {
            $answers->answer($request->owner, $request->id, OwnerRequestAction::Undo);
            foreach (Queue::pushed(EditBotNotice::class)->slice($edited) as $edit) {
                $edit->usePacedTelegramBot(new TelegramBot(app(TelegramClient::class)));
                app()->call([$edit, 'handle']);
                $edited++;
            }
            $calls = $bot->calls();
            expect(end($calls)[1]['text'])->toContain('Хозяин отменил ответ');
        }
    }

    $latest = BotNotice::query()->orderByDesc('occasion')->firstOrFail();
    $calls = $bot->calls();
    $last = end($calls);
    expect($sent)->toBe($copies)->and(BotNotice::query()->count())->toBe($copies)
        ->and($last[1]['text'])->toContain('Хозяин готов поговорить')
        ->and($last[1]['reply_markup']['inline_keyboard'][0][0]['text'])->toBe('📞 Показать номер');
    if ($gives > $copies) {
        expect($last[0])->toBe('editMessageText')->and($last[1]['message_id'])->toBe($latest->message_id);
    }
})->with([
    'same second re-edits the first' => [0, 2, 1],
    'one second later sends a second' => [1, 2, 2],
    'fourth give re-edits the third' => [1, 4, 3],
]);

it('leaves a notice alone when its listing is withdrawn and the card path would redraw', function (bool $legacy): void {
    config(['owner.public' => true, 'logging.default' => 'null']);
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Queue::fake([EditBotNotice::class, SendBotNotice::class]);
    $bot = FakeBotApi::install();
    $seeker = RequestFixtures::seeker(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $listing = RequestFixtures::listing();
    $request = ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->create();
    $given = app(RequestAnswers::class)->answer($listing->user, $request->id, OwnerRequestAction::Give);
    NoticeFixtures::send($request->id, $seeker->id, NoticeKind::RequestGiven, (string) $given->answered_at->timestamp);
    $listing->update(['status' => OwnerListingStatus::Paused]);

    $notice = BotNotice::query()->sole();
    if ($legacy) {
        $data = CallbackCodec::encode('cd', CallbackCodec::toBase36($request->listing_number), 'ct');
    } else {
        $data = $bot->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $notice->delete();
    }
    $factory = (new UpdateFactory)->fromUser($seeker->telegram_user_id);
    $factory->post($factory->callback($data, $notice->message_id))->assertOk();

    expect($bot->methods())->toBe(['sendMessage', 'answerCallbackQuery'])
        ->and(RateLimiter::attempts(ListingOpens::counter($seeker)))->toBe(0);
})->with(['current button after ledger pruning' => false, 'legacy button with its ledger' => true]);

it('discloses nothing to another user who presses a seeker\'s given button, even with the request given', function (ContactMode $mode): void {
    config(['owner.public' => true, 'logging.default' => 'null']);
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Queue::fake([EditBotNotice::class, SendBotNotice::class]);
    $bot = FakeBotApi::install();
    $seeker = RequestFixtures::seeker(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $stranger = RequestFixtures::seeker(['telegram_user_id' => UpdateFactory::FIRST_USER_ID + 1]);
    $listing = RequestFixtures::listing();
    $request = ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->create();
    $given = app(RequestAnswers::class)->answer($listing->user, $request->id, OwnerRequestAction::Give);
    NoticeFixtures::send($request->id, $seeker->id, NoticeKind::RequestGiven, (string) $given->answered_at->timestamp);
    $listing->update(['contact_mode' => $mode]);
    $notice = BotNotice::query()->sole();
    $data = $bot->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    $contacts = 0;
    app()->resolving(ContactService::class, function () use (&$contacts): void {
        $contacts++;
    });
    $factory = (new UpdateFactory)->fromUser($stranger->telegram_user_id);

    expect($data)->toBe(CallbackCodec::encode('cd', CallbackCodec::toBase36($request->listing_number), 'ct', $request->id));
    $factory->post($factory->callback($data, $notice->message_id))->assertOk();

    expect($bot->methods())->toBe(['sendMessage', 'answerCallbackQuery'])
        ->and($bot->calls()[1][1]['text'])->toBe(BotText::plain('stale.alert', [], 'ru'))
        ->and($bot->calls()[1][1]['text'])->not->toBe(BotText::plain('card.phone_unavailable', [], 'ru'))
        ->and($contacts)->toBe(0)
        ->and((string) json_encode($bot->calls()))->not->toContain('234567')
        ->and(BotListingMessage::query()->count())->toBe(0);
})->with(['request mode' => ContactMode::Request, 'phone mode, where the card has a phone' => ContactMode::Phone]);
