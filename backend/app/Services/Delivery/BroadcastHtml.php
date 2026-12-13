<?php

namespace App\Services\Delivery;

use App\Telegram\Rendering\Html;
use DomainException;

final class BroadcastHtml
{
    private const string ENTITY = '&(?:lt|gt|amp|quot|#(?:[0-9]+|[xX][0-9a-fA-F]+));';

    private const array FORMATTING = ['b', 'strong', 'i', 'em', 'u', 's', 'tg-spoiler'];

    private const array TAGS = [...self::FORMATTING, 'code', 'pre', 'blockquote', 'a'];

    /** The inline tags a `blockquote` may hold (WP-57 G19): no nested `blockquote` and no `pre`. */
    private const array INLINE = [...self::FORMATTING, 'code', 'a'];

    /** Validate the submitted markup and measure decoded text in UTF-16 code units. */
    public static function validate(#[\SensitiveParameter] string $html, string $locale): void
    {
        if (! mb_check_encoding($html, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $html) === 1) {
            throw new DomainException("{$locale}: invalid text encoding or control character.");
        }

        $open = [];
        $visible = '';
        $offset = 0;
        $length = strlen($html);
        $pattern = '~\G(?:[^<>&]+|<[^<>]+>|'.self::ENTITY.')~';

        while ($offset < $length) {
            if (preg_match($pattern, $html, $match, 0, $offset) !== 1) {
                throw new DomainException("{$locale}: malformed HTML or unsupported entity.");
            }

            $token = $match[0];
            $offset += strlen($token);

            if ($token[0] === '<') {
                self::tag($token, $open, $locale);
            } else {
                $visible .= $token[0] === '&' ? self::decodeEntity($token, $locale) : $token;
            }
        }

        if ($open !== []) {
            throw new DomainException("{$locale}: mismatched tags.");
        }

        if (mb_trim($visible) === '') {
            throw new DomainException("{$locale}: message text is empty.");
        }

        if (strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')) / 2 > Html::TEXT_LIMIT) {
            throw new DomainException("{$locale}: message exceeds 4096 UTF-16 code units.");
        }
    }

    /** @param list<string> $open */
    private static function tag(#[\SensitiveParameter] string $token, array &$open, string $locale): void
    {
        if (preg_match('~^</([a-z-]+)>$~D', $token, $match) === 1 && in_array($match[1], self::TAGS, true)) {
            if (array_pop($open) !== $match[1]) {
                throw new DomainException("{$locale}: mismatched tags.");
            }

            return;
        }

        if (preg_match('~^<a[ \t]+href=(["\'])(.*?)\1>$~D', $token, $match) === 1) {
            $href = $match[2];

            if (preg_match('~^(?:[^&"\'\x00-\x20\\\\]|'.self::ENTITY.')+$~D', $href) !== 1
                || ! Html::allowed((string) preg_replace_callback('~'.self::ENTITY.'~', fn (array $entity): string => self::decodeEntity($entity[0], $locale), $href))) {
                throw new DomainException("{$locale}: link is outside the allow-list or has an invalid href.");
            }

            $tag = 'a';
        } elseif (preg_match('~^<([a-z-]+)>$~D', $token, $match) === 1 && $match[1] !== 'a' && in_array($match[1], self::TAGS, true)) {
            $tag = $match[1];
        } else {
            throw new DomainException("{$locale}: unsupported tag or attribute.");
        }

        foreach ($open as $parent) {
            if (($parent === 'pre' && $tag === 'code' && end($open) === 'pre')
                || ($parent === 'blockquote' && in_array($tag, self::INLINE, true))
                || (in_array($parent, self::FORMATTING, true) && ! in_array($tag, ['pre', 'code'], true))
                || (in_array($tag, self::FORMATTING, true) && ! in_array($parent, ['pre', 'code'], true))) {
                continue;
            }

            throw new DomainException("{$locale}: unsupported tag nesting.");
        }

        $open[] = $tag;
    }

    private static function decodeEntity(#[\SensitiveParameter] string $entity, string $locale): string
    {
        $decoded = html_entity_decode($entity, ENT_QUOTES | ENT_HTML401, 'UTF-8');

        if ($decoded === $entity) {
            throw new DomainException("{$locale}: invalid character entity.");
        }

        return $decoded;
    }
}
