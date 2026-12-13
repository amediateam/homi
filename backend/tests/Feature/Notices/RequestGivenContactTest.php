<?php

use App\Enums\NoticeKind;
use App\Enums\OwnerRequestAction;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\BotListingMessage;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Services\Requests\RequestAnswers;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\Support\NoticeFixtures;
use Tests\Support\RequestFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('discloses only on press, removes an undone button, and sends a distinct message after giving again', function (): void {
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
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36($request->listing_number), 'ct');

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

    $answers->answer($listing->user, $request->id, OwnerRequestAction::Undo);
    $factory->post($factory->callback($data, $first->message_id))->assertOk();
    expect($bot->methods())->toBe(['sendMessage', 'answerCallbackQuery', 'sendMessage', 'answerCallbackQuery', 'editMessageReplyMarkup']);

    $again = $answers->answer($listing->user, $request->id, OwnerRequestAction::Give);
    expect($again->answered_at->timestamp)->toBeGreaterThan($given->answered_at->timestamp);

    $this->travel(1)->seconds();
    NoticeFixtures::edit(Queue::pushed(EditBotNotice::class)->sole());
    expect($bot->calls()[5][1]['text'])->toContain('Хозяин отменил ответ')
        ->and($bot->calls()[5][1]['reply_markup']['inline_keyboard'])->toBe([]);

    $this->travel(1)->seconds();
    NoticeFixtures::send($request->id, $seeker->id, NoticeKind::RequestGiven, (string) $again->answered_at->timestamp);
    $copies = BotNotice::query()->where('status', 'sent')->orderBy('occasion')->get();
    expect($copies)->toHaveCount(2)->and($copies[1]->message_id)->not->toBe($first->message_id);

    $factory->post($factory->callback($data, $copies[1]->message_id))->assertOk();
    expect(BotListingMessage::query()->where('origin', 'phone')->count())->toBe(2);
});
