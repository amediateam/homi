<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingView;
use App\Services\Owner\PhoneWindow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /owner/listings/{id}/phone-request` (WP-80; native since WP-84 part B): opens the ten-minute phone window and
 * answers the listing; the client then asks Telegram for the contact and polls the listing (BR-API-170).
 */
class OwnerPhoneRequestController extends ApiController
{
    public function __invoke(Request $request, string $id, PhoneWindow $window, OwnerListingView $view): JsonResponse
    {
        $listing = $window->open(OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id));

        return $this->sourced(new OwnerListingResource($view->one($listing->load('photos'))), SourceDriver::Native);
    }
}
