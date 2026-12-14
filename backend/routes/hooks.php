<?php

use App\Enums\Telegram\TelegramBotKey;
use App\Http\Controllers\Webhooks\TelegramWebhookController;
use App\Http\Middleware\LimitTelegramBody;
use App\Http\Middleware\VerifyTelegramSecretToken;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Third-party webhooks — served on hook.homi.* (master prompt §8)
|--------------------------------------------------------------------------
| The hook.* nginx vhost forwards only /telegram/* (and /up); everything else is 404 at nginx.
| Middleware group `hooks`: throttle:telegram-webhook + route bindings — no session, no CSRF.
|
| The Telegram webhook (WP-50) is bound to the host of TELEGRAM_WEBHOOK_URL (`telegram.webhook.host`), read when the
| routes are registered, so the right secret on any other host is a 404 (SEC-031). An environment without the URL
| (`hook.invalid`) registers no webhook route at all: 404 on every host, whatever the request's Host header says.
| Order: the group's limiter (bot + address) → the secret (403) → the body limits (413, 415) → the ledger.
*/

$telegramHost = config('telegram.webhook.host');

if (is_string($telegramHost) && $telegramHost !== '' && $telegramHost !== 'hook.invalid') {
    Route::domain($telegramHost)->group(function (): void {
        Route::post('/telegram/webhook', TelegramWebhookController::class)
            ->middleware([VerifyTelegramSecretToken::class, LimitTelegramBody::class])
            ->defaults('bot', TelegramBotKey::Main->value)
            ->name('hooks.telegram');

        Route::post(TelegramBotIdentity::SUPPORT_PATH, TelegramWebhookController::class)
            ->middleware([VerifyTelegramSecretToken::class, LimitTelegramBody::class])
            ->defaults('bot', TelegramBotKey::Support->value)
            ->name('hooks.telegram.support');
    });
}
