<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingView;
use App\Services\Owner\OwnerPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /owner/listings/{id}/publish` (WP-80; native since WP-84 part B): the refusals and the checks of
 * `OwnerPublisher`; `200` with the listing, active with its number, or held (`held: true`) by the realtor signal.
 */
class OwnerPublishController extends ApiController
{
    public function __invoke(Request $request, string $id, OwnerPublisher $publisher, OwnerListingView $view): JsonResponse
    {
        $listing = $publisher->publish(OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id));

        return $this->sourced(new OwnerListingResource($view->one($listing->load('photos'))), SourceDriver::Native);
    }
}
