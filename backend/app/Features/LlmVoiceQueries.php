<?php

namespace App\Features;

/**
 * The kill switch of the voice queries (WP-55, SEC-REQ-044): a Pennant feature of the global scope only, off until the
 * team switches it on with `php artisan llm:feature voice-queries on`. Off, `LlmGateway` refuses the transcription
 * (`feature_off`) and the bot answers a voice with the not-understood reply without downloading it; the parse of a
 * transcript stays gated by `LlmQueryParsing` as well.
 *
 * Separate from the text switch because the audio reaches the transcription provider unmasked: an exception to
 * SEC-REQ-042 that needs the product owner's legal decision (ЗРУ-547) before voice is switched on.
 */
final class LlmVoiceQueries
{
    /** The name Pennant stores. */
    public string $name = 'llm-voice-queries';

    public function resolve(mixed $scope): bool
    {
        return false;
    }
}
