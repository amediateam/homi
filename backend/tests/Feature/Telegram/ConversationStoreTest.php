<?php

use App\Enums\Telegram\ConversationKind;
use App\Models\User;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\UpdateFactory;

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

it('takes the TTL from TELEGRAM_CONVERSATION_TTL, at most a day, with 1 800 s for anything else', function (?string $value, int $ttl): void {
    $config = EnvOverride::with('TELEGRAM_CONVERSATION_TTL', $value, fn (): array => require config_path('telegram.php'));

    expect($config['conversation']['ttl'])->toBe($ttl);
})->with([
    'ten minutes' => ['600', 600],
    'padded' => [' 900 ', 900],
    'leading zero' => ['0900', 900],
    'a day' => ['86400', 86400],
    'a day and a second' => ['86401', 1800],
    'a year' => ['31536000', 1800],
    'huge' => ['999999999999', 1800],
    'blank' => ['', 1800],
    'unset' => [null, 1800],
    'text' => ['abc', 1800],
    'zero' => ['0', 1800],
    'negative' => ['-5', 1800],
    'exponent' => ['1e3', 1800],
    'unit' => ['30m', 1800],
]);

it('does not let an outdated conversation overwrite the current one', function (): void {
    $old = $this->store->begin(ConversationKind::WizardNew, 501);
    $this->store->begin(ConversationKind::WizardEdit, 502, editRadar: '01jf3z8q4w5e6r7t8y9v0a1b2c');
    $old->step = 's8';

    expect($this->store->update($old))->toBeFalse()
        ->and($this->store->current()?->kind)->toBe(ConversationKind::WizardEdit)
        ->and($this->store->current()?->editRadar)->toBe('01jf3z8q4w5e6r7t8y9v0a1b2c');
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

it('refuses a name, a phone and a free text in a draft, as a value, as a key and nested', function (array $data): void {
    expect(fn () => $this->store->begin(ConversationKind::WizardNew, 501, $data))->toThrow(InvalidArgumentException::class)
        ->and(Cache::store('array')->has('bot:conv:123456789:'.CONV_USER))->toBeFalse();
})->with([
    'name as a value' => [['who' => 'Synthetic Name']],
    'phone as a value' => [['phone' => '+998000000001']],
    'phone digits as a value' => [['phone' => '998901234567']],
    'local phone digits as a value' => [['phone' => '901234567']],
    'text as a value' => [['note' => 'двушка в Юнусабаде']],
    'name as a key' => [['Synthetic Name' => 1]],
    'phone as a key' => [['+998000000001' => true]],
    'phone digits as a key' => [['998901234567' => 1]],
    'text as a key' => [['двушка' => 1]],
    'name nested' => [['who' => ['Synthetic Name']]],
    'phone nested' => [['who' => ['+998000000001']]],
    'nested key' => [['who' => ['name' => 'x']]],
    'nested phone key' => [['who' => [998901234567 => 1]]],
    'deeply nested text' => [['a' => [['двушка']]]],
    'phone with hyphens' => [['phone' => '90-123-45-67']],
    'phone with underscores' => [['phone' => '90_123_45_67']],
    'international phone with hyphens' => [['phone' => '998-90-123-45-67']],
    'phone with hyphens as a key' => [['90-123-45-67' => 1]],
    'phone with underscores nested' => [['who' => ['90_123_45_67']]],
]);

it('keeps the ids and enum values of a draft', function (): void {
    $data = ['deal' => 'rent_long', 'districts' => [3, 7], 'budget' => 1_500_000_000, 'any' => true, 'rooms' => ['1', '4p'], 'listing' => '256s', 'none' => null];

    expect($this->store->begin(ConversationKind::WizardNew, 501, $data)->data)->toBe($data)
        ->and($this->store->current()?->data)->toBe($data);
});

it('takes only a ULID as the radar of edit mode', function (string $radar, bool $valid): void {
    $begin = fn () => $this->store->begin(ConversationKind::WizardEdit, 501, editRadar: $radar);

    $valid ? expect($begin()->editRadar)->toBe($radar) : expect($begin)->toThrow(InvalidArgumentException::class);
})->with([
    'lower case' => ['01jf3z8q4w5e6r7t8y9v0a1b2c', true],
    'upper case' => ['01JF3Z8Q4W5E6R7T8Y9V0A1B2C', true],
    'not Crockford' => ['01JF3Z8Q4W5E6R7T8Y9U0I1O2P', false],
    'short' => ['01jf3z8q4w5e6r7t8y9v0a1b2', false],
    'a name' => ['Synthetic Name', false],
]);

it('takes only an awaited input of the registry pattern', function (string $awaiting, bool $valid): void {
    $conversation = $this->store->begin(ConversationKind::WizardNew, 501);
    $conversation->awaiting = $awaiting;

    $valid ? expect($this->store->update($conversation))->toBeTrue() : expect(fn () => $this->store->update($conversation))->toThrow(InvalidArgumentException::class);
})->with([['amount', true], ['contact', true], ['Amount', false], ['amount-1', false], ['998901234567', false]]);

it('begins a conversation before its message exists', function (): void {
    $conversation = $this->store->begin(ConversationKind::WizardNew, null);

    expect($conversation->messageId)->toBeNull()
        ->and($this->store->current()?->messageId)->toBeNull()
        ->and($this->store->matches($conversation->sid))->toBeTrue();
});

it('answers no conversation for a broken payload', function (): void {
    Cache::store('array')->forever('bot:conv:123456789:'.CONV_USER, '{"kind":"nope"');

    expect($this->store->current())->toBeNull();
});

it('refuses a user id that is not positive, so no two users share a key', function (int $id): void {
    expect(fn () => ConversationStore::for($id, botId: 123456789))->toThrow(InvalidArgumentException::class);
})->with([0, -1]);

it('keys the conversation of an update by the internal user id, never by the Telegram id', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => 279058398]);
    $update = (new UpdateFactory)->text('x');
    $ctx = new BotContext($user, 'ru', 279058398, 1, $update['update_id'], null, IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class));

    $ctx->conversation()->begin(ConversationKind::Owner, 501);

    expect(Cache::store('array')->has('bot:conv:123456789:'.$user->id))->toBeTrue()
        ->and(Cache::store('array')->has('bot:conv:123456789:279058398'))->toBeFalse();
});

it('begins one conversation per ledger row: a retry of the same update gets it back unchanged', function (): void {
    $first = ConversationStore::for(CONV_USER, botId: 123456789, ledgerRowId: 5);
    $began = $first->begin(ConversationKind::WizardNew, null, ['deal' => 'rent_long']);
    $began->messageId = 1001;
    $first->update($began);

    $again = ConversationStore::for(CONV_USER, botId: 123456789, ledgerRowId: 5)->begin(ConversationKind::WizardNew, null, ['deal' => 'sale']);

    expect($again->sid)->toBe($began->sid)
        ->and($again->messageId)->toBe(1001)
        ->and($again->data)->toBe(['deal' => 'rent_long']);

    $next = ConversationStore::for(CONV_USER, botId: 123456789, ledgerRowId: 6)->begin(ConversationKind::WizardNew, null);
    $plain = $this->store->begin(ConversationKind::WizardNew, null);

    expect($next->sid)->not->toBe($began->sid)
        ->and($plain->sid)->not->toBe($next->sid)
        ->and($this->store->matches($plain->sid))->toBeTrue();
});

it('clamps a configured TTL above a day at run time', function (): void {
    config(['telegram.conversation.ttl' => 1_000_000]);
    $store = ConversationStore::for(CONV_USER, botId: 123456789);
    $conversation = $store->begin(ConversationKind::WizardNew, 501);

    $this->travel(86399)->seconds();
    expect($store->matches($conversation->sid))->toBeTrue();

    $this->travel(2)->seconds();
    expect($store->matches($conversation->sid))->toBeFalse();
});

it('refuses a bot id that is not positive, given or from a blank token', function (): void {
    expect(fn () => ConversationStore::for(CONV_USER, botId: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ConversationStore::for(CONV_USER, botId: -7))->toThrow(InvalidArgumentException::class);

    config(['telegram.bot.token' => '']);

    expect(fn () => ConversationStore::for(CONV_USER))->toThrow(InvalidArgumentException::class);
});
