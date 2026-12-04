<?php

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Requests\SeekerFirstName;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DatabaseScan;
use Tests\Support\InitDataSigner;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "The seeker's first name" (DEC-76, SEC-039): the name comes from the signed launch data of the request, only
 * after the verification, normalised, stored in `contact_requests.seeker_first_name` alone; no other field of the value
 * and no log line holds it. The window is the session's lifetime (24 hours).
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->seeker = RequestFixtures::seeker();
    RequestFixtures::listing(['number' => 10000001]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

/** @param  array<string, mixed>  $overrides  body keys */
function sfPost(object $test, array $overrides = []): TestResponse
{
    return $test->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($test->seeker, $overrides));
}

it('stores the first name of a value signed for the seeker', function (): void {
    sfPost($this)->assertCreated();

    expect(ContactRequest::query()->sole()->seeker_first_name)->toBe('Dilnoza');
});

it('refuses a value that is not the seeker\'s, expired, tampered, or over 4 096 bytes with 422 naming init_data, and writes no row', function (string $case): void {
    $init = match ($case) {
        'another user' => RequestFixtures::initData($this->seeker, ['user' => ['id' => InitDataSigner::TELEGRAM_USER_ID + 1]]),
        'expired' => RequestFixtures::initData($this->seeker, at: now()->subHours(24)->subMinute()->getTimestamp()),
        'bad hash' => InitDataSigner::tamper(RequestFixtures::initData($this->seeker), 'auth_date', (string) (now()->getTimestamp() - 5)),
        'a forged field' => InitDataSigner::tamper(RequestFixtures::initData($this->seeker), 'query_id', 'AAHforged'),
        'over 4096 bytes' => RequestFixtures::initData($this->seeker, ['query_id' => str_repeat('a', 4100)]),
        'no hash' => 'auth_date='.now()->getTimestamp(),
        'future' => RequestFixtures::initData($this->seeker, at: now()->addMinutes(5)->getTimestamp()),
    };

    sfPost($this, ['init_data' => $init])->assertStatus(422)->assertJsonValidationErrors(['init_data'])->assertJsonPath('code', 'validation_failed');

    expect(ContactRequest::query()->count())->toBe(0);
})->with(['another user', 'expired', 'bad hash', 'a forged field', 'over 4096 bytes', 'no hash', 'future']);

it('accepts a value up to the session lifetime old, the window of this method only', function (): void {
    sfPost($this, ['init_data' => RequestFixtures::initData($this->seeker, at: now()->subHours(23)->subMinutes(59)->getTimestamp())])->assertCreated();

    expect(ContactRequest::query()->count())->toBe(1);
});

it('refuses a body without init_data, or with an array in its place, and echoes none of it', function (): void {
    $body = RequestFixtures::body($this->seeker);
    unset($body['init_data']);
    $this->postJson('/api/v1/listings/10000001/contact-request', $body)->assertStatus(422)->assertJsonValidationErrors(['init_data']);

    $response = sfPost($this, ['init_data' => ['hash' => 'x']])->assertStatus(422)->assertJsonValidationErrors(['init_data']);
    $bad = sfPost($this, ['init_data' => InitDataSigner::tamper(RequestFixtures::initData($this->seeker), 'hash', 'deadbeef')])->assertStatus(422);

    expect(json_encode($response->json()))->not->toContain('hash')
        ->and($bad->getContent())->not->toContain('deadbeef')->not->toContain('Dilnoza')->not->toContain('query_id');
});

it('stores null for a value without first_name, with an empty one, and with a name of spaces only', function (?string $name): void {
    sfPost($this, ['init_data' => RequestFixtures::initData($this->seeker, ['user' => ['first_name' => $name]])])->assertCreated();

    expect(ContactRequest::query()->sole()->seeker_first_name)->toBeNull();
})->with([
    'absent' => [null],
    'empty' => [''],
    'spaces' => ['    '],
    'tabs and newlines' => ["\t \n"],
    'only invisible' => ["\u{200B}\u{202E}\u{E000}"],
]);

it('stores a name cut at 64 characters, counting characters and not bytes', function (): void {
    sfPost($this, ['init_data' => RequestFixtures::initData($this->seeker, ['user' => ['first_name' => str_repeat('Я', 80)]])])->assertCreated();

    $name = ContactRequest::query()->sole()->seeker_first_name;

    expect($name)->toBe(str_repeat('Я', 64))->and(mb_strlen((string) $name))->toBe(64);
});

it('stores a name without bidi overrides, zero-width and private-use characters, with one space and NFC', function (): void {
    $raw = "  \u{202E}Dil\u{200B}noza\u{E000}   \tK\u{0301}\u{0007}an  ";

    sfPost($this, ['init_data' => RequestFixtures::initData($this->seeker, ['user' => ['first_name' => $raw]])])->assertCreated();

    expect(ContactRequest::query()->sole()->seeker_first_name)->toBe('Dilnoza '.Normalizer::normalize("K\u{0301}", Normalizer::FORM_C).'an');
});

it('normalises a name the way the service does', function (?string $raw, ?string $expected): void {
    expect(SeekerFirstName::normalise($raw))->toBe($expected);
})->with([
    'plain' => ['Dilnoza', 'Dilnoza'],
    'null' => [null, null],
    'composed' => ["e\u{0301}", "\u{00E9}"],
    'right-to-left mark' => ["\u{200F}Ali\u{200E}", 'Ali'],
    'word joiner and BOM' => ["\u{2060}Ali\u{FEFF}", 'Ali'],
    'control characters' => ["Al\u{0000}i\u{007F}", 'Ali'],
    'runs of whitespace' => ["Ali   Vali\u{00A0}\u{00A0}Soliev", 'Ali Vali Soliev'],
    'trailing space after the cut' => [str_repeat('a', 63).' b', str_repeat('a', 63)],
    'invalid utf-8' => ["Ali\xFF", null],
]);

it('keeps last_name, username and photo_url of the launch value out of the database, and the first name out of every other column', function (): void {
    sfPost($this)->assertCreated();

    $hits = DatabaseScan::find(['Karimova', 'dilnoza_k', 'userpic', 'AAHdF6IQAAAAAN0XohDhrOrc', 'Wq3-8Rk1Q0cJ9fF4n2Lh7xYb6Vd5Tg0sZe1']);
    $names = DatabaseScan::find(['Dilnoza']);

    expect($hits)->toBe([])
        ->and($names)->toBe(['contact_requests.seeker_first_name = Dilnoza'])
        ->and(User::query()->findOrFail($this->seeker->id)->getAttributes())->not->toContain('Dilnoza');
});

it('logs neither the name nor the launch value, for a request that succeeds or one that is refused', function (): void {
    config(['logging.default' => 'null']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    $good = RequestFixtures::initData($this->seeker);
    $hash = (string) InitDataSigner::field($good, 'hash');
    $bad = InitDataSigner::tamper(RequestFixtures::initData($this->seeker, ['user' => ['first_name' => 'Zebra']]), 'auth_date', '1');

    sfPost($this, ['init_data' => $bad])->assertStatus(422);
    sfPost($this, ['init_data' => RequestFixtures::initData($this->seeker, at: now()->subDays(3)->getTimestamp())])->assertStatus(422);
    sfPost($this, ['init_data' => $good])->assertCreated();

    $text = implode("\n", $logged);

    expect($text)->not->toContain('Dilnoza')->not->toContain('Zebra')->not->toContain($hash)->not->toContain('query_id')
        ->not->toContain('AAHdF6IQAAAAAN0XohDhrOrc')->not->toContain('Karimova')->not->toContain('dilnoza_k')->not->toContain('init_data=');
});
