<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\OwnerPlaceRequest;
use App\Http\Resources\Api\V1\OwnerPlaceResource;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Http\JsonResponse;

/**
 * `GET /owner/place` (WP-80; native since WP-84, DEC-79): the city and district of a point from HOMI's boundaries,
 * either `null` outside them. No IP lookup (DEV-061).
 */
class OwnerPlaceController extends ApiController
{
    public function __invoke(OwnerPlaceRequest $request, PlaceLookup $places): JsonResponse
    {
        return $this->sourced(new OwnerPlaceResource($places->at(new GeoPoint($request->lat(), $request->lon()))), SourceDriver::Native);
    }
}
