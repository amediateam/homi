<?php

namespace App\Services\Privacy;

use App\Services\Analytics\DeletionResult;
use App\Services\Analytics\PostHogClient;
use App\Services\Privacy\Contracts\PersonEraser;

/** The person deletion of HOMI's PostHog project (WP-47): `PostHogClient::deletePerson()`, its events with it. */
final readonly class PostHogPersonEraser implements PersonEraser
{
    public function __construct(private PostHogClient $client) {}

    public function erase(string $distinctId): DeletionResult
    {
        return $this->client->deletePerson($distinctId);
    }
}
