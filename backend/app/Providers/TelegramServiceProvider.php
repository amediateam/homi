<?php

namespace App\Providers;

use App\Enums\Telegram\UpdateKind;
use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Handlers\AppCommand;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Handlers\ChatMemberHandler;
use App\Telegram\Handlers\CommandFallback;
use App\Telegram\Handlers\FavCommand;
use App\Telegram\Handlers\GroupChatHandler;
use App\Telegram\Handlers\HelpCommand;
use App\Telegram\Handlers\InterimHandler;
use App\Telegram\Handlers\LanguageCallback;
use App\Telegram\Handlers\NonTextMessageHandler;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\PingCommand;
use App\Telegram\Handlers\StartCommand;
use App\Telegram\Handlers\WelcomeLanguageView;
use App\Telegram\Updates\HandlerRegistry;
use App\Telegram\Updates\UpdateProcessor;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Support\ServiceProvider;

/**
 * The bot (WP-51): the router is the update processor of WP-50's ledger job, and the handler registry and the sticker
 * registry are one instance per application. The conversation store is per user and bot: a handler reaches it through
 * `BotContext::conversation()` (`ConversationStore::for()`), so it needs no binding.
 *
 * The registrations live in the registry's factory (`handlers()`), so a fresh registry — a test that forgets the
 * instance — is the application's own. Each package adds its lines there: WP-52 `/start`, the interim replies (none of
 * them a radar entry, its section 9) and the membership handler (its section 8); WP-53 `/fav` with its pages (`fl`),
 * the card buttons (`cd`) and the "open this listing" buttons (`ln`); the factory is a static closure, so it keeps no provider (and no test's application) alive.
 *
 * WP-54 part A binds the radar wizard's step graph (without an end step: the review lands with part B) and registers
 * nothing: `new` and `nw` stay with `InterimHandler` until part B, so the wizard is reachable in the tests only.
 */
class TelegramServiceProvider extends ServiceProvider
{
    /** The views of a language button by its origin argument (`''` = none, the welcome); WP-56 adds `s`. */
    public const array LANGUAGE_VIEWS = ['' => WelcomeLanguageView::class];

    public function register(): void
    {
        $this->app->singleton(HandlerRegistry::class, static fn (): HandlerRegistry => self::handlers(new HandlerRegistry));
        $this->app->singleton(StickerRegistry::class);
        $this->app->bind(StepGraph::class, static fn (): StepGraph => StepGraph::wizard());
        $this->app->bind(UpdateProcessor::class, UpdateRouter::class);
        $this->app->when(LanguageCallback::class)->needs('$views')->give(self::LANGUAGE_VIEWS);
    }

    /** The application's handlers, in the order of the dispatch table of WP-51. */
    public static function handlers(HandlerRegistry $registry): HandlerRegistry
    {
        return $registry
            ->command('start', StartCommand::class)
            ->command('app', AppCommand::class)
            ->command('help', HelpCommand::class)
            ->command('ping', PingCommand::class)
            ->command('fav', FavCommand::class)
            ->commandFallback(CommandFallback::class)
            ->callback('lg', LanguageCallback::class)
            ->callback('nw', InterimHandler::class)
            ->callback('cd', CardCallback::class)
            ->callback('ln', OpenListingByNumber::class)
            ->callback('fl', FavCommand::class)
            ->message(UpdateKind::ChatMember, ChatMemberHandler::class)
            ->messageFallback(NonTextMessageHandler::class)
            ->nonPrivate(GroupChatHandler::class);
    }
}
