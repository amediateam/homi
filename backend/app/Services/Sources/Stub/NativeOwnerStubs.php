<?php

namespace App\Services\Sources\Stub;

use App\Enums\OwnerListingStatus;
use App\Enums\SourceDriver;
use App\Exceptions\MediaException;
use App\Exceptions\Owner\OwnerCabinetDisabled;
use App\Exceptions\Owner\OwnerLimitReached;
use App\Http\Controllers\Api\V1\Owner\OwnerErrors;
use App\Http\Requests\Api\V1\Owner\OrderOwnerPhotosRequest;
use App\Http\Requests\Api\V1\Owner\OwnerDemandRequest;
use App\Http\Requests\Api\V1\Owner\OwnerPlaceRequest;
use App\Http\Requests\Api\V1\Owner\StoreOwnerPhotoRequest;
use App\Http\Requests\Api\V1\Owner\UpdateContactModeRequest;
use App\Http\Requests\Api\V1\Owner\UpdateOwnerListingRequest;
use App\Http\Requests\Api\V1\Owner\UpdateOwnerStatusRequest;
use App\Http\Resources\Api\V1\OwnerDemandResource;
use App\Http\Resources\Api\V1\OwnerListingResource;
use App\Http\Resources\Api\V1\OwnerListingsResource;
use App\Http\Resources\Api\V1\OwnerPlaceResource;
use finfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;

/**
 * The stub answers of the owner cabinet's methods whose controllers WP-84 part A replaced (WP-40's rule, see
 * `NativeStubs`): the list, a new draft, the listing, a change of its form, its delete, the three photo methods and the
 * place lookup, moved here unchanged from the WP-80 controllers; part B moved the demand alike. They answer the
 * scenarios of `StubOwner` and store nothing, so the end-to-end suite stays on stubs while `sources.native_stubs` is
 * on; no query touches the cabinet's tables then. A route parameter is read from the request (`id`, `photo`), as the container calls these methods.
 */
final readonly class NativeOwnerStubs
{
    public function __construct(private StubResponder $stubs, private StubOwner $owner) {}

    /** `GET /owner/listings`: every listing of the caller, drafts and history included, newest first. */
    public function listings(Request $request): JsonResponse
    {
        return self::sourced(new OwnerListingsResource($this->owner->listings($this->stubs->check($request))));
    }

    /** `POST /owner/listings`: the untouched draft (`200`) whatever the limit, else `409 owner_limit`, else a new draft. */
    public function store(Request $request): JsonResponse
    {
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled', 'owner_limit']));

        if ($context->scenario === 'owner_empty' || $context->scenario === 'owner_returning') {
            return self::sourced(new OwnerListingResource($this->owner->newDraft('tashkent')), 201);
        }

        $listings = $this->owner->listings($context);

        foreach ($listings->items as $item) {
            if ($item->id === StubOwner::UNTOUCHED_DRAFT) {
                return self::sourced(new OwnerListingResource($item));
            }
        }

        if (! $listings->canAdd) {
            throw new OwnerLimitReached('account', Config::integer('owner.limits.listings'));
        }

        return self::sourced(new OwnerListingResource($this->owner->newDraft('tashkent')), 201);
    }

    /** `GET /owner/listings/{id}`. */
    public function show(Request $request): JsonResponse
    {
        return self::sourced(new OwnerListingResource($this->owner->find(self::id($request), $this->stubs->check($request))));
    }

    /** `PATCH /owner/listings/{id}`. */
    public function update(UpdateOwnerListingRequest $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));

        return self::sourced(new OwnerListingResource($this->owner->update($id, $request->changes(), $context)));
    }

    /** `DELETE /owner/listings/{id}`. */
    public function destroy(Request $request): Response
    {
        $this->owner->destroy(self::id($request), $this->stubs->check($request));

        return response()->noContent();
    }

    /** `POST /owner/listings/{id}/photos`: the uploader's checks of size and type; the stub stores nothing. */
    public function storePhoto(StoreOwnerPhotoRequest $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));
        $file = $request->file('file');
        $bytes = $file instanceof UploadedFile ? (string) file_get_contents($file->getRealPath()) : '';

        if (strlen($bytes) > Config::integer('media.max_bytes')) {
            throw MediaException::tooLarge(strlen($bytes), Config::integer('media.max_bytes'));
        }

        $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream');

        if (! array_key_exists($mime, Config::array('media.allowed_mimes'))) {
            throw MediaException::unsupportedMime($mime);
        }

        return self::sourced(new OwnerListingResource($this->owner->addPhoto($id, $context)), 201);
    }

    /** `DELETE /owner/listings/{id}/photos/{photo}`. */
    public function destroyPhoto(Request $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));

        return self::sourced(new OwnerListingResource($this->owner->removePhoto($id, (string) $request->route('photo'), $context)));
    }

    /** `PUT /owner/listings/{id}/photos/order`. */
    public function orderPhotos(OrderOwnerPhotosRequest $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));

        return self::sourced(new OwnerListingResource($this->owner->orderPhotos($id, $request->ids(), $context)));
    }

    /** `PUT /owner/listings/{id}/contact-mode`. */
    public function contactMode(UpdateContactModeRequest $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));

        return self::sourced(new OwnerListingResource($this->owner->contactMode($id, $request->string('mode')->toString(), $context)));
    }

    /** `POST /owner/listings/{id}/phone-request`. */
    public function phoneRequest(Request $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled']));

        return self::sourced(new OwnerListingResource($this->owner->find($id, $context)));
    }

    /** `POST /owner/listings/{id}/publish`. */
    public function publish(Request $request): JsonResponse
    {
        $id = self::id($request);
        $this->owner->entry($id);
        $context = $this->stubs->check($request, OwnerErrors::of(['owner_disabled', 'owner_limit', 'rejected_denied', 'rejected_limit']));

        return self::sourced(new OwnerListingResource($this->owner->publish($id, $context)));
    }

    /** `PUT /owner/listings/{id}/status`: a resume is a content write, refused while the switch is off. */
    public function status(UpdateOwnerStatusRequest $request): JsonResponse
    {
        $id = self::id($request);
        $status = $request->enum('status', OwnerListingStatus::class) ?? OwnerListingStatus::Active;

        if ($status === OwnerListingStatus::Active && ! Config::boolean('owner.enabled')) {
            throw new OwnerCabinetDisabled;
        }

        $this->owner->entry($id);
        $context = $this->stubs->check($request, $status === OwnerListingStatus::Active ? OwnerErrors::of(['owner_disabled']) : []);

        return self::sourced(new OwnerListingResource($this->owner->status($id, $status, $context)));
    }

    /** `PUT /owner/waitlist`: `204`, nothing stored. */
    public function waitlist(Request $request): Response
    {
        $this->stubs->check($request);

        return response()->noContent();
    }

    /** `GET /owner/place`. */
    public function place(OwnerPlaceRequest $request): JsonResponse
    {
        $this->stubs->check($request);

        return self::sourced(new OwnerPlaceResource($this->owner->place($request->lat(), $request->lon())));
    }

    /** `GET /owner/demand` (DEC-84). Scenario: `demand_few` (`count: null`, `few: true`). */
    public function demand(OwnerDemandRequest $request): JsonResponse
    {
        return self::sourced(new OwnerDemandResource($this->owner->demand($this->stubs->check($request))));
    }

    private static function id(Request $request): string
    {
        return (string) $request->route('id');
    }

    private static function sourced(JsonResource $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data, 'meta' => ['source' => SourceDriver::Stub]], $status);
    }
}
