<?php

namespace App\Telegram\Handlers;

use App\Services\Telegram\LanguageSwitcher;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\LanguageSwitchView;
use App\Telegram\Updates\BotContext;
use Illuminate\Contracts\Container\Container;

/**
 * The language buttons (WP-52, "Callback actions"): `k1:lg:<ru|uz|en>[:<origin>]`. `accepts()` checks the code
 * against the allow-list and the origin against the registered views (`''` = the welcome; `s` = the `/settings`
 * panel once WP-56 registers it) — anything else is an outdated button. `handle()` switches through
 * `LanguageSwitcher` (idempotent: the same press stores the same locale and sets no menu twice), then returns the
 * view's replies.
 */
final readonly class LanguageCallback implements CallbackHandler
{
    /** @param  array<string, class-string<LanguageSwitchView>>  $views  origin => view, filled in `TelegramServiceProvider` */
    public function __construct(
        private LanguageSwitcher $switcher,
        private Container $container,
        private array $views = [],
    ) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;

        return $payload->action === 'lg' && in_array(count($args), [1, 2], true)
            && in_array($args[0], LanguageSwitcher::LOCALES, true)
            && isset($this->views[$args[1] ?? '']);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $this->switcher->switch($ctx->user, $payload->args[0]);
        $view = $this->container->make($this->views[$payload->args[1] ?? '']);

        return $view->replies($ctx);
    }
}
