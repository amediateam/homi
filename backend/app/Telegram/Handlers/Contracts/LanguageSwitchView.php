<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Updates\BotContext;

/**
 * What a language button shows once the locale is switched (WP-52, "Callback actions"): the welcome re-rendered
 * (`WelcomeLanguageView`, no origin argument) or, from WP-56, the `/settings` panel (origin `s`). The locale of
 * `$ctx` is the one before the switch; a view reads the new one itself.
 */
interface LanguageSwitchView
{
    /** @return list<object> the replies, in order */
    public function replies(BotContext $ctx): array;
}
