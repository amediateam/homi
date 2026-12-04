<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\Currency;
use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\OwnerDemandRequest;
use App\Http\Resources\Api\V1\OwnerDemandResource;
use App\Services\Owner\DemandEstimator;
use Illuminate\Http\JsonResponse;

/**
 * `GET /owner/demand` (WP-80; native since WP-84 part B, DEC-84): the active radars that would take the flat, exact
 * from 5, `few` for 1 … 4, `0` while radars are off (DEC-51), and the usual price around the harvested median.
 */
class OwnerDemandController extends ApiController
{
    public function __invoke(OwnerDemandRequest $request, DemandEstimator $demand): JsonResponse
    {
        $answer = $demand->estimate(
            $request->string('city')->toString(),
            $request->filled('district') ? $request->string('district')->toString() : null,
            $request->filled('rooms') ? $request->integer('rooms') : null,
            $request->boolean('room'),
            $request->filled('price') ? $request->integer('price') : null,
            $request->enum('currency', Currency::class) ?? Currency::Usd,
            $this->signedInUser($request)->id,
        );

        return $this->sourced(new OwnerDemandResource($answer), SourceDriver::Native);
    }
}
