<?php

namespace App\Providers;

use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Conversations\RadarWizard\ReviewStep;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\TypedAmountInput;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Handlers\AppCommand;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Handlers\ChatMemberHandler;
use App\Telegram\Handlers\CommandFallback;
use App\Telegram\Handlers\FavCommand;
use App\Telegram\Handlers\FirstRadarTip;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\FreeTextQuery;
use App\Telegram\Handlers\GroupChatHandler;
use App\Telegram\Handlers\HelpCommand;
use App\Telegram\Handlers\LanguageCallback;
use App\Telegram\Handlers\Moderation\ModerationCallback;
use App\Telegram\Handlers\NewRadarCommand;
use App\Telegram\Handlers\NonTextMessageHandler;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\Owner\ContactMessage;
use App\Telegram\Handlers\Owner\OwnerCancelInput;
use App\Telegram\Handlers\Owner\OwnerCommand;
use App\Telegram\Handlers\Owner\OwnerPhoneCancelInput;
use App\Telegram\Handlers\Owner\OwnerRemoveCallback;
use App\Telegram\Handlers\PingCommand;
use App\Telegram\Handlers\PrivacyCommand;
use App\Telegram\Handlers\PrivacyDeleteCallback;
use App\Telegram\Handlers\Requests\RequestAnswerCallback;
use App\Telegram\Handlers\SettingsCallback;
use App\Telegram\Handlers\SettingsCommand;
use App\Telegram\Handlers\SettingsLanguageView;
use App\Telegram\Handlers\StartCommand;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Handlers\VoiceQuery;
use App\Telegram\Handlers\WelcomeLanguageView;
use App\Telegram\Owner\CabinetContactInterceptor;
use App\Telegram\Updates\Contracts\ContactInterceptor;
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
 * WP-54 binds the radar wizard's step graph with the review as its end step and registers its entries with the radar
 * mark of WP-51 (DEC-51: «скоро» while radars are off): `/new` and `nw` (`NewRadarCommand`, taken from the interim
 * list), `wz` (`Wizard`), the awaited `amount` of either wizard kind (`TypedAmountInput`) and the tip's `tp`
 * (`FirstRadarTip`).
 *
 * WP-55 registers `/subs` and the radar screens' action `sb` (`SubsCommand`, taken from the interim list, replacing
 * WP-54's interim `sb`) with the radar mark — every `sb` operation, pause and delete included, answers «скоро» while
 * radars are off — and the poll «Нашли жильё?» (`fp`, `FoundPoll`) without it: a poll exists only after a pause or a
 * delete. It binds the edit screen of a saved radar into the wizard's step graph (`StepGraph::wizard()`). Part B
 * registers the text handler (`FreeTextQuery`) and the voice handler (`VoiceQuery`) with the radar mark — while radars
 * are off a phrase or a voice answers «скоро» and reaches no language model — in place of WP-52's interim answer to a
 * text; the message fallback keeps every other kind.
 *
 * WP-56 registers `/settings` with its buttons `st` and the headers' `nop` (`SettingsCommand`, `SettingsCallback`) and
 * the panel's language view for origin `s` (`SettingsLanguageView`); `/owner` (`OwnerCommand`), the removal `ow`
 * (`OwnerRemoveCallback`), the contact handler (`ContactMessage`) and the owner conversation's awaited `contact`
 * (`OwnerCancelInput`, which takes a typed text before `FreeTextQuery`, decision L4), and the label `owner.cancel`
 * for `Отмена` after that conversation expired (R1); `/privacy` (`PrivacyCommand`) and the deletion `pv`
 * (`PrivacyDeleteCallback`), both `blockFree` (S2) — each taken from the interim list, which is empty since, and none
 * of them a radar entry.
 */
class TelegramServiceProvider extends ServiceProvider
{
    /** The views of a language button by its origin argument (`''` = none, the welcome; `s` = the `/settings` panel, WP-56). */
    public const array LANGUAGE_VIEWS = ['' => WelcomeLanguageView::class, 's' => SettingsLanguageView::class];

    public function register(): void
    {
        $this->app->singleton(HandlerRegistry::class, static fn (): HandlerRegistry => self::handlers(new HandlerRegistry));
        $this->app->singleton(StickerRegistry::class);
        $this->app->bind(StepGraph::class, static fn (): StepGraph => StepGraph::wizard(new ReviewStep));
        $this->app->bind(UpdateProcessor::class, UpdateRouter::class);
        $this->app->bind(ContactInterceptor::class, CabinetContactInterceptor::class);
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
            ->command('new', NewRadarCommand::class, radar: true)
            ->command('subs', SubsCommand::class, radar: true)
            ->command('settings', SettingsCommand::class)
            ->command('owner', OwnerCommand::class)
            ->command('privacy', PrivacyCommand::class, blockFree: true)
            ->commandFallback(CommandFallback::class)
            ->callback('lg', LanguageCallback::class)
            ->callback('nw', NewRadarCommand::class, radar: true)
            ->callback('wz', Wizard::class, radar: true)
            ->callback('sb', SubsCommand::class, radar: true)
            ->callback('fp', FoundPoll::class)
            ->callback('tp', FirstRadarTip::class, radar: true)
            ->callback('cd', CardCallback::class)
            ->callback('rq', RequestAnswerCallback::class)
            ->callback('mo', ModerationCallback::class)
            ->callback('ln', OpenListingByNumber::class)
            ->callback('fl', FavCommand::class)
            ->callback('st', SettingsCallback::class)
            ->callback('nop', SettingsCallback::class)
            ->callback('ow', OwnerRemoveCallback::class)
            ->callback('pv', PrivacyDeleteCallback::class, blockFree: true)
            ->input(ConversationKind::WizardNew, 'amount', TypedAmountInput::class, radar: true)
            ->input(ConversationKind::WizardEdit, 'amount', TypedAmountInput::class, radar: true)
            ->input(ConversationKind::Owner, 'contact', OwnerCancelInput::class)
            ->input(ConversationKind::OwnerPhone, 'contact', OwnerPhoneCancelInput::class)
            ->label('owner.cancel', OwnerCancelInput::class)
            ->message(UpdateKind::Text, FreeTextQuery::class, radar: true)
            ->message(UpdateKind::Voice, VoiceQuery::class, radar: true)
            ->message(UpdateKind::Contact, ContactMessage::class)
            ->message(UpdateKind::ChatMember, ChatMemberHandler::class)
            ->messageFallback(NonTextMessageHandler::class)
            ->nonPrivate(GroupChatHandler::class);
    }
}
