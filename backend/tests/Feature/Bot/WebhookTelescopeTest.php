<?php

use App\Http\Controllers\Webhooks\TelegramWebhookController;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/*
 * WP-50 (security review M1): Telescope keeps no request of the Telegram webhook, in any environment, failed ones
 * included. On the servers every request answered 5xx is kept and the hidden parameters mask top-level keys only, so a
 * webhook request that failed (no ledger key, no pepper, a failed insert) would keep the raw update: names, usernames,
 * texts with phone numbers, keyboard addresses. Known by its controller or by its decoded path, as `isCallPage()`.
 */

/** Whether every Telescope filter keeps the entry. */
function webhookTelescopeKeeps(IncomingEntry $entry): bool
{
    return collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));
}

/** @param  array<string, mixed>  $content */
function webhookRequestEntry(array $content): IncomingEntry
{
    return IncomingEntry::make($content + ['payload' => ['update_id' => 1, 'message' => ['from' => ['first_name' => 'Synthetic', 'username' => 'synthetic_user'], 'text' => '+998000000001']]])->type(EntryType::REQUEST);
}

it('keeps no webhook request, failed or not, whether every entry is recorded or only the failed ones', function (bool $recordAll, string $uri, ?string $action, int $status): void {
    config(['telescope.record_all' => $recordAll]);

    expect(webhookTelescopeKeeps(webhookRequestEntry(['uri' => $uri, 'controller_action' => $action, 'response_status' => $status])))->toBeFalse();
})->with([
    'failed only' => [false],
    'record all' => [true],
])->with([
    'failed insert' => ['/telegram/webhook', TelegramWebhookController::class, 500],
    'unavailable' => ['/telegram/webhook', TelegramWebhookController::class, 503],
    'by controller elsewhere' => ['/somewhere', TelegramWebhookController::class, 500],
    'by controller with a method' => ['/somewhere', TelegramWebhookController::class.'@__invoke', 500],
    'by path, no controller' => ['/telegram/webhook', null, 500],
    'doubled slash and case' => ['//TELEGRAM//webhook', null, 500],
    'encoded slash' => ['/telegram%2Fwebhook', null, 500],
    'refused secret' => ['/telegram/webhook?x=1', null, 403],
]);

it('still keeps the other failed requests', function (string $uri, ?string $action): void {
    config(['telescope.record_all' => false]);

    expect(webhookTelescopeKeeps(webhookRequestEntry(['uri' => $uri, 'controller_action' => $action, 'response_status' => 500])))->toBeTrue();
})->with([
    ['/api/v1/me', 'App\Http\Controllers\Api\V1\MeController'],
    ['/telegramx', null],
    ['/api/v1/telegram/webhook', null],
]);
