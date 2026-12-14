<?php

namespace App\Http\Controllers\Api\V1\Landing;

use App\Exceptions\Sources\SourceUnavailable;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Landing\LandingPinsRequest;
use App\Http\Resources\Api\V1\LandingPinsResource;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Dedoc\Scramble\Attributes\Header;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

/** `GET /landing/pins` (WP-13, RES-011): public and cacheable; names follow `Accept-Language`. */
class LandingPinsController extends ApiController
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
    public function __invoke(LandingPinsRequest $request, SourceManager $sources): JsonResponse
    {
        $context = SourceContext::fromRequest($request);
        $resolved = $sources->landing('source.landing.pins', $context);

        $data = $resolved->source->pins($request->deal(), $context);
        $response = $this->sourced(new LandingPinsResource($data), $resolved->driver);
        LandingResponse::cache($response, $request, $data->generatedAt);

        return $response;
    }
}
