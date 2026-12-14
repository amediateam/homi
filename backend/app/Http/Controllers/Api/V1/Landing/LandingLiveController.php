<?php

namespace App\Http\Controllers\Api\V1\Landing;

use App\Exceptions\Sources\SourceUnavailable;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\LandingLiveResource;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Dedoc\Scramble\Attributes\Header;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `GET /landing/live` (WP-13, RES-010): public and cacheable; names follow `Accept-Language`. */
class LandingLiveController extends ApiController
{
    /** @throws SourceUnavailable */
    #[Header('ETag', type: 'string')]
    #[Header('Cache-Control', type: 'string')]
    #[Header('Last-Modified', type: 'string')]
    #[Header('Vary', type: 'string')]
    #[Header('ETag', type: 'string', status: 304)]
    #[Header('Cache-Control', type: 'string', status: 304)]
    #[Header('Vary', type: 'string', status: 304)]
    #[Header('Cache-Control', type: 'string', status: 503)]
    #[Response(status: 304, description: 'The ETag matches the current representation.')]
    #[Response(status: 503, description: 'The configured data source is unavailable.')]
    public function __invoke(Request $request, SourceManager $sources): JsonResponse
    {
        $context = SourceContext::fromRequest($request);
        $resolved = $sources->landing('source.landing.live', $context);

        $data = $resolved->source->live($context);
        $response = $this->sourced(new LandingLiveResource($data), $resolved->driver);
        LandingResponse::cache($response, $request, $data->generatedAt);

        return $response;
    }
}
