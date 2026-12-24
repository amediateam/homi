<?php

use App\Console\Commands\Access\FindUser;
use App\Exceptions\Owner\PersonalDataWriteFailed;
use App\Models\AccessGrant;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\RequestBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** `user:find`: the internal id behind an owner listing, a contact request or a Telegram id read from standard input. */
const FIND_USER_TELEGRAM_ID = 700300421;

/** @return array{0: int, 1: string} */
function findByStdin(string $line): array
{
    $stdin = fopen('php://memory', 'r+') ?: throw new LogicException('No memory stream.');
    fwrite($stdin, "{$line}\n");
    rewind($stdin);
    $command = app(FindUser::class);
    $command->setLaravel(app());
    $input = new ArrayInput(['--stdin' => true], $command->getDefinition());
    $input->setStream($stdin);
    $output = new BufferedOutput;

    return [$command->run($input, $output), $output->fetch()];
}

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    $this->travelTo(CarbonImmutable::parse('2026-12-25 08:00:00', 'UTC'));
    $this->owner = User::factory()->telegram()->create(['telegram_user_id' => FIND_USER_TELEGRAM_ID, 'name' => 'HOMI-NAME', 'created_at' => now()->subDays(3), 'last_seen_at' => now()->subHour()]);
    $this->listing = OwnerListing::factory()->for($this->owner)->active()->withPhone('+998000918273')->create(['number' => 10000701]);
});

it('finds the owner of a listing with his dates, blocks and listing numbers, and prints nothing personal', function (): void {
    OwnerListing::factory()->for($this->owner)->active()->create(['number' => 10000702, 'withdrawn_at' => now()]);
    OwnerListing::factory()->for($this->owner)->create();
    AccessGrant::factory()->for($this->owner)->blocked()->create();

    expect(Artisan::call('user:find', ['reference' => '10000701']))->toBe(0);

    expect(Artisan::output())->toMatch("/Owner\s*\| user {$this->owner->id}\s*\|/")
        ->toMatch('/First seen\s*\| 2026-12-22 08:00 UTC/')->toMatch('/Last seen\s*\| 2026-12-25 07:00 UTC/')
        ->toMatch('/Blocked \(access:block\)\s*\| yes/')->toMatch('/Requests blocked \(requests:block\)\s*\| no/')
        ->toMatch('/Owner listings\s*\| 10000701, 10000702\s*\|/')
        ->not->toContain((string) FIND_USER_TELEGRAM_ID)->not->toContain('HOMI-NAME')->not->toContain('918273');
});

it('names both people of a contact request', function (): void {
    $seeker = User::factory()->telegram()->create(['last_seen_at' => null]);
    RequestBlock::factory()->create(['user_id' => $seeker->id]);
    $request = ContactRequest::factory()->on($this->listing)->for($seeker, 'seeker')->create(['message' => 'HOMI-MESSAGE', 'seeker_first_name' => 'HOMI-SEEKER']);

    expect(Artisan::call('user:find', ['reference' => strtoupper($request->id)]))->toBe(0);

    expect(Artisan::output())->toMatch("/Seeker\s*\| user {$seeker->id}\s*\|/")->toMatch("/Owner\s*\| user {$this->owner->id}\s*\|/")
        ->toMatch('/Last seen\s*\| never/')->toMatch('/Requests blocked \(requests:block\)\s*\| yes/')->toMatch('/Owner listings\s*\| none/')
        ->not->toContain('HOMI-MESSAGE')->not->toContain('HOMI-SEEKER');
});

it('takes a Telegram id from standard input only and never repeats it', function (): void {
    [$code, $output] = findByStdin((string) FIND_USER_TELEGRAM_ID);
    expect($code)->toBe(0)->and($output)->toContain("user {$this->owner->id}")->not->toContain((string) FIND_USER_TELEGRAM_ID);

    foreach (['700300499', 'abc', '', '-1'] as $unknown) {
        [$code, $output] = findByStdin($unknown);
        expect($code)->toBe(1)->and($output)->toContain('There is no account with this Telegram id.')->not->toContain('700300499');
    }

    expect(Artisan::call('user:find', ['reference' => (string) FIND_USER_TELEGRAM_ID]))->toBe(1)
        ->and(Artisan::output())->toContain('--stdin')->not->toContain((string) FIND_USER_TELEGRAM_ID);
});

it('carries no Telegram id in the exception of a failed query', function (): void {
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'telegram_user_id')) {
            throw new QueryException('sqlite', $query, [FIND_USER_TELEGRAM_ID], new PDOException('refused'));
        }
    });

    try {
        findByStdin((string) FIND_USER_TELEGRAM_ID);
        $this->fail('The query was not refused.');
    } catch (PersonalDataWriteFailed $e) {
        expect($e->getMessage().json_encode($e->context()))->toContain('telegram_user_id')->not->toContain((string) FIND_USER_TELEGRAM_ID)->and($e->getPrevious())->toBeNull();
    }
});

it('wants exactly one way to name the account', function (array $arguments): void {
    $this->artisan('user:find', $arguments)->expectsOutputToContain('one of the two')->assertFailed();
})->with(['none' => [[]], 'both' => [['reference' => '10000701', '--stdin' => true]]]);

it('finds nobody by an unknown number, a legacy one or an unknown ULID', function (string $reference): void {
    $this->artisan('user:find', ['reference' => $reference])->expectsOutputToContain('There is no such owner listing or contact request.')->assertFailed();
})->with(['10000799', '100001', '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'x']);
