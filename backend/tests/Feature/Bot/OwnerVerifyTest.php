<?php

use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\OwnerVerification;
use App\Models\User;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 3 (BOT-018, BOT-075 … BOT-077; BR-BOT-005, BR-BOT-081; SEC-REQ-011, SEC-REQ-036): `/owner` sends
 * the intro with the bot's only reply keyboard and opens the conversation `Owner` waiting for `contact`; the sender's
 * own contact stores the keyed hash and answers TXT-BOT-078 with the reply keyboard removed; a contact that is not the
 * sender's own — forwarded, without `user_id`, another user's, sent through an inline bot (S17) — is refused and
 * stores nothing; a contact in a group gets nothing; `Отмена` answers TXT-BOT-077, also after the conversation expired
 * (R1). A contact is stored only while the conversation awaits it: outside it, the sender's own contact opens the owner
 * check and stores nothing (S6). The row keeps the consent version of the intro (S7). Decision L4: while the intro is open, a typed text — a typed phone number
 * included — and a voice reach the owner input, not WP-55's query (no `ParseUserQuery`, no «скоро»), with radars on
 * and off; without the conversation the same text is a query (the control). The no-trace check of a contact is
 * `OwnerContactNoTraceTest`.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'telegram.phone_hmac_pepper' => str_repeat('k', 32)]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

function ownerVerifyUser(): User
{
    return User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();
}

function ownerVerifyStore(): ConversationStore
{
    return ConversationStore::for(ownerVerifyUser()->id);
}

/** @return array{0: string, 1: array<string, mixed>} the `sendMessage` of a text with the reply keyboard removed */
function ownerVerifyRemoved(string $html): array
{
    return ['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => $html, 'parse_mode' => 'HTML', 'reply_markup' => ['remove_keyboard' => true]]];
}

function ownerVerifyVerified(string $locale = 'ru'): string
{
    return BotText::get('owner.verified', [], $locale)."\n\n".BotText::get('owner.no_listings', [], $locale);
}

it('sends the intro with the reply keyboard that requests the contact, and waits for it', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/owner'))->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', [
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('owner.intro', [], $locale),
        'parse_mode' => 'HTML',
        'reply_markup' => [
            'keyboard' => [
                [['text' => BotText::plain('owner.share_number', [], $locale), 'request_contact' => true]],
                [['text' => BotText::plain('owner.cancel', [], $locale)]],
            ],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ],
    ]]])
        ->and(ownerVerifyStore()->current()?->kind)->toBe(ConversationKind::Owner)
        ->and(ownerVerifyStore()->current()?->awaiting)->toBe('contact');
    $this->api->assertNoViolations();
})->with(['ru', 'uz', 'en']);

it('verifies the sender\'s own contact: TXT-BOT-078, the reply keyboard removed, one row with the keyed hash, the conversation over', function (): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();

    $this->factory->post($this->factory->contact())->assertOk();

    $row = OwnerVerification::query()->sole();
    expect(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(ownerVerifyVerified())])
        ->and($row->user_id)->toBe(ownerVerifyUser()->id)
        ->and($row->phone_hmac)->toBe(PhoneHmac::of(UpdateFactory::PHONE))
        ->and($row->consent_version)->toBe('2026-12-12')
        ->and($row->consent_version)->toBe(config('bot.owner_consent_version'))
        ->and(ownerVerifyStore()->current())->toBeNull();
    $this->api->assertNoViolations();
});

it('stores no contact outside the owner conversation: the sender\'s own opens the owner check with its keyboard (S6)', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->contact())->assertOk();

    $calls = $this->api->calls();
    expect(array_column($calls, 0))->toBe(['sendMessage'])
        ->and($calls[0][1]['text'])->toBe(BotText::get('owner.intro', [], $locale))
        ->and($calls[0][1]['reply_markup']['keyboard'][0][0])->toBe(['text' => BotText::plain('owner.share_number', [], $locale), 'request_contact' => true])
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(ownerVerifyStore()->current()?->kind)->toBe(ConversationKind::Owner)
        ->and(ownerVerifyStore()->current()?->awaiting)->toBe('contact');

    $factory->post($factory->contact())->assertOk();

    expect(OwnerVerification::query()->count())->toBe(1);
})->with(['ru', 'uz', 'en']);

it('stores nothing when the update of an own contact outside the conversation is retried after its intro failed (S6)', function (): void {
    config(['telegram.http.retries' => 0]);
    Queue::fake([ProcessTelegramUpdateJob::class]);
    $this->api->answer('sendMessage', FakeBotApi::serverError());
    $contact = $this->factory->contact();
    $this->factory->post($contact)->assertOk();
    $job = Queue::pushed(ProcessTelegramUpdateJob::class)->last();

    $first = null;

    try {
        app()->call([$job, 'handle']);
    } catch (Throwable $e) {
        $first = $e;
    }

    app()->call([$job, 'handle']);

    $sent = array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendMessage'));
    expect($first)->not->toBeNull()
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and($sent)->toHaveCount(2)
        ->and($sent[1][1]['text'])->toBe(BotText::get('owner.intro'))
        ->and(ownerVerifyStore()->current()?->awaiting)->toBe('contact');

    $this->factory->post($this->factory->contact())->assertOk();
    app()->call([Queue::pushed(ProcessTelegramUpdateJob::class)->last(), 'handle']);

    expect(OwnerVerification::query()->count())->toBe(1);
});

it('refuses another person\'s contact outside the owner conversation and opens nothing (S6)', function (): void {
    $this->factory->post($this->factory->forwardedContact())->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('owner.not_own_contact'), 'parse_mode' => 'HTML']]])
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(ownerVerifyStore()->current())->toBeNull();
});

it('shows a verified owner\'s status for his own contact outside the conversation, and stores nothing new (S6)', function (): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $this->factory->post($this->factory->contact())->assertOk();
    $verifiedAt = OwnerVerification::query()->sole()->verified_at;
    $this->travel(5)->minutes();

    $this->factory->post($this->factory->contact(phone: '+998000000002'))->assertOk();

    $calls = $this->api->calls();
    expect(end($calls)[1]['text'])->toBe(BotText::get('owner.status')."\n\n".BotText::get('owner.no_listings'))
        ->and(OwnerVerification::query()->sole()->phone_hmac)->toBe(PhoneHmac::of(UpdateFactory::PHONE))
        ->and(OwnerVerification::query()->sole()->verified_at->equalTo($verifiedAt))->toBeTrue();
});

it('refuses a contact that is not the sender\'s own and stores nothing, the conversation still waiting', function (string $case): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $update = match ($case) {
        'forwarded, of another person' => $this->factory->forwardedContact(),
        'another user\'s' => $this->factory->contact(UpdateFactory::FIRST_USER_ID + 7),
        'without user_id' => (function (): array {
            $update = $this->factory->contact();
            unset($update['message']['contact']['user_id']);

            return $update;
        })(),
        'a forwarded copy of the sender\'s own' => (function (): array {
            $update = $this->factory->contact();
            $update['message']['forward_origin'] = ['type' => 'hidden_user', 'date' => 1, 'sender_user_name' => 'Somebody'];
            $update['message']['forward_date'] = 1;

            return $update;
        })(),
        'the sender\'s own, sent through an inline bot' => (function (): array {
            $update = $this->factory->contact();
            $update['message']['via_bot'] = ['id' => 700_000_009, 'is_bot' => true, 'first_name' => 'Inline', 'username' => 'inline_contacts_bot'];

            return $update;
        })(),
    };

    $this->factory->post($update)->assertOk();

    expect(array_slice($this->api->calls(), 1))->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('owner.not_own_contact'), 'parse_mode' => 'HTML']]])
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(ownerVerifyStore()->current()?->awaiting)->toBe('contact');
})->with(['forwarded, of another person', 'another user\'s', 'without user_id', 'a forwarded copy of the sender\'s own', 'the sender\'s own, sent through an inline bot']);

it('gives a contact sent in a group no reply, no row and no user', function (): void {
    $group = (new UpdateFactory(600_000_001))->inGroup();

    $group->post($group->contact())->assertOk();

    expect(array_column($this->api->calls(), 0))->not->toContain('sendMessage')
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(0);
});

it('answers Отмена with TXT-BOT-077, removes the reply keyboard and ends the conversation', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/owner'))->assertOk();

    $factory->post($factory->text(BotText::plain('owner.cancel', [], $locale)))->assertOk();

    expect(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(BotText::get('owner.declined', [], $locale))])
        ->and(ownerVerifyStore()->current())->toBeNull()
        ->and(OwnerVerification::query()->count())->toBe(0);
})->with(['ru', 'uz', 'en']);

it('answers Отмена after the owner conversation expired with TXT-BOT-077, never as a query or «скоро» (R1)', function (bool $radars, string $locale, string $label): void {
    config(['radar.creation_enabled' => $radars]);
    Queue::fake([ParseUserQuery::class]);
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/owner'))->assertOk();
    ownerVerifyStore()->forget();

    $factory->post($factory->text(BotText::plain('owner.cancel', [], $label)))->assertOk();

    Queue::assertNotPushed(ParseUserQuery::class);
    expect(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(BotText::get('owner.declined', [], $locale))])
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->not->toContain(BotText::get('radar.soon', [], $locale))
        ->and(ownerVerifyStore()->current())->toBeNull();
})->with(['radars on' => true, 'radars off' => false])->with([
    'ru client, ru label' => ['ru', 'ru'],
    'uz client, uz label' => ['uz', 'uz'],
    'en client, ru label' => ['en', 'ru'],
]);

it('takes any other text — a typed phone number too — as the end of the owner check, never as a query (L4)', function (bool $radars, string $text): void {
    config(['radar.creation_enabled' => $radars]);
    Queue::fake([ParseUserQuery::class]);
    $this->factory->post($this->factory->command('/owner'))->assertOk();

    $this->factory->post($this->factory->text($text))->assertOk();

    Queue::assertNotPushed(ParseUserQuery::class);
    expect(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(BotText::get('owner.declined'))])
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->not->toContain(BotText::get('radar.soon'))
        ->and(ownerVerifyStore()->current())->toBeNull()
        ->and(OwnerVerification::query()->count())->toBe(0);
})->with(['radars on' => true, 'radars off' => false])->with([
    'a phrase' => 'двушка в Юнусабаде до 600$',
    'a typed phone number' => '+998 00 000 00 01',
    'digits only' => '998000000001',
]);

it('makes the same text a query without the owner conversation (the control of L4)', function (bool $radars): void {
    config(['radar.creation_enabled' => $radars]);
    Queue::fake([ParseUserQuery::class]);

    $this->factory->post($this->factory->text('двушка в Юнусабаде до 600$'))->assertOk();

    if ($radars) {
        Queue::assertPushed(ParseUserQuery::class, 1);
        expect(array_column($this->api->calls(), 0))->not->toContain('sendMessage');

        return;
    }

    Queue::assertNotPushed(ParseUserQuery::class);
    expect(array_column(array_column($this->api->calls(), 1), 'text'))->toBe([BotText::get('radar.soon')]);
})->with(['radars on' => true, 'radars off' => false]);

it('takes a voice or a photo while the intro is open as the end of the owner check too', function (string $kind): void {
    Queue::fake([ParseUserQuery::class]);
    $this->factory->post($this->factory->command('/owner'))->assertOk();

    $this->factory->post($kind === 'voice' ? $this->factory->voice() : $this->factory->photo())->assertOk();

    expect(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(BotText::get('owner.declined'))])
        ->and(ownerVerifyStore()->current())->toBeNull();
})->with(['voice', 'photo']);

it('lets a command run as usual while the intro is open, and keeps the conversation', function (): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();

    $this->factory->post($this->factory->command('/help'))->assertOk();

    expect(array_column($this->api->calls(), 0))->toBe(['sendMessage', 'sendMessage'])
        ->and($this->api->calls()[1][1]['text'])->not->toBe(BotText::get('owner.declined'))
        ->and(ownerVerifyStore()->current()?->awaiting)->toBe('contact');
});

it('stores one row and sends one reply for the same update_id twice', function (): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $contact = $this->factory->contact();

    $this->factory->post($contact)->assertOk();
    $this->factory->post($contact)->assertOk();

    expect(OwnerVerification::query()->count())->toBe(1)
        ->and(array_slice($this->api->calls(), 1))->toBe([ownerVerifyRemoved(ownerVerifyVerified())]);
});

it('answers the owner check while radars are switched off: none of it is a radar entry', function (): void {
    config(['radar.creation_enabled' => false]);

    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $this->factory->post($this->factory->contact())->assertOk();

    expect(array_column(array_column($this->api->calls(), 1), 'text'))->toBe([BotText::get('owner.intro'), ownerVerifyVerified()])
        ->and(OwnerVerification::query()->count())->toBe(1);
});
