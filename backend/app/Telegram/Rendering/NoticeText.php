<?php

namespace App\Telegram\Rendering;

use App\Services\Listings\PhoneMasker;
use SensitiveParameter;

final class NoticeText
{
    public static function mask(#[SensitiveParameter] string $text): string
    {
        $clean = (string) preg_replace('/[\p{Cf}\p{Co}\p{Cs}]/u', '', $text);
        $clean = (string) preg_replace('/\p{Nd}{7,}/u', '***', $clean);

        return PhoneMasker::mask($clean);
    }
}
