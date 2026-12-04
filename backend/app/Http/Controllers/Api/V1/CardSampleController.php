<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SourceDriver;
use App\Http\Resources\Api\V1\CardSampleResource;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\Stub\StubResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /settings/card-sample` on stubs (intake of legacy `index-BnFvC-Ft.js`, API-036): the bot sends one sample
 * listing card in the user's saved card style. Native; the stub sends nothing and answers `sent: true`, or `false`
 * for the scenario `card_sample_unsent` (the bot could not reach the chat). WP-53 and WP-57 send the real card.
 *
 * Where stubs are forbidden (`sources.allow_stub` off, WP-48) it answers `503 source_unavailable` without reporting an
 * error, which the Mini App shows as «Пример не отправился — вид всё равно сохранён»; no stub body reaches a real user
 * before WP-57.
 */
class CardSampleController extends ApiController
{
    public function __invoke(Request $request, StubResponder $stubs, SourceConfig $sources): JsonResponse
    {
        if (! $sources->allowStub()) {
            // An answer, not a thrown `SourceUnavailable`: every tap would otherwise file an error report until WP-57.
            return $this->error('The card sample is not sent before the bot can send it.', 503, code: 'source_unavailable');
        }

        $context = $stubs->check($request);

        return $this->sourced(new CardSampleResource($context->scenario !== 'card_sample_unsent'), SourceDriver::Stub);
    }
}
