<?php

namespace App\Services\Analytics;

/**
 * The outcome of one person deletion in PostHog (`PostHogClient::deletePerson()`, WP-47): `deleted` (PostHog found
 * the person and queued the deletion of the person, its events and its recordings — the deletion itself is
 * asynchronous), `not_found` (PostHog knows no person with the id: done as well), `retry` (a connection failure or
 * `408`, `429`, `5xx`, a success other than `202` with an integer `persons_found`, or an answer that reports deletion
 * errors: ask again later), `refused` (any other answer, such
 * as `401` or a `403` naming a missing scope: asking again will not help) and `skipped_not_configured` (the private
 * API host, the project id or the personal key is blank: nothing was sent). `httpStatus` is PostHog's status, `null`
 * when nothing was answered.
 */
final readonly class DeletionResult
{
    public const string DELETED = 'deleted';

    public const string NOT_FOUND = 'not_found';

    public const string RETRY = 'retry';

    public const string REFUSED = 'refused';

    public const string SKIPPED_NOT_CONFIGURED = 'skipped_not_configured';

    /** @param  self::DELETED|self::NOT_FOUND|self::RETRY|self::REFUSED|self::SKIPPED_NOT_CONFIGURED  $status */
    public function __construct(public string $status, public ?int $httpStatus = null) {}

    /** Whether PostHog holds nothing more of the person, or will not once its queued deletion runs. */
    public function done(): bool
    {
        return $this->status === self::DELETED || $this->status === self::NOT_FOUND;
    }

    public function retryable(): bool
    {
        return $this->status === self::RETRY;
    }
}
