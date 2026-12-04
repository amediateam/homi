<?php

namespace App\Services\Requests;

use App\Enums\ContactRequestStatus;

/**
 * The answer of `ContactRequestService::create()`: the status the seeker sees, and whether this call created the
 * request (`201`) or found the open one (`200`).
 */
final readonly class ContactRequestResult
{
    public function __construct(public ContactRequestStatus $status, public bool $created) {}
}
