<?php

namespace Tests\Support;

/**
 * The text form of the no-trace tests (WP-55 part B's `UserQueryNoTraceTest`, WP-56's `OwnerContactNoTraceTest`):
 * every key and string in the value, each string also decoded from JSON and from PHP serialisation where it is one, so
 * a text stored with escaped Unicode (Telescope's content, a JSON column) or serialised (a cache value) is found as
 * written.
 */
final class NoTrace
{
    public static function text(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            $array = (array) $value;

            return implode("\n", array_map(static fn (int|string $key, mixed $item): string => $key."\n".self::text($item), array_keys($array), $array));
        }

        if (! is_string($value)) {
            return (string) json_encode($value);
        }

        $decoded = json_decode($value, true);
        $unserialised = str_contains($value, ':{') || str_starts_with($value, 's:') ? @unserialize($value, ['allowed_classes' => false]) : false;

        return $value
            .(is_array($decoded) || is_string($decoded) ? "\n".self::text($decoded) : '')
            .($unserialised !== false ? "\n".self::text($unserialised) : '');
    }
}
