<?php

/*
|--------------------------------------------------------------------------
| Brand (WP-51, DEC-40)
|--------------------------------------------------------------------------
|
| Every name, handle and address of HOMI that a bot text or a button shows comes from here, never from a catalogue:
| `App\Support\Brand` reads these values and `App\Telegram\Rendering\BotText` fills the placeholders `:brand`, `:bot`,
| `:support`, `:site` and `:operator` from them. `BrandWordsTest` fails on a brand word, a `t.me/` link or an `@handle` in
| `backend/lang/**`.
|
| - `operator`: the company that runs HOMI, without its legal form (the catalogues write `ООО`, `MChJ`, `LLC`). The
|   privacy texts name it (WP-70); the landing's own copy is `operator` of `@homi/i18n`'s `messages/privacy`.
| - `bot_username` and `support_username` read the env names of `config/telegram.php` (`telegram.bot.username`,
|   `telegram.support.username`; no second env name). This file is loaded before `telegram.php`, so it reads the env
|   itself instead of `config('telegram…')`. A leading `@` is allowed; `Brand` answers an unusable name as empty.
| - `site_url` (BRAND_SITE_URL): the landing site; `:site` shows its host. Blank means https://homi.uz.
| - `miniapp_url` (TELEGRAM_MINIAPP_URL): the Mini App's address for `web_app` buttons (WP-52); blank leaves it unset,
|   so no button points at a wrong host. `.env.example` names the local value.
| - `privacy_url` (BRAND_PRIVACY_URL): one privacy page for every language; blank leaves it unset, and
|   `Brand::privacyUrl()` gives the site's page of the reader's language (`/privacy/`, `/uz/privacy/`, `/en/privacy/`).
| - `llm_vendor` (BRAND_LLM_VENDOR, WP-56): the display name of the language-model provider configured for the bot's
|   queries (WP-55), named by `/privacy`. No default: the repository names no vendor (DEC-55). While a provider is
|   configured and this is blank, the privacy text names the provider's configuration name; while none is configured,
|   it says that no language model is used (`App\Telegram\Rendering\PrivacyText`).
|
| A blank env value is the default, as if the key were absent.
*/

$value = static function (string $key): ?string {
    $raw = env($key);

    return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
};

$site = rtrim($value('BRAND_SITE_URL') ?? 'https://homi.uz', '/');

return [
    'name' => 'HOMI',
    'operator' => 'HOMITECH',
    'bot_username' => $value('TELEGRAM_BOT_USERNAME'),
    'support_username' => $value('TELEGRAM_SUPPORT_USERNAME'),
    'site_url' => $site,
    'miniapp_url' => $value('TELEGRAM_MINIAPP_URL'),
    'privacy_url' => $value('BRAND_PRIVACY_URL'),
    'llm_vendor' => $value('BRAND_LLM_VENDOR'),
];
