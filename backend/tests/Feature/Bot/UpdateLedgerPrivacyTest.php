<?php

use App\Casts\EncryptedJsonPayload;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\Erasers\TelegramUpdatesEraser;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Feature — UpdateLedgerPrivacyTest" (KV-TG-003, SEC-030; BR-BOT-055, BR-BOT-081, BR-BOT-085, BR-BOT-094,
 * SEC-REQ-036, SEC-REQ-039): what the ledger keeps through the webhook and the job, its encryption with its own key,
 * the prune, the erasure scope, and the payload migration's refusal of a non-empty table.
 */

const LEDGER_NAME_KEYS = ['first_name', 'last_name', 'username', 'title', 'vcard', 'phone_number'];

beforeEach(function (): void {
    Queue::fake();
    $this->factory = new UpdateFactory;
});

/**
 * @param  array<array-key, mixed>  $value
 * @return list<array-key>
 */
function ledgerKeysDeep(array $value): array
{
    $keys = [];

    foreach ($value as $key => $item) {
        $keys[] = $key;

        if (is_array($item)) {
            array_push($keys, ...ledgerKeysDeep($item));
        }
    }

    return $keys;
}

/** @param  array<array-key, mixed>  $update */
function storeAndProcess(array $update, ?UpdateProcessor $processor = null): TelegramUpdate
{
    app()->instance(UpdateProcessor::class, $processor ?? new RecordingUpdateProcessor);
    (new UpdateFactory)->post($update)->assertOk();
    app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);

    return TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
}

function ledgerEncrypter(): Encrypter
{
    return new Encrypter(base64_decode(substr((string) config('telegram.updates.encryption_key'), 7)), 'aes-256-cbc');
}

it('stores a contact as the hash of its number, without the number or a name', function (): void {
    $this->factory->post($this->factory->contact(UpdateFactory::FIRST_USER_ID, '+998000000001'))->assertOk();

    $payload = TelegramUpdate::query()->sole()->payload;
    expect($payload['message']['contact'])->toBe(['is_own' => true, 'phone_hmac' => hash_hmac('sha256', '+998000000001', (string) config('telegram.phone_hmac_pepper'))])
        ->and(array_intersect(ledgerKeysDeep($payload), LEDGER_NAME_KEYS))->toBe([]);
});

it('stores the same number written differently under the same hash', function (): void {
    $this->factory->post($this->factory->contact(phone: '+998000000001'))->assertOk();
    $this->factory->post($this->factory->contact(phone: '998 00 000 00 01'))->assertOk();

    $hashes = TelegramUpdate::query()->get()->map(fn (TelegramUpdate $row): string => $row->payload['message']['contact']['phone_hmac'])->all();
    expect($hashes)->toHaveCount(2)
        ->and(array_unique($hashes))->toHaveCount(1);
});

it('stores whether the sender has a username, not the username', function (): void {
    $this->factory->post($this->factory->fromUser(username: 'someone_named')->text())->assertOk();

    $from = TelegramUpdate::query()->sole()->payload['message']['from'];
    expect($from['has_username'])->toBeTrue()
        ->and($from)->not->toHaveKey('username');
});

it('stores a forwarded message as forwarded, with no name anywhere', function (): void {
    $this->factory->post($this->factory->forwardedContact())->assertOk();

    $payload = TelegramUpdate::query()->sole()->payload;
    expect($payload['message']['is_forwarded'])->toBeTrue()
        ->and(array_intersect(ledgerKeysDeep($payload), LEDGER_NAME_KEYS))->toBe([]);
});

it('keeps no text of a processed message, and keeps its ids and date', function (): void {
    $update = $this->factory->text('Synthetic private words');

    $row = storeAndProcess($update);

    expect($row->status)->toBe(TelegramUpdateStatus::Done)
        ->and($row->payload['update_id'])->toBe($update['update_id'])
        ->and($row->payload['message']['date'])->toBe($update['message']['date'])
        ->and($row->payload['message'])->not->toHaveKey('text');
});

it('keeps no data and no message text of a processed callback', function (): void {
    $row = storeAndProcess($this->factory->callback('radar:confirm:5'));

    expect($row->payload['callback_query'])->not->toHaveKey('data')
        ->and($row->payload['callback_query']['message'])->not->toHaveKey('text');
});

it('keeps no digit of the number, no name, no username and no text after a contact is processed', function (): void {
    $row = storeAndProcess($this->factory->fromUser(username: 'someone_named')->contact(phone: '+998000000001'));
    $json = json_encode($row->payload);

    expect($json)->not->toContain('000000001')
        ->and($json)->not->toContain('Synthetic')
        ->and($json)->not->toContain('someone_named')
        ->and($row->payload['message'])->not->toHaveKey('contact');
});

it('keeps the text of a failed update, encrypted, until the prune', function (): void {
    $update = $this->factory->text('Synthetic private words');
    $processor = new RecordingUpdateProcessor(failures: 3);
    app()->instance(UpdateProcessor::class, $processor);
    $this->factory->post($update)->assertOk();

    foreach (range(1, 3) as $attempt) {
        try {
            app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);
        } catch (RuntimeException) {
        }
    }
    (new ProcessTelegramUpdateJob(123456789, $update['update_id']))->failed(new RuntimeException('The synthetic handler failed.'));

    $row = TelegramUpdate::query()->sole();
    $raw = DB::table('telegram_updates')->value('payload');
    expect($row->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->payload['message']['text'])->toBe('Synthetic private words')
        ->and($raw)->not->toContain('Synthetic');
});

it('keeps the click of an ad while the update may still be retried, and takes it out of the text once it failed for good', function (): void {
    $token = 'abcdefgh12345678';
    $update = $this->factory->command('/start', 'go_test_campaign--c'.$token);
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor(failures: 3));
    $this->factory->post($update)->assertOk();
    $job = new ProcessTelegramUpdateJob(123456789, $update['update_id']);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    $waiting = TelegramUpdate::query()->sole();
    expect($waiting->status)->toBe(TelegramUpdateStatus::Received)
        ->and($waiting->payload['message']['text'])->toBe('/start go_test_campaign--c'.$token);

    $job->failed(new RuntimeException('The synthetic handler failed.'));

    $row = TelegramUpdate::query()->sole();
    expect($row->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->payload['message']['text'])->toBe('/start go_test_campaign')
        ->and(json_encode($row->payload))->not->toContain($token)
        ->and((string) DB::table('telegram_updates')->value('payload'))->not->toContain('go_test_campaign');
});

it('takes the click of an ad out of a quoted message and a link of a failed update, and changes nothing else', function (): void {
    $token = 'abcdefgh12345678';
    $update = $this->factory->text('Synthetic private words');
    $update['message']['entities'] = [['type' => 'text_link', 'offset' => 0, 'length' => 9, 'url' => 'https://t.me/homi_test_bot?start=go_test_campaign--c'.$token]];
    $update['message']['reply_to_message'] = ['message_id' => 7, 'date' => $update['message']['date'], 'chat' => $update['message']['chat'], 'text' => '/start go_test_campaign--c'.$token];
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor);
    $this->factory->post($update)->assertOk();
    $stored = TelegramUpdate::query()->sole()->payload;

    (new ProcessTelegramUpdateJob(123456789, $update['update_id']))->failed(new RuntimeException('The synthetic handler failed.'));

    $expected = $stored;
    $expected['message']['entities'][0]['url'] = 'https://t.me/homi_test_bot?start=go_test_campaign';
    $expected['message']['reply_to_message']['text'] = '/start go_test_campaign';
    expect(json_encode($stored))->toContain($token)
        ->and(TelegramUpdate::query()->sole()->payload)->toBe($expected);
});

it('marks an update failed although its payload no longer opens, logging the class only and leaving the payload as it is', function (): void {
    TelegramUpdate::factory()->create(['update_id' => 21]);
    DB::table('telegram_updates')->update(['payload' => 'unreadable-synthetic-payload']);
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[$line->message] = $line->context;
    });

    (new ProcessTelegramUpdateJob(123456789, 21))->failed(new RuntimeException('The synthetic handler failed.'));

    $row = DB::table('telegram_updates')->sole();
    expect($row->status)->toBe(TelegramUpdateStatus::Failed->value)
        ->and($row->payload)->toBe('unreadable-synthetic-payload')
        ->and($logged['telegram.update.failed_click_strip_threw'] ?? null)->toBe(['exception_class' => DecryptException::class])
        ->and($logged['telegram.update.failed_handler_threw'] ?? null)->toBe(['exception_class' => DecryptException::class])
        ->and(json_encode($logged))->not->toContain('unreadable-synthetic-payload');
});

it('stores ciphertext that the ledger key opens and APP_KEY does not', function (): void {
    $this->factory->post($this->factory->text('Synthetic private words'))->assertOk();

    $raw = (string) DB::table('telegram_updates')->value('payload');

    expect(json_decode($raw, true)['message'] ?? null)->toBeNull()
        ->and($raw)->not->toContain('Synthetic')
        ->and(json_decode(ledgerEncrypter()->decryptString($raw), true)['message']['text'])->toBe('Synthetic private words')
        ->and(fn () => Crypt::decryptString($raw))->toThrow(DecryptException::class)
        ->and(EncryptedJsonPayload::open($raw)['message']['text'])->toBe('Synthetic private words');
});

it('keeps the payload out of the array and JSON forms of a row', function (): void {
    $row = TelegramUpdate::factory()->create();

    expect($row->toArray())->not->toHaveKey('payload')
        ->and($row->toJson())->not->toContain('hello');
});

it('prunes the rows older than the retention and keeps the newer ones', function (): void {
    $old = TelegramUpdate::factory()->create(['update_id' => 1]);
    $this->travelTo(now()->addDays(2));
    $recent = TelegramUpdate::factory()->create(['update_id' => 2]);
    $this->travelTo(now()->addDays(13));

    $this->artisan('model:prune', ['--model' => [TelegramUpdate::class]])->assertSuccessful();

    expect(TelegramUpdate::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(TelegramUpdate::query()->find($old->id))->toBeNull();
});

it('reads the retention from TELEGRAM_UPDATES_RETENTION_DAYS and falls back to 14 days when it is blank or not positive', function (?string $env, int $days): void {
    $config = EnvOverride::with('TELEGRAM_UPDATES_RETENTION_DAYS', $env, fn (): array => require config_path('telegram.php'));

    expect($config['updates_retention_days'])->toBe($days);
})->with([
    'not set' => [null, 14],
    'blank' => ['', 14],
    'zero' => ['0', 14],
    'negative' => ['-3', 14],
    'not a number' => ['fortnight', 14],
    'a number with a word' => ['7days', 14],
    'a boolean word' => ['true', 14],
    'an exponent' => ['1e3', 14],
    'a fraction' => ['0.5', 14],
    'thirty' => ['30', 30],
    'thirty with spaces' => [' 30 ', 30],
]);

it('never prunes a row younger than a day, whatever the configured retention', function (mixed $days): void {
    config(['telegram.updates_retention_days' => $days]);
    $row = TelegramUpdate::factory()->create();
    $this->travel(2)->hours();

    $this->artisan('model:prune', ['--model' => [TelegramUpdate::class]])->assertSuccessful();

    expect(TelegramUpdate::query()->find($row->id))->not->toBeNull();
})->with(['zero' => [0], 'negative' => [-5], 'null' => [null], 'a word' => ['x']]);

it('deletes the rows of one chat only, and the erasure deletes the rows of the user\'s Telegram id', function (): void {
    TelegramUpdate::factory()->count(2)->forChat(20_000_001)->create();
    TelegramUpdate::factory()->forChat(20_000_001)->create(['bot_id' => 987654321]);
    TelegramUpdate::factory()->count(2)->forChat(20_000_002)->create();

    expect(TelegramUpdate::query()->forChat(20_000_002)->delete())->toBe(2)
        ->and(TelegramUpdate::query()->count())->toBe(3);

    $user = User::factory()->telegram()->create(['telegram_user_id' => 20_000_001]);
    $other = User::factory()->telegram()->create();
    TelegramUpdate::factory()->forChat((int) $other->telegram_user_id)->create();

    expect(app(TelegramUpdatesEraser::class)->erase($user))->toBe(3)
        ->and(TelegramUpdate::query()->pluck('chat_id')->all())->toBe([$other->telegram_user_id])
        ->and(config('erasure.tables.telegram_updates'))->toBe(['strategy' => 'custom', 'callback' => TelegramUpdatesEraser::class]);
});

it('erases the rows where the user is only the sender: group messages, group memberships and inline callbacks', function (): void {
    $erased = UpdateFactory::FIRST_USER_ID + 40;
    $kept = UpdateFactory::FIRST_USER_ID + 41;
    $mine = (new UpdateFactory(600_000_001))->fromUser($erased)->inGroup();
    $theirs = (new UpdateFactory(700_000_001))->fromUser($kept)->inGroup();

    $mine->post($mine->myChatMember('member'))->assertOk();
    $mine->post($mine->text())->assertOk();
    $mine->post($mine->inlineCallback())->assertOk();
    $theirs->post($theirs->text())->assertOk();
    $theirs->post($theirs->inlineCallback())->assertOk();

    expect(TelegramUpdate::query()->whereNull('chat_id')->count())->toBe(2)
        ->and(TelegramUpdate::query()->where('from_user_id', $erased)->count())->toBe(3)
        ->and(TelegramUpdate::query()->forChat($erased)->count())->toBe(0)
        ->and(TelegramUpdate::query()->forUser($erased)->count())->toBe(3);

    $user = User::factory()->telegram()->create(['telegram_user_id' => $erased]);

    expect(app(TelegramUpdatesEraser::class)->erase($user))->toBe(3)
        ->and(TelegramUpdate::query()->pluck('from_user_id')->unique()->values()->all())->toBe([$kept])
        ->and(TelegramUpdate::query()->count())->toBe(2);
});

it('erases nothing for a user without a Telegram id', function (): void {
    TelegramUpdate::factory()->create();

    expect(app(TelegramUpdatesEraser::class)->erase(User::factory()->create(['telegram_user_id' => null])))->toBe(0)
        ->and(TelegramUpdate::query()->count())->toBe(1);
});

it('schedules the prune of this model only, daily at 03:30 in Tashkent, on one server, without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

    expect($event)->not->toBeNull()
        ->and($event->command)->toContain("--model='App\\Models\\TelegramUpdate'")
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->expression)->toBe('30 3 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('refuses to replace the payload column while the table holds a row, and changes nothing', function (): void {
    $migration = require database_path('migrations/2026_12_04_212522_change_payload_to_text_on_telegram_updates_table.php');
    TelegramUpdate::factory()->create();

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'telegram_updates is not empty')
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'telegram_updates is not empty')
        ->and(TelegramUpdate::query()->sole()->payload['message']['text'])->toBe('hello');
});
