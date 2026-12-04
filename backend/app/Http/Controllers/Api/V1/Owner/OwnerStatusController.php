<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\OwnerListingStatus;
use App\Enums\SourceDriver;
use App\Exceptions\Owner\OwnerCabinetDisabled;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\UpdateOwnerStatusRequest;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingView;
use App\Services\Owner\OwnerStatuses;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;

/**
 * `PUT /owner/listings/{id}/status` (WP-80; native since WP-84 part B): pause, resume, let or remove. The ways down
 * stay open while the switch is off (DEC-81); a resume is a content write and answers `403 owner_disabled` then.
 */
class OwnerStatusController extends ApiController
{
    public function __invoke(UpdateOwnerStatusRequest $request, string $id, OwnerStatuses $statuses, OwnerListingView $view): JsonResponse
    {
        $status = $request->enum('status', OwnerListingStatus::class) ?? OwnerListingStatus::Active;

        if ($status === OwnerListingStatus::Active && ! Config::boolean('owner.enabled')) {
            throw new OwnerCabinetDisabled;
        }

        $listing = $statuses->change(OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id), $status);

        return $this->sourced(new OwnerListingResource($view->one($listing->load('photos'))), SourceDriver::Native);
    }
}
