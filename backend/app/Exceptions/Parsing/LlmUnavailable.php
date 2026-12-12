<?php

namespace App\Exceptions\Parsing;

use RuntimeException;

/**
 * The language model gave no answer (WP-55): `reason` is `not_configured`, `feature_off` or `cap_reached` (refused
 * before any call) or `timeout` or `provider_error` (the call failed). The caller answers with the not-understood
 * reply and retries nothing. Never carries the provider's exception: its message may hold a request or response body.
 */
final class LlmUnavailable extends RuntimeException
{
    public const string NOT_CONFIGURED = 'not_configured';

    public const string FEATURE_OFF = 'feature_off';

    public const string CAP_REACHED = 'cap_reached';

    public const string TIMEOUT = 'timeout';

    public const string PROVIDER_ERROR = 'provider_error';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("The language model is unavailable ({$reason}).");
    }
}
