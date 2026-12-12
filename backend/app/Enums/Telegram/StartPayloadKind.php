<?php

namespace App\Enums\Telegram;

/**
 * What a `/start` payload is (WP-52, `04` §6.1): a landing button (`s_web…`), an SEO page (`s_seo…`), the survey share
 * (`s_friend`), any other `s_<source>`, the Mini App's `l_<number>`, or anything else. Stored in
 * `user_attributions.kind`.
 */
enum StartPayloadKind: string
{
    case Web = 'web';
    case Seo = 'seo';
    case Friend = 'friend';
    case Source = 'source';
    case AppListing = 'app_listing';
    case OwnerNew = 'owner_new';
    case OwnerPhone = 'owner_phone';
    case Unknown = 'unknown';
}
