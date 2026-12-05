<?php

/*
 * WP-51, "Arch — TelegramArchTest", part 1: under `App\Telegram` only `App\Telegram\Rendering` escapes, formats numbers,
 * strips tags or translates — so every text a user sees goes through `BotText`, `Html` and `BotFormat` — and only
 * `App\Telegram\Client` talks HTTP, so every Bot API call goes through the one client of WP-50 (its token handling,
 * retries and metrics). Part 2 (`ReplyKeyboard` only in an allow-list) comes with the keyboards in part B.
 */

arch('formats and translates only in App\Telegram\Rendering')
    ->expect('App\Telegram')
    ->not->toUse(['htmlspecialchars', 'number_format', 'strip_tags', '__', 'trans', 'trans_choice', 'Illuminate\Support\Facades\Lang'])
    ->ignoring('App\Telegram\Rendering');

arch('talks HTTP only in App\Telegram\Client')
    ->expect('App\Telegram')
    ->not->toUse(['Illuminate\Support\Facades\Http', 'Illuminate\Http\Client', 'GuzzleHttp', 'curl_init', 'file_get_contents', 'fsockopen'])
    ->ignoring('App\Telegram\Client');
