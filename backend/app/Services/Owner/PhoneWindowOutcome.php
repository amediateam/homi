<?php

namespace App\Services\Owner;

use App\Enums\OwnerRejectReason;
use App\Models\OwnerListing;

/** A confirmation and its refusal, including refusals that leave a published listing active. */
final readonly class PhoneWindowOutcome
{
    public function __construct(public ?OwnerListing $listing, public ?OwnerRejectReason $refused = null) {}
}
