<?php

namespace App\Telegram\Handlers;

use App\Services\Identity\SettingsService;
use App\Telegram\Handlers\Contracts\LanguageSwitchView;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\SettingsPanelRenderer;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * The `/settings` panel after a language button (WP-56, BOT-025 from the panel, BTN-070): `k1:lg:<code>:s`. WP-52's
 * `LanguageCallback` has saved the language and switched the chat's command menu; this view answers with the toast
 * `Сохранил ✅` and re-renders the pressed panel, both in the new language.
 */
final readonly class SettingsLanguageView implements LanguageSwitchView
{
    public function __construct(private SettingsService $settings, private SettingsPanelRenderer $panel) {}

    public function replies(BotContext $ctx): array
    {
        $locale = BotLocale::for($ctx->user, null);
        $panel = $this->panel->render($this->settings->get($ctx->user), $locale);

        return [new Toast(BotText::plain('toasts.saved', [], $locale)), new EditMessage($panel->text, $panel->keyboard)];
    }
}
