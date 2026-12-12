<?php

use App\Models\OwnerVerification;
use App\Models\User;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Log;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 4 (BOT-078, BOT-079; BR-BOT-084, LB-BOT-023): a verified user's `/owner` shows TXT-BOT-079 with
 * `🗑 Убрать номер` (`k1:ow:rm`); the press deletes the presser's verification at once and edits the message into
 * TXT-BOT-080 without buttons (an `editMessageText` without `reply_markup` drops the inline keyboard), silently; a second press on the old copy answers the same without an error; a forged
 * press from a user without a verification deletes nobody else's row. The confirmation of DEV-032 is built and off.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'telegram.phone_hmac_pepper' => str_repeat('k', 32)]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/**
 * Verifies the conversation's user through his own contact under the `/owner` intro (a contact is stored only there,
 * S6) and answers the id of the status message of `/owner`.
 */
function ownerStatusVerifiedPanel(UpdateFactory $factory, FakeBotApi $api): int
{
    $factory->post($factory->command('/owner'))->assertOk();
    $factory->post($factory->contact())->assertOk();
    $factory->post($factory->command('/owner'))->assertOk();

    return (int) $api->result((int) array_key_last($api->calls()))['message_id'];
}

it('shows a verified user TXT-BOT-079 with the button that removes the number', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    ownerStatusVerifiedPanel($factory, $this->api);

    $calls = $this->api->calls();
    expect(end($calls))->toBe(['sendMessage', [
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('owner.status', [], $locale)."\n\n".BotText::get('owner.no_listings', [], $locale),
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[['text' => BotText::plain('owner.remove', [], $locale), 'callback_data' => 'k1:ow:rm']]]],
    ]]);
})->with(['ru', 'uz', 'en']);

it('removes the number at once on the press: TXT-BOT-080 without buttons, silent, the row gone', function (): void {
    $message = ownerStatusVerifiedPanel($this->factory, $this->api);
    $before = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:ow:rm', $message))->assertOk();

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and(array_keys($after[0][1]))->toBe(['callback_query_id'])
        ->and($after[1][1])->toMatchArray(['message_id' => $message, 'text' => BotText::get('owner.removed')])
        ->and($after[1][1])->not->toHaveKey('reply_markup')
        ->and(OwnerVerification::query()->count())->toBe(0);
});

it('answers a second press on the old message with TXT-BOT-080 again, without an error', function (): void {
    $message = ownerStatusVerifiedPanel($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:ow:rm', $message))->assertOk();
    Log::spy();
    $before = count($this->api->calls());
    $this->api->answer('editMessageText', FakeBotApi::notModified());

    $this->factory->post($this->factory->callback('k1:ow:rm', $message))->assertOk();

    $after = array_slice($this->api->calls(), $before);
    expect(array_column($after, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($after[1][1]['text'])->toBe(BotText::get('owner.removed'));
    Log::shouldNotHaveReceived('error');
    $this->api->assertNoViolations();
});

it('answers a forged k1:ow:rm from a user without a verification for that user only, other rows untouched', function (): void {
    $other = OwnerVerification::factory()->create();
    $this->factory->known();

    $this->factory->post($this->factory->callback('k1:ow:rm', 4242))->assertOk();

    expect(array_column($this->api->calls(), 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($this->api->calls()[1][1]['text'])->toBe(BotText::get('owner.removed'))
        ->and(OwnerVerification::query()->sole()->is($other))->toBeTrue();
});

it('shows the intro again after the removal', function (): void {
    $message = ownerStatusVerifiedPanel($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:ow:rm', $message))->assertOk();

    $this->factory->post($this->factory->command('/owner'))->assertOk();

    $calls = $this->api->calls();
    expect(end($calls)[1]['text'])->toBe(BotText::get('owner.intro'))
        ->and(User::query()->sole()->id)->toBeInt();
});

it('treats the confirmation\'s buttons as outdated while dev032 is off', function (string $data): void {
    ownerStatusVerifiedPanel($this->factory, $this->api);
    $before = count($this->api->calls());

    $this->factory->post($this->factory->callback($data, 4242))->assertOk();

    $after = array_slice($this->api->calls(), $before);
    expect($after[0][1]['show_alert'] ?? false)->toBeTrue()
        ->and(OwnerVerification::query()->count())->toBe(1);
})->with(['k1:ow:rmy', 'k1:ow:rmn', 'k1:ow', 'k1:ow:rm:1', 'k1:ow:x']);

it('answers the status and the removal while radars are switched off', function (): void {
    config(['radar.creation_enabled' => false]);
    $message = ownerStatusVerifiedPanel($this->factory, $this->api);

    $this->factory->post($this->factory->callback('k1:ow:rm', $message))->assertOk();

    expect(OwnerVerification::query()->count())->toBe(0)
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->not->toContain(BotText::get('radar.soon'));
});

it('asks owner.remove_confirm with 🗑 Да, убрать (danger) and ✖️ Отмена first while dev032 is on')->todo('DEV-032 (LB-BOT-023) is not approved; bot.dev032 stays off');

it('removes the number on 🗑 Да, убрать while dev032 is on')->todo('DEV-032 (LB-BOT-023) is not approved; bot.dev032 stays off');

it('restores the status with its button on ✖️ Отмена while dev032 is on')->todo('DEV-032 (LB-BOT-023) is not approved; bot.dev032 stays off');
