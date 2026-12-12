<?php

namespace App\Services\Telegram;

/**
 * The real length of a voice message (WP-55, BOT-056): Telegram sends a voice as Ogg Opus, whose pages carry a granule
 * position counted in samples at 48 kHz, whatever the input rate (RFC 7845 §4). The length is the largest granule
 * position of the stream divided by 48 000; the pre-skip is not subtracted, so it errs long.
 *
 * Every page is walked from the first byte: each must start with `OggS` and version 0 and fit inside the bytes with its
 * segment table, and the first must carry the `OpusHead` packet. Anything else — other bytes, a cut file, a stream
 * without a positive granule position — has no length (`null`), and the caller treats it as too long. The page
 * checksums are not verified: the file's sender could forge them as easily as the granules, and the byte cap bounds
 * the audio either way.
 */
final class OggOpusDuration
{
    /** The granule rate of Ogg Opus, in samples a second. */
    public const int RATE = 48_000;

    /** The seconds of an Ogg Opus stream, or `null` when the bytes are not one. */
    public static function seconds(#[\SensitiveParameter] string $bytes): ?float
    {
        $length = strlen($bytes);
        $at = 0;
        $granule = 0;

        while ($at < $length) {
            if ($length - $at < 27 || substr($bytes, $at, 4) !== 'OggS' || ord($bytes[$at + 4]) !== 0) {
                return null;
            }

            $segments = ord($bytes[$at + 26]);
            $data = $at + 27 + $segments;

            if ($data > $length) {
                return null;
            }

            $lacing = $segments === 0 ? [] : unpack('C*', substr($bytes, $at + 27, $segments));
            $end = $data + array_sum($lacing === false ? [] : $lacing);

            if ($end > $length || ($at === 0 && substr($bytes, $data, 8) !== 'OpusHead')) {
                return null;
            }

            $position = unpack('P', substr($bytes, $at + 6, 8));
            $value = $position === false ? 0 : (int) $position[1];
            $granule = max($granule, $value);
            $at = $end;
        }

        return $granule > 0 ? $granule / self::RATE : null;
    }
}
