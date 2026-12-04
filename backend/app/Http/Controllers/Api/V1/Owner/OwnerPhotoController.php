<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\OrderOwnerPhotosRequest;
use App\Http\Requests\Api\V1\Owner\StoreOwnerPhotoRequest;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Models\OwnerListing;
use App\Services\Owner\OwnerListingView;
use App\Services\Owner\OwnerPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * The photos of an owner listing (WP-80; native since WP-84): an upload (`201`, the listing), a delete and the order;
 * each answers the listing. Scoped to the caller: another user's listing or photo is `404`.
 */
class OwnerPhotoController extends ApiController
{
    public function __construct(private readonly OwnerPhotoService $photos, private readonly OwnerListingView $view) {}

    public function store(StoreOwnerPhotoRequest $request, string $id): JsonResponse
    {
        $file = $request->file('file');
        $listing = $this->photos->store($this->own($request, $id), $file instanceof UploadedFile ? $file : throw new \LogicException('The form request requires a file.'));

        return $this->sourced(new OwnerListingResource($this->view->one($listing->load('photos'))), SourceDriver::Native, status: 201);
    }

    public function destroy(Request $request, string $id, string $photo): JsonResponse
    {
        $listing = $this->photos->destroy($this->own($request, $id), $photo);

        return $this->sourced(new OwnerListingResource($this->view->one($listing->load('photos'))), SourceDriver::Native);
    }

    public function order(OrderOwnerPhotosRequest $request, string $id): JsonResponse
    {
        $listing = $this->photos->order($this->own($request, $id), $request->ids());

        return $this->sourced(new OwnerListingResource($this->view->one($listing->load('photos'))), SourceDriver::Native);
    }

    private function own(Request $request, string $id): OwnerListing
    {
        return OwnerListing::query()->whereBelongsTo($this->signedInUser($request))->findOrFail($id);
    }
}
