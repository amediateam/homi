<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Updates\LedgerResult;
use App\Telegram\Updates\UpdateLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Telegram Bot API webhook (WP-50, KV-TG-002): reached only on the hook host, with the right secret and a JSON body
 * within the limits (`routes/hooks.php`). It decodes the body and hands the update to `UpdateLedger::accept()`, which
 * stores it once and queues its job; the answer comes at once, before any processing.
 *
 * - a new update of an allowed type, or a type outside the list: `200 {"ok":true}`;
 * - the same (`bot_id`, `update_id`) again: `200 {"ok":true,"duplicate":true}` (Telegram retries only on non-2xx);
 * - a body that is not a JSON object with a positive integer `update_id`: `400 {"ok":false}`, logged with the request
 *   id only (no body, no header);
 * - an exception of the ledger (database down, key missing) is not caught: `5xx`, and Telegram delivers it again.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, UpdateLedger $ledger): JsonResponse
    {
        try {
            $update = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $update = null;
        }

        if (! is_array($update) || array_is_list($update) || ! is_int($update['update_id'] ?? null) || $update['update_id'] <= 0) {
            Log::warning('telegram.webhook.malformed');

            return new JsonResponse(['ok' => false], 400);
        }

        return new JsonResponse($ledger->accept($update, TelegramBotIdentity::forRequest($request)->key) === LedgerResult::Duplicate ? ['ok' => true, 'duplicate' => true] : ['ok' => true]);
    }
}
