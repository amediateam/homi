<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\UpdateOwnerListingRequest;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Http\Resources\Api\V1\OwnerListingsResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingService;
use App\Services\Owner\OwnerListingView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The owner's listings (WP-80; native since WP-84): the list, a new draft, the listing, a change of its form and the
 * delete of a draft or a rejected listing. Every query is scoped to the caller, so another user's id is `404`
 * (SEC-REQ-014). The stub bodies of WP-80 answer from `NativeOwnerStubs` while `sources.native_stubs` is on.
 */
class OwnerListingController extends ApiController
{
    public function __construct(private readonly OwnerListingService $listings, private readonly OwnerListingView $view) {}

    /** `GET /owner/listings`: every listing of the caller, drafts and history included, newest first. */
    public function index(Request $request): JsonResponse
    {
        return $this->sourced(new OwnerListingsResource($this->view->all($this->signedInUser($request))), SourceDriver::Native);
    }

    /**
     * `POST /owner/listings`: the caller's untouched draft (`200`, DEV-054) whatever the limit, else `409 owner_limit`
     * at the limit, else a new draft (`201`).
     */
    public function store(Request $request): JsonResponse
    {
        [$draft, $created] = $this->listings->draft($this->signedInUser($request));
        $resource = new OwnerListingResource($this->view->one($draft->load('photos')));

        if (! $created) {
            return $this->sourced($resource, SourceDriver::Native);
        }

        return $this->sourced($resource, SourceDriver::Native, status: 201);
    }

    /** `GET /owner/listings/{id}`: also the phone poll; with the owner's writes the only answer with the true point. */
    public function show(Request $request, string $id): JsonResponse
    {
        return $this->sourced(new OwnerListingResource($this->view->one($this->own($request, $id)->load('photos'))), SourceDriver::Native);
    }

    /** `PATCH /owner/listings/{id}`: the changed form keys; a published listing changes at once (DEC-80). */
    public function update(UpdateOwnerListingRequest $request, string $id): JsonResponse
    {
        $listing = $this->listings->update($this->own($request, $id), $request->changes());

        return $this->sourced(new OwnerListingResource($this->view->one($listing->load('photos'))), SourceDriver::Native);
    }

    /** `DELETE /owner/listings/{id}`: a draft or a rejected listing (DEV-056); anything else is locked. */
    public function destroy(Request $request, string $id): Response
    {
        $this->listings->destroy($this->own($request, $id));

        return response()->noContent();
    }

    /** The caller's listing; another user's or a missing one is `404 not_found`. */
    private function own(Request $request, string $id): OwnerListing
    {
        return OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id);
    }
}
