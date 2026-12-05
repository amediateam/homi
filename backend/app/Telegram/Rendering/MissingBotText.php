<?php

namespace App\Telegram\Rendering;

use LogicException;

/** A bot text is missing from the catalogue; thrown under `testing` only (WP-51). The message names the key and locale. */
final class MissingBotText extends LogicException
{
    public static function of(string $key, string $locale): self
    {
        return new self("The bot text {$key} is missing in {$locale}.");
    }
}
