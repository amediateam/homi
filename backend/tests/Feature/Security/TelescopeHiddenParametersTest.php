<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\RequestWatcher;

/*
 * WP-70, "Where a value could leak", row Telescope: the lists of hidden headers and parameters as a whole, outside
 * `local`. Each flow's own test names the entries it needs (`SignInRedactionTest`, `TelescopeRedactionTest`,
 * `RequestLeakTest`, `ContactTest`, `TranslationTest`); this one fails when an entry disappears or is added without
 * review, and shows that a request Telescope keeps holds none of the values.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('hides exactly the reviewed headers, request parameters and answer parameters outside local', function (): void {
    expect(app()->environment())->toBe('testing')
        ->and(array_values(array_unique(Telescope::$hiddenRequestHeaders)))->toEqualCanonicalizing([
            'authorization', 'php-auth-pw', 'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token',
            'x-telegram-bot-api-secret-token', strtolower(config()->string('legacy.auth.header')),
        ])
        ->and(array_values(array_unique(Telescope::$hiddenRequestParameters)))->toEqualCanonicalizing([
            'password', 'password_confirmation', '_token', 'init_data', 'initData', 'phone', 'lat', 'lon', 'message', 'move_in',
        ])
        ->and(array_values(array_unique(Telescope::$hiddenResponseParameters)))->toEqualCanonicalizing([
            'data.phone', 'data.phone_display', 'data.call_url', 'data.text', 'data.token',
        ]);
});

it('stores a kept request with every hidden header, parameter and answer value masked', function (): void {
    config(['telescope.record_all' => true]);
    $planted = [];
    $value = function (string $name) use (&$planted): string {
        return $planted[] = 'planted'.bin2hex($name);
    };
    $answer = [];
    foreach (array_unique(Telescope::$hiddenResponseParameters) as $parameter) {
        data_set($answer, $parameter, $value($parameter));
    }
    Route::post('_test/telescope', fn () => response()->json($answer + ['kept' => 'answer-kept']))->name('test.telescope');
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_KEPT' => 'header-kept'];
    foreach (array_unique(Telescope::$hiddenRequestHeaders) as $header) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] = $value('header '.$header);
    }
    $body = ['kept' => 'parameter-kept'];
    foreach (array_unique(Telescope::$hiddenRequestParameters) as $parameter) {
        $body[$parameter] = $value('body '.$parameter);
    }
    (new RequestWatcher(['size_limit' => 64]))->register(app());
    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $this->call('POST', '/_test/telescope', server: $server, content: json_encode($body, JSON_THROW_ON_ERROR))->assertOk();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $stored = DB::table('telescope_entries')->where('type', 'request')->sole()->content;

    expect($stored)->toContain('answer-kept', 'header-kept', 'parameter-kept')
        ->and(count($planted))->toBeGreaterThanOrEqual(23)
        ->and(array_values(array_filter($planted, fn (string $secret): bool => str_contains($stored, $secret))))->toBe([]);
});
