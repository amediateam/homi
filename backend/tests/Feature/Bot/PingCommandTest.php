<?php

use App\Models\User;
use App\Services\Telegram\PingProbe;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\PingCommand;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 6 (SEC-REQ-011, finding SEC-007): `/ping` gives an id of `telegram.admin_user_ids` the line with the
 * database state and the PostGIS version (TXT-BOT-085), and everyone else `🏓 pong` with no state, digits, timing or
 * error text — whatever the DEV flags say. An empty list makes everyone a non-admin; ids are never logged. The probe
 * is replaced here; its real answers (no PostGIS on SQLite, the extension's version on PostgreSQL where it exists) are
 * checked at the end.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'telegram.admin_user_ids' => [UpdateFactory::FIRST_USER_ID]]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

function fakePingProbe(bool $database, ?string $postgis): void
{
    app()->instance(PingProbe::class, new class($database, $postgis) extends PingProbe
    {
        public function __construct(private readonly bool $up, private readonly ?string $version) {}

        public function database(): bool
        {
            return $this->up;
        }

        public function postgisVersion(): ?string
        {
            return $this->version;
        }
    });
}

/** @return array{0: string, 1: array<string, mixed>} */
function pingMessage(string $text): array
{
    return ['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => $text, 'parse_mode' => 'HTML']];
}

it('gives an admin the database state and the PostGIS version', function (string $locale): void {
    fakePingProbe(true, '3.5.2');
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/ping'))->assertOk();

    expect($this->api->calls())->toBe([pingMessage(BotText::get('ping.details', ['version' => '3.5.2'], $locale))])
        ->and($this->api->calls()[0][1]['text'])->toContain('3.5.2');
})->with(['ru', 'uz', 'en']);

it('gives an admin a dash for a missing PostGIS and the error line for a failed database', function (): void {
    fakePingProbe(true, null);
    $this->factory->post($this->factory->command('/ping'))->assertOk();
    fakePingProbe(false, '3.5.2');
    $this->factory->post($this->factory->command('/ping@homi_test_bot'))->assertOk();

    expect($this->api->calls())->toBe([
        pingMessage(BotText::get('ping.details', ['version' => '—'], 'ru')),
        pingMessage(BotText::get('ping.db_error', [], 'ru')),
    ]);
});

it('gives anyone else the bare pong, exactly', function (bool $database, ?array $admins): void {
    fakePingProbe($database, '3.5.2');
    config(['telegram.admin_user_ids' => $admins ?? []]);
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'ru');

    $factory->post($factory->command('/ping'))->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID + 1, 'text' => '🏓 pong', 'parse_mode' => 'HTML']]]);
})->with([
    'another id listed, database up' => [true, [UpdateFactory::FIRST_USER_ID]],
    'another id listed, database down' => [false, [UpdateFactory::FIRST_USER_ID]],
    'an empty list' => [true, null],
]);

it('gives the bare pong in every language, and the same with the DEV flags on', function (string $locale): void {
    config(['telegram.admin_user_ids' => [], 'bot.dev036' => true, 'bot.dev027' => true]);
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/ping'))->assertOk();

    expect($this->api->calls())->toBe([pingMessage(BotText::get('ping.public', [], $locale))])
        ->and(BotText::get('ping.public', [], $locale))->toBe('🏓 pong');
})->with(['ru', 'uz', 'en']);

it('logs no Telegram id', function (): void {
    fakePingProbe(false, null);
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });

    $this->factory->post($this->factory->command('/ping'))->assertOk();

    expect(implode("\n", $logged))->not->toContain((string) UpdateFactory::FIRST_USER_ID);
});

it('probes the database with select 1 and reads the PostGIS version only where the extension exists', function (): void {
    $probe = app(PingProbe::class);
    $postgis = DB::getDriverName() === 'pgsql' && DB::scalar("select count(*) from pg_extension where extname = 'postgis'") > 0;

    expect($probe->database())->toBeTrue()
        ->and($probe->postgisVersion() !== null)->toBe($postgis)
        ->and($probe->postgisVersion() ?? '3')->toMatch('/^[0-9][0-9A-Za-z.\-]*$/')
        ->and((int) DB::scalar('select 1'))->toBe(1);
});

it('shows an admin the error line, with no exception text, when the real probe meets a failing database', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $update = IncomingUpdate::fromArray($this->factory->command('/ping'), 'homi_test_bot');
    $ctx = new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 1, 1, null, $update, app(TelegramBot::class), 7);
    DB::partialMock()->shouldReceive('scalar')->andThrow(new RuntimeException('SQLSTATE[08006] could not connect to db.internal'));

    $replies = app(PingCommand::class)->handle($ctx, '');

    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toBeInstanceOf(SendMessage::class)
        ->and((string) $replies[0]->text)->toBe(BotText::get('ping.db_error', [], 'ru'))
        ->and((string) $replies[0]->text)->not->toContain('SQLSTATE')
        ->and((string) $replies[0]->text)->not->toContain('db.internal');
});

it('gives a non-admin who forwards an admin\'s /ping only the bare pong', function (): void {
    fakePingProbe(true, '3.5.2');
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'ru');
    $update = $factory->command('/ping');
    $update['message']['forward_origin'] = ['type' => 'user', 'sender_user' => ['id' => UpdateFactory::FIRST_USER_ID, 'is_bot' => false, 'first_name' => 'Admin'], 'date' => 1_790_000_000];

    $factory->post($update)->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID + 1, 'text' => '🏓 pong', 'parse_mode' => 'HTML']]]);
});
