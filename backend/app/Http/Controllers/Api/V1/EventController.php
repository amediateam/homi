<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Analytics\EventNotForwarded;
use App\Http\Requests\Api\V1\StoreEventRequest;
use App\Models\User;
use App\Services\Analytics\EventIngest;
use Dedoc\Scramble\Attributes\BodyParameter;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * `POST /events` (WP-11 contract, stored since WP-47). Before this point a request without a valid token is `401
 * unauthenticated` (not reported, so never above `info`; SEC-REQ-022), a body over 8 KB `413 payload_too_large`
 * (`StoreEventRequest`), and an event over the limiter `v1-events` a `204` that drops it. Here the answer is `204` at
 * once and the event is handed to `EventIngest` after the response is sent (`defer()`: run by the HTTP kernel's
 * terminate step for an answer under `400`, in tests at the end of the test request as well). Everything the write
 * needs is read before deferring. A failure of the write ("An event was not stored.") and a failure to forward a stored
 * row to PostHog ("A stored event was not forwarded to PostHog.") are logged apart, with the request id and the
 * exception class only.
 * While `sources.native_stubs` is on, `NativeStubs::event()` answers as WP-11 did and nothing is stored.
 */
class EventController extends ApiController
{
    // `props` is validated in StoreEventRequest::after(), which the export does not read.
    #[BodyParameter('props', required: false, type: 'array<string, mixed>')]
    public function __invoke(StoreEventRequest $request, EventIngest $ingest): Response
    {
        $user = $request->user();
        $name = (string) $request->string('name');
        $props = $request->input('props', []);
        $requestId = $request->attributes->get('request_id');

        if ($user instanceof User && is_array($props)) {
            defer(function () use ($ingest, $user, $name, $props, $requestId): void {
                try {
                    $ingest->ingest($user, $name, $props);
                } catch (EventNotForwarded $e) {
                    Log::error('A stored event was not forwarded to PostHog.', ['request_id' => $requestId, 'exception' => $e->getPrevious() !== null ? $e->getPrevious()::class : $e::class]);
                } catch (Throwable $e) {
                    Log::error('An event was not stored.', ['request_id' => $requestId, 'exception' => $e::class]);
                }
            });
        }

        return $this->noContent();
    }
}
