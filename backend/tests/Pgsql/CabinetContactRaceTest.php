<?php

use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\OwnerListing;
use App\Models\TelegramUpdate;
use App\Telegram\Updates\LedgerResult;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/**
 * @param  list<array<string, mixed>>  $updates
 * @return list<string>
 */
function acceptCabinetContactsConcurrently(array $updates): array
{
    $startAt = microtime(true) + 2.0;

    return concurrently(array_map(static function (array $update) use ($startAt): Closure {
        return static function () use ($update, $startAt): string {
            config(['queue.default' => 'null', 'contacts.author_key_secret' => str_repeat('w', 32)]);

            if (microtime(true) < $startAt) {
                time_sleep_until($startAt);
            }

            $request = Request::create('https://'.UpdateFactory::HOST.UpdateFactory::PATH, 'POST', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => UpdateFactory::SECRET,
            ], content: json_encode($update, JSON_THROW_ON_ERROR));
            $kernel = app(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('The synthetic webhook returned '.$response->getStatusCode().'.');
            }

            $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

            return ($body['duplicate'] ?? false) === true ? LedgerResult::Duplicate->value : LedgerResult::Stored->value;
        };
    }, $updates));
}

it('accepts a duplicate contact update once and replies to its one ledger row', function (): void {
    $factory = new UpdateFactory;
    $draft = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(10)]);
    $update = $factory->contact(phone: '+998000000081');

    expect(acceptCabinetContactsConcurrently([$update, $update]))->toEqualCanonicalizing([LedgerResult::Stored->value, LedgerResult::Duplicate->value])
        ->and(TelegramUpdate::query()->sole()->payload['message']['contact']['cabinet']['result'])->toBe('set')
        ->and($draft->refresh()->getRawOriginal('phone'))->toBe('+998000000081');

    $api = FakeBotApi::install();
    $job = new ProcessTelegramUpdateJob(123456789, $update['update_id']);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect($api->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('sets only one number when two different contacts race for the same window', function (): void {
    $factory = new UpdateFactory;
    $draft = OwnerListing::factory()->for($factory->known())->create(['phone_window_until' => now()->addMinutes(10)]);
    $phones = ['+998000000081', '+998000000082'];

    expect(acceptCabinetContactsConcurrently(array_map(fn (string $phone): array => $factory->contact(phone: $phone), $phones)))
        ->toBe([LedgerResult::Stored->value, LedgerResult::Stored->value]);

    $rows = TelegramUpdate::query()->orderBy('update_id')->get();
    $marked = $rows->filter(fn (TelegramUpdate $row): bool => isset($row->payload['message']['contact']['cabinet']));
    expect($rows)->toHaveCount(2)
        ->and($marked->sole()->payload['message']['contact']['cabinet']['result'])->toBe('set')
        ->and($draft->refresh()->getRawOriginal('phone'))->toBe($phones[$marked->keys()->sole()])
        ->and($draft->phone_window_until)->toBeNull();
});
