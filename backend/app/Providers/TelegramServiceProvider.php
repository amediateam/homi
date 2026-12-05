<?php

namespace App\Providers;

use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Updates\HandlerRegistry;
use App\Telegram\Updates\UpdateProcessor;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\ServiceProvider;

/**
 * The bot (WP-51): the router is the update processor of WP-50's ledger job, and the handler registry and the sticker
 * registry are one instance per application. Each later package (WP-52 … WP-56) adds its registrations in `boot()`; at
 * the end of WP-51 none is registered, so the bot answers nobody. The conversation store is per user and bot: a
 * handler reaches it through `BotContext::conversation()` (`ConversationStore::for()`), so it needs no binding.
 */
class TelegramServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HandlerRegistry::class);
        $this->app->singleton(StickerRegistry::class);
        $this->app->bind(UpdateProcessor::class, UpdateRouter::class);
    }

    public function boot(): void
    {
        //
    }
}
