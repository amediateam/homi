<?php

use App\Enums\Telegram\ConversationKind;
use App\Telegram\Conversations\ConversationStore;
use Illuminate\Support\Facades\Cache;
use Tests\Support\EnvOverride;

/*
 * WP-51, unit row 13 (Q-BOT-018): one conversation per user and bot, with a TTL that every update refreshes. A new
 * `begin()` replaces the current one, so the buttons of the old one no longer match. The payload holds ids and enum
 * values only. Created under Feature: it uses the cache and the configuration.
 */

const CONV_USER = 279058400;

beforeEach(function (): void {
    $this->freezeTime();
    config(['telegram.conversation.store' => 'array', 'telegram.conversation.ttl' => 1800]);
    $this->store = ConversationStore::for(CONV_USER, botId: 123456789);
});

it('begins a conversation whose sid matches, with six characters of [a-z0-9]', function (): void {
    $conversation = $this->store->begin(ConversationKind::WizardNew, 501, ['deal' => 'rent_long']);

    expect($conversation->sid)->toMatch('/^[a-z0-9]{6}$/')
        ->and($this->store->matches($conversation->sid))->toBeTrue()
        ->and($this->store->matches('zzzzzz'))->toBeFalse()
        ->and($this->store->current())->toEqual($conversation)
        ->and($conversation->kind)->toBe(ConversationKind::WizardNew)
        ->and($conversation->messageId)->toBe(501)
        ->and($conversation->data)->toBe(['deal' => 'rent_long'])
        ->and($conversation->awaiting)->toBeNull()
        ->and($conversation->editRadar)->toBeNull();
});

it('lets a second begin invalidate the first sid, also of another kind', function (): void {
    $wizard = $this->store->begin(ConversationKind::WizardNew, 501);
    $owner = $this->store->begin(ConversationKind::Owner, 502);

    expect($this->store->matches($wizard->sid))->toBeFalse()
        ->and($this->store->matches($owner->sid))->toBeTrue()
        ->and($this->store->current()?->kind)->toBe(ConversationKind::Owner);
});

it('keeps a conversation alive while it is updated within the TTL', function (): void {
    $conversation = $this->store->begin(ConversationKind::WizardNew, 501);

    $this->travel(1700)->seconds();
    $conversation->step = 's3';
    $conversation->awaiting = 'amount';
    expect($this->store->update($conversation))->toBeTrue();

    $this->travel(1300)->seconds();
    expect($this->store->current()?->step)->toBe('s3')
        ->and($this->store->current()?->awaiting)->toBe('amount')
        ->and($this->store->matches($conversation->sid))->toBeTrue();
});

it('forgets a conversation that was not updated for longer than the TTL', function (): void {
    $conversation = $this->store->begin(ConversationKind::WizardNew, 501);

    $this->travel(1799)->seconds();
    expect($this->store->matches($conversation->sid))->toBeTrue();

    $this->travel(2)->seconds();
    expect($this->store->current())->toBeNull()
        ->and($this->store->matches($conversation->sid))->toBeFalse();
});

it('reads the TTL from the configuration', function (): void {
    config(['telegram.conversation.ttl' => 60]);
    $store = ConversationStore::for(CONV_USER, botId: 123456789);
    $conversation = $store->begin(ConversationKind::WizardNew, 501);

    $this->travel(61)->seconds();

    expect($store->matches($conversation->sid))->toBeFalse();
});

it('takes the TTL from TELEGRAM_CONVERSATION_TTL with 1 800 s for a blank or unusable value', function (?string $value, int $ttl): void {
    $config = EnvOverride::with('TELEGRAM_CONVERSATION_TTL', $value, fn (): array => require config_path('telegram.php'));

    expect($config['conversation']['ttl'])->toBe($ttl);
})->with([['600', 600], ['', 1800], [null, 1800], ['abc', 1800], ['0', 1800], ['-5', 1800]]);

it('does not let an outdated conversation overwrite the current one', function (): void {
    $old = $this->store->begin(ConversationKind::WizardNew, 501);
    $this->store->begin(ConversationKind::WizardEdit, 502, editRadar: '01JF3Z8Q4W5E6R7T8Y9U0I1O2P');
    $old->step = 's8';

    expect($this->store->update($old))->toBeFalse()
        ->and($this->store->current()?->kind)->toBe(ConversationKind::WizardEdit)
        ->and($this->store->current()?->editRadar)->toBe('01JF3Z8Q4W5E6R7T8Y9U0I1O2P');
});

it('keeps the conversations of two bots apart', function (): void {
    $first = $this->store->begin(ConversationKind::WizardNew, 501);
    $other = ConversationStore::for(CONV_USER, botId: 987654321);

    expect($other->current())->toBeNull()
        ->and($other->matches($first->sid))->toBeFalse();

    $other->begin(ConversationKind::Owner, 900);

    expect($this->store->matches($first->sid))->toBeTrue();
});

it('forgets the conversation', function (): void {
    $conversation = $this->store->begin(ConversationKind::PrivacyDelete, 501);

    $this->store->forget();

    expect($this->store->current())->toBeNull()
        ->and($this->store->matches($conversation->sid))->toBeFalse();
});

it('stores ids and enum values only, under the key of the bot and the user', function (): void {
    $this->store->begin(ConversationKind::WizardNew, 501, ['deal' => 'rent_long', 'districts' => [3, 7], 'budget' => 800]);

    $stored = Cache::store('array')->get('bot:conv:123456789:'.CONV_USER);
    $decoded = json_decode((string) $stored, true);

    expect($decoded)->toHaveKeys(['kind', 'sid', 'message_id', 'step', 'data', 'awaiting', 'edit_radar', 'updated_at'])
        ->and($decoded['kind'])->toBe('wizard_new')
        ->and((string) $stored)->not->toContain('Synthetic')
        ->and((string) $stored)->not->toContain('+998');
});

it('refuses a draft with text in it', function (mixed $data): void {
    expect(fn () => $this->store->begin(ConversationKind::WizardNew, 501, $data))->toThrow(InvalidArgumentException::class);
})->with([
    'a phone' => [['phone' => '+998000000001']],
    'a sentence' => [['note' => 'двушка в Юнусабаде']],
    'a nested name' => [['who' => ['name' => 'Synthetic Name']]],
]);

it('answers no conversation for a broken payload', function (): void {
    Cache::store('array')->forever('bot:conv:123456789:'.CONV_USER, '{"kind":"nope"');

    expect($this->store->current())->toBeNull();
});
