<?php

namespace App\Http\Controllers\Api\V1\Landing;

use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Adds the cache validators for a localized landing representation. */
final class LandingResponse
{
    public static function cache(JsonResponse $response, Request $request, string $generatedAt): void
    {
        $body = $response->getData(true);
        $json = json_encode([
            'data' => $body['data'],
            'meta' => ['source' => $body['meta']['source']],
        ], JSON_THROW_ON_ERROR);
        $etag = '"'.hash('sha256', $json).'"';

        $response->headers->set('Cache-Control', 'public, max-age=300, stale-while-revalidate=1800');
        $response->setEtag($etag)
            ->setLastModified(new DateTimeImmutable($generatedAt))
            ->setVary('Accept-Language', false);

        foreach ($request->getETags() as $candidate) {
            $weak = str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate;

            if ($weak === $etag || $candidate === '*') {
                $response->setNotModified();

                return;
            }
        }
    }
}
