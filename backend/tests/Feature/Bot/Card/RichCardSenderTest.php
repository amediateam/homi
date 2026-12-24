<?php

use App\Enums\CardStyle;
use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Telegram\ChatUnreachable;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Delivery\CardSender;
use App\Services\Delivery\CardSendResult;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\OutboxItem;
use App\Telegram\Client\Exceptions\ServerError;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarSending;
use Tests\Support\Bot\RichCards;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-66: `CardSender::send()` for a user whose card style is `rich`. Telegram fetches the photos from their addresses
 * here (`telegram.media.upload` off, as in production) unless a test says otherwise.
 */

beforeEach(function (): void {
    config(['telegram.media.upload' => false, 'brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    RichCards::choose($this->user);
});

it('sends one rich message with the first ten photos in their order and logs a rich copy', function (int $photos, ?string $block): void {
    RichCards::listing($photos);

    $result = RichCards::send($this->user);

    $rich = $this->api->calls()[0][1]['rich_message'];
    $types = array_column($rich['blocks'], 'type');

    expect($this->api->methods())->toBe(['sendRichMessage'])
        ->and(RichCards::media($rich))->toBe(array_slice(RichCards::photos($photos), 0, 10))
        ->and(array_values(array_intersect($types, ['photo', 'slideshow'])))->toBe($block === null ? [] : [$block])
        ->and($result->status)->toBe(CardSendResult::SENT)
        ->and(BotListingMessage::query()->sole()->only(['chat_id', 'message_id', 'listing_number', 'is_rich', 'is_photo', 'state']))->toBe([
            'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => $result->messageId, 'listing_number' => 100012,
            'is_rich' => true, 'is_photo' => false, 'state' => CardMessageState::Sent,
        ]);
    $this->api->assertNoViolations();
})->with([
    'no photo' => [0, null],
    'one' => [1, 'photo'],
    'ten' => [10, 'slideshow'],
    'twelve' => [12, 'slideshow'],
]);

it('sends a classic card without the switch or without the choice', function (CardStyle $style, bool $on): void {
    RichCards::choose($this->user, $style, $on);
    RichCards::listing();

    RichCards::send($this->user);

    expect($this->api->methods())->toBe(['sendPhoto'])
        ->and(BotListingMessage::query()->sole()->only(['is_rich', 'is_photo']))->toBe(['is_rich' => false, 'is_photo' => true]);
})->with([
    'rich chosen, the switch off' => [CardStyle::Rich, false],
    'classic chosen, the switch on' => [CardStyle::Classic, true],
]);

it('sends a rich card from every place that sends one', function (CardOrigin $origin): void {
    RichCards::listing();

    app(CardSender::class)->send($this->user, 100012, $origin, locale: 'ru');

    expect($this->api->methods())->toBe(['sendRichMessage'])
        ->and(BotListingMessage::query()->sole()->only(['origin', 'is_rich']))->toBe(['origin' => $origin, 'is_rich' => true]);
})->with(fn (): array => array_combine(array_column(CardOrigin::cards(), 'value'), array_map(static fn (CardOrigin $origin): array => [$origin], CardOrigin::cards())));

it('keeps the reply and the heading of a push', function (): void {
    RichCards::listing();

    app(CardSender::class)->send($this->user, 100012, CardOrigin::Instant, replyTo: 77, heading: '📡 Радар: <Центр> & парк', locale: 'ru');

    $sent = $this->api->calls()[0][1];
    expect($sent['reply_parameters'])->toBe(['message_id' => 77, 'allow_sending_without_reply' => true])
        ->and(RichCards::texts($sent['rich_message']))->toContain('📡 Радар: <Центр> & парк');
});

it('uploads the photos it can read and leaves out the others', function (): void {
    config(['telegram.media.upload' => true]);
    CardFixtures::media(['/2.jpg']);
    RichCards::listing(3);

    RichCards::send($this->user);

    $sent = $this->api->calls()[0][1];
    $media = RichCards::media($sent['rich_message']);

    expect($media)->toHaveCount(2)
        ->and($media)->each->toStartWith('attach://')
        ->and(array_map(static fn (string $item): ?string => $sent[substr($item, 9)] ?? null, $media))->toBe(['@file:photo.jpg', '@file:photo.jpg']);

    // The `file_id`s answered belong to the photos that went, not to the one left out.
    $photos = app(CardPhotoSource::class);
    expect(array_map($photos->cached(...), RichCards::photos(3)))->toBe(['photo-1001-1', null, 'photo-1001-2']);
});

it('sends a classic text card when no photo can be read, and a rich one without photos once they are known to be gone', function (): void {
    config(['telegram.media.upload' => true]);
    CardFixtures::media(['/stub/']);
    RichCards::listing(2);

    RichCards::send($this->user);
    RichCards::send($this->user);

    expect($this->api->methods())->toBe(['sendMessage', 'sendRichMessage'])
        ->and(RichCards::media($this->api->calls()[1][1]['rich_message']))->toBe([])
        ->and(BotListingMessage::query()->orderBy('id')->pluck('is_rich')->all())->toBe([false, true]);
});

it('sends the photos of the next card by the file ids of the last one', function (): void {
    RichCards::listing(2);

    RichCards::send($this->user);
    RichCards::send($this->user);

    expect(RichCards::media($this->api->calls()[1][1]['rich_message']))->toBe(['photo-1001-1', 'photo-1001-2']);
});

it('sends what an author wrote as plain text with his phone masked, wherever he wrote it (DEC-52)', function (): void {
    $phone = '+998 90 000 00 67';
    RichCards::listing(1, [
        'title' => "<b>Дом</b> & сад {$phone}",
        'place' => "<i>ЖК</i> & двор {$phone}",
        'facts' => [['key' => 'renovation', 'label' => 'Ремонт', 'value' => "<u>евро</u> & люкс {$phone}"]],
        'summary' => "Светлая <s>x</s> & тёплая {$phone}",
        'original' => ['text' => "Сдаю <code>дом</code> & сад\nЗвоните {$phone}", 'url' => 'https://t.me/stub_channel_a/4812', 'deleted' => false],
    ]);

    RichCards::send($this->user);

    $texts = RichCards::texts($this->api->calls()[0][1]['rich_message']);
    $masked = CardFixtures::MASKED;

    expect(preg_replace('/\D+/', '', implode(' ', $texts)))->not->toContain(CardFixtures::RAW_DIGITS)
        ->and($texts)
        ->toContain("<b>Дом</b> & сад {$masked} · аренда")
        ->toContain("Юнусабадский · <i>ЖК</i> & двор {$masked}")
        ->toContain("🛠 <u>евро</u> & люкс {$masked}")
        ->toContain("📝 Из объявления: Светлая <s>x</s> & тёплая {$masked}")
        ->toContain('Сдаю <code>дом</code> & сад')
        ->toContain("Звоните {$masked}");
    $this->api->assertNoViolations();
});

it('sends the classic card after a refused rich one, its cover from the address', function (bool $cached): void {
    RichCards::listing(2);

    if ($cached) {
        app(CardPhotoSource::class)->rememberSizes(RichCards::photos(2)[0], [['file_id' => 'cached-file']]);
    }

    $this->api->answer('sendRichMessage', RichCards::refused());

    $result = RichCards::send($this->user);

    expect($this->api->methods())->toBe(['sendRichMessage', 'sendPhoto'])
        ->and(RichCards::media($this->api->calls()[0][1]['rich_message'])[0])->toBe($cached ? 'cached-file' : RichCards::photos(2)[0])
        ->and($this->api->calls()[1][1]['photo'])->toBe(RichCards::photos(2)[0])
        ->and($result->status)->toBe(CardSendResult::SENT)
        ->and(BotListingMessage::query()->sole()->only(['message_id', 'is_rich', 'is_photo']))->toBe(['message_id' => $result->messageId, 'is_rich' => false, 'is_photo' => true]);
})->with(['fresh photos' => [false], 'a cached cover' => [true]]);

it('sends the listing as a classic card for an hour after a refusal, to every user, and other listings as rich ones', function (): void {
    $this->freezeTime();
    RichCards::listing(1);
    $other = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID + 1]);
    RichCards::choose($other);
    $this->api->answer('sendRichMessage', RichCards::refused());

    RichCards::send($this->user);
    RichCards::send($this->user);
    RichCards::send($other);
    RichCards::send($other, 100013);
    $this->travel(CardSender::RICH_REFUSED_SECONDS - 1)->seconds();
    RichCards::send($this->user);
    $this->travel(2)->seconds();
    RichCards::send($this->user);

    expect($this->api->methods())->toBe(['sendRichMessage', 'sendPhoto', 'sendPhoto', 'sendPhoto', 'sendRichMessage', 'sendPhoto', 'sendRichMessage']);
});

it('stays within the three calls of a radar push when Telegram refuses the rich card and its cover', function (): void {
    $this->travelTo(RadarSending::at('12:30:00'));
    RadarSending::configure();
    $user = RadarSending::user();
    RichCards::choose($user);
    $item = OutboxItem::fromModel(RadarSending::plan(RadarSending::radar($user), 100001));
    $this->api->answer('sendRichMessage', RichCards::refused())->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier'));

    $sent = app(RadarSender::class)->sendCard($user, $item);

    expect($this->api->methods())->toBe(['sendRichMessage', 'sendPhoto', 'sendMessage'])
        ->and($sent->messageId)->toBe($this->api->result(2)['message_id'])
        ->and(BotListingMessage::query()->sole()->only(['origin', 'is_rich', 'is_photo']))->toBe(['origin' => CardOrigin::Instant, 'is_rich' => false, 'is_photo' => false]);
});

it('tries no classic card for a user who blocked the bot', function (): void {
    Event::fake([ChatUnreachable::class]);
    RichCards::listing();
    $this->api->answer('sendRichMessage', FakeBotApi::blocked());

    $result = RichCards::send($this->user);

    expect($this->api->methods())->toBe(['sendRichMessage'])
        ->and($result->status)->toBe(CardSendResult::BLOCKED)
        ->and(BotListingMessage::query()->sole()->only(['message_id', 'is_rich', 'is_photo', 'state']))->toBe([
            'message_id' => null, 'is_rich' => true, 'is_photo' => false, 'state' => CardMessageState::Failed,
        ]);
    Event::assertDispatched(ChatUnreachable::class, fn (ChatUnreachable $event): bool => $event->userId === $this->user->id);
});

it('sends no second card after an unknown outcome: the first may have arrived', function (): void {
    RichCards::listing();
    $this->api->answer('sendRichMessage', FakeBotApi::serverError());

    expect(fn () => RichCards::send($this->user))->toThrow(ServerError::class);
    expect($this->api->methods())->toBe(['sendRichMessage'])
        ->and(BotListingMessage::query()->count())->toBe(0);
});

it('sends a withdrawn listing as a classic card', function (): void {
    RichCards::send($this->user, 100015);

    $this->api->assertNotSent('sendRichMessage');
    expect(BotListingMessage::query()->sole()->is_rich)->toBeFalse();
});

it('names the column is_rich only in the insert of a rich copy, so a classic card needs no migration', function (CardStyle $style, bool $named): void {
    RichCards::choose($this->user, $style);
    RichCards::listing();
    $inserts = [];
    DB::listen(static function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'bot_listing_messages')) {
            $inserts[] = str_contains($query->sql, 'is_rich');
        }
    });

    RichCards::send($this->user);

    expect($inserts)->toBe([$named]);
})->with(['classic' => [CardStyle::Classic, false], 'rich' => [CardStyle::Rich, true]]);
