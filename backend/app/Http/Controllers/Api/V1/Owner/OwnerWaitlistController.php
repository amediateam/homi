<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Http\Controllers\Api\V1\ApiController;
use App\Services\Owner\OwnerSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PUT /owner/waitlist` (WP-80; native since WP-84 part B): idempotent, `204`; `GET /me` says `owner.waitlisted` (no
 * Wave 1 screen calls it, DEC-82).
 */
class OwnerWaitlistController extends ApiController
{
    public function __invoke(Request $request, OwnerSummary $owner): Response
    {
        $owner->waitlist($this->signedInUser($request));

        return response()->noContent();
    }
}
