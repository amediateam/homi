<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\LanguageSwitchView;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\WelcomeRenderer;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * The welcome after a language button (WP-52, section 4 step 1): a silent answer — no toast — and the pressed message
 * edited into the welcome of the new language, with current counters and the other two languages in its third row.
 */
final readonly class WelcomeLanguageView implements LanguageSwitchView
{
    public function __construct(private WelcomeRenderer $welcome) {}

    public function replies(BotContext $ctx): array
    {
        return [new SilentAnswer, $this->welcome->edit($ctx->user, BotLocale::for($ctx->user, null))];
    }
}
