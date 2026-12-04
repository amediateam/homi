<?php

namespace App\Events\Requests;

use App\Enums\OwnerRequestAction;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The owner answered a request (WP-85), one event per action: WP-89 tells the seeker on `give`, with «📞 Показать номер»,
 * which discloses through `ContactService` (DEC-52). Dispatched after commit; the request id and the action only.
 */
final class RequestAnswered
{
    use Dispatchable;

    public function __construct(public readonly string $requestId, public readonly OwnerRequestAction $action) {}
}
