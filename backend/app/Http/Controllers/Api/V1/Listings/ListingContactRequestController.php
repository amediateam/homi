<?php

namespace App\Http\Controllers\Api\V1\Listings;

use App\Enums\SourceDriver;
use App\Exceptions\Requests\RequestClosed;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Listings\StoreContactRequestRequest;
use App\Http\Resources\Api\V1\ContactRequestResultResource;
use App\Services\Listings\ListingNumber;
use App\Services\Requests\ContactRequestService;
use App\Services\Requests\RequestForm;
use Illuminate\Http\JsonResponse;

/**
 * `POST /listings/{number}/contact-request` (WP-80 contract, API-054; WP-85): a native number goes to
 * `ContactRequestService` — `201 {status: pending}` for a new request, `200` with the current status for an open one;
 * a legacy number to WP-87's relay of a `gate` listing, which does not exist yet, so it answers `409 request_closed`
 * (DEC-75). The raw `init_data` is handed to the service only after the listing's checks, so a request on a closed
 * listing never costs a verification. While `sources.native_stubs` is on, `NativeOwnerStubs::contactRequest()`
 * answers instead (WP-40).
 */
class ListingContactRequestController extends ApiController
{
    public function __invoke(StoreContactRequestRequest $request, int $number, ContactRequestService $requests): JsonResponse
    {
        if (! ListingNumber::isNative($number)) {
            throw new RequestClosed;
        }

        $result = $requests->create($this->signedInUser($request), $number, RequestForm::fromRequest($request), $request->string('init_data')->toString());

        if (! $result->created) {
            return $this->sourced(new ContactRequestResultResource($result->status), SourceDriver::Native);
        }

        return $this->sourced(new ContactRequestResultResource($result->status), SourceDriver::Native, status: 201);
    }
}
