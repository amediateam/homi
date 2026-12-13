<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Http\Resources\Api\V1\CardSampleResource;
use App\Services\Delivery\CardSampleSender;
use Dedoc\Scramble\Attributes\IgnoreResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /settings/card-sample` (API-036, WP-57): the bot sends one sample listing card. The access middleware can
 * refuse a request with 403 as before. Keep the existing endpoint's documented responses.
 */
class CardSampleController extends ApiController
{
    #[IgnoreResponse(403)]
    public function __invoke(Request $request, CardSampleSender $sender): JsonResponse
    {
        try {
            $sent = $sender->send($this->appUser($request));
        } catch (SourceUnavailable $failure) {
            return $this->error($failure->getMessage(), 503, code: 'source_unavailable');
        }

        return $this->sourced(new CardSampleResource($sent), SourceDriver::Native);
    }
}
