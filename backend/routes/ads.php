<?php

use App\Http\Controllers\Pages\AdGoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The link of HOMI's Meta ads (WP-63, DEC-122) — served on the landing's host
|--------------------------------------------------------------------------
| No middleware group at all (`bootstrap/app.php`): no session, no cookie, no CSRF and no limiter — the controller
| counts the clicks of an address itself, so a person over the limit still reaches the bot. nginx passes `/go/` of the
| landing's host to the API's PHP and logs it without the query string, which holds the ad's tag.
*/

Route::get('/go/{code}', AdGoController::class)
    ->where('code', '[A-Za-z0-9_-]{1,64}')
    ->name('ads.go');
