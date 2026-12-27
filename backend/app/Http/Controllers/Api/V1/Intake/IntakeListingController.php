<?php

namespace App\Http\Controllers\Api\V1\Intake;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Intake\StoreIntakeListingsRequest;
use App\Http\Resources\Api\V1\IntakeListingResource;
use App\Http\Resources\Api\V1\IntakeResultResource;
use App\Models\Source;
use App\Models\SourceListing;
use App\Services\Intake\IntakeService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The intake of the collectors (WP-102, ADR-0009); the contract is `docs/api/intake.md`. */
class IntakeListingController extends ApiController
{
    /**
     * Push listings.
     *
     * Takes 1 to 100 events and answers one result per item, in the same order. Needs the header `Idempotency-Key`: a
     * repeat with the same key and body answers `200` with the first result.
     */
    public function store(StoreIntakeListingsRequest $request, IntakeService $intake): JsonResponse
    {
        $outcome = $intake->accept($this->source($request), $request->idempotencyKey(), hash('sha256', $request->getContent()), $request->items());

        return $this->success(IntakeResultResource::collection($outcome->results), status: $outcome->replayed ? 200 : 202);
    }

    /**
     * Show what HOMI holds of a listing.
     *
     * For the collector's reconciliation; another source's listing answers `404`.
     */
    public function show(Request $request, string $externalId): JsonResponse
    {
        $listing = SourceListing::query()->whereBelongsTo($this->source($request))->where('external_id', $externalId)->firstOrFail();

        return $this->success(new IntakeListingResource($listing));
    }

    /** @throws AuthenticationException */
    private function source(Request $request): Source
    {
        $actor = $this->actor($request);

        return $actor instanceof Source ? $actor : throw new AuthenticationException;
    }
}
