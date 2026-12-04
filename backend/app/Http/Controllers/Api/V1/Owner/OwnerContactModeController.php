<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\UpdateContactModeRequest;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingService;
use App\Services\Owner\OwnerListingView;
use Illuminate\Http\JsonResponse;

/**
 * `PUT /owner/listings/{id}/contact-mode` (WP-80; native since WP-84 part B): `request` (legacy `gate`) or `phone`
 * (legacy `open`); a locked listing is refused.
 */
class OwnerContactModeController extends ApiController
{
    public function __invoke(UpdateContactModeRequest $request, string $id, OwnerListingService $listings, OwnerListingView $view): JsonResponse
    {
        $own = OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id);
        $listing = $listings->contactMode($own, $request->string('mode')->toString());

        return $this->sourced(new OwnerListingResource($view->one($listing->load('photos'))), SourceDriver::Native);
    }
}
