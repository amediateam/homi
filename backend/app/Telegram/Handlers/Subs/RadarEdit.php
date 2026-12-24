<?php

namespace App\Telegram\Handlers\Subs;

use App\Enums\Telegram\ConversationKind;
use App\Exceptions\Radar\RadarDuplicate;
use App\Exceptions\Radar\RadarsDisabled;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Telegram\SendStarterList;
use App\Models\Radar;
use App\Services\Radar\RadarService;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Search\SearchFiltersNormaliser;
use App\Support\Telegram\BotRadarWrite;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Conversations\RadarWizard\EditScreenStep;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Conversations\RadarWizard\WizardRun;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarCardRenderer;
use App\Telegram\Rendering\RadarScreenText;
use App\Telegram\Rendering\RadarSummaryRenderer;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\QueueJob;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `✏️ Изменить` of the radar card (WP-55; BOT-066, BOT-067, BTN-055, BTN-056, TXT-BOT-011, TXT-BOT-033, BR-BOT-069).
 *
 * - `begin()` (`k1:sb:<radar>:ed`): a `WizardEdit` conversation (`ConversationStore::begin()`, replacing any other, so
 *   the buttons of an older edit or wizard are outdated) with the radar as `editRadar`, seeded with all 25 keys of its
 *   filters and its tenant (`WizardState::seeded()`, mode `edit_radar`, `returnTo = edit_screen`, every step of the
 *   branch answered); the pressed card becomes the edit screen (`EditScreenStep`), silently. A retry of the row gets the
 *   same conversation back. Codes the reference data no longer has (a district, zone, renovation or appliance;
 *   `SearchFiltersNormaliser::withoutRetiredCodes()`) are left out of the seed, so the edit's presses normalise and a
 *   save stores the radar without them; the edit screen's summary shows the radar as it will be saved. An edit never
 *   widens a radar silently (M1): when a list loses every code (`WizardState::$retired`), the edit screen carries the
 *   notice `radar.retired.<area, renovation or appliances>` and the save is refused with it until the area step is
 *   answered again; renovation and appliances have no step in the bot, so such a radar is changed in the Mini App. A
 *   radar whose city left the reference data opens on the default city of a new wizard (`moveToDefaultCity()`), and
 *   the edit screen says why the city changed (`radar.retired.city`) until the area step is answered; nothing is stored
 *   before `✅ Сохранить`, which takes the draft as the screen shows it.
 * - `save()`: called by `SaveRadar` inside its lock and its per-row memo for a `WizardEdit`. The radar is found through
 *   the actor's relation again; the draft goes through the normaliser once more with the wizard's tenant (SEC-REQ-017),
 *   the saved message is drawn from those normalised filters — the ones stored — and they replace the radar's filters
 *   with `RadarService::update()` inside `BotRadarWrite::run()` (`PUT` keeps `active`). It answers a memo `SaveRadar` keeps for the row and turns into replies with `replies()`:
 *   - saved: toast TXT-BOT-075; an active radar's message becomes TXT-BOT-034 (`✅ Радар включён`, the summary, the
 *     count of listings not sent before, left out at none) as legacy; a paused radar, which stays paused, gets `radar.updated_paused` with
 *     the paused status line (Q-BOT-030); with `bot.dev031` on every save is titled `radar.updated` with the real status
 *     line (LB-BOT-021). Then `SendStarterList` with the starter of the update — the radar's new matches never sent
 *     before (BR-BOT-049) — without sticker and without tip;
 *   - gone (deleted elsewhere during the edit): the alert TXT-BOT-039 and the message becomes the list;
 *   - refused: `RadarDuplicate` → toast `radar.twin_exists`, nothing changes and the edit screen stays; the switch →
 *     `radar.soon`; any other failure → `common.error`.
 *
 * Nothing of the radar's filters is logged.
 */
final readonly class RadarEdit
{
    public function __construct(private RadarService $radars, private SearchFiltersNormaliser $normaliser) {}

    /** @return list<Reply> */
    public function begin(BotContext $ctx, Radar $radar): array
    {
        $wizard = app(Wizard::class);

        $stored = $radar->searchFilters()->toArray();

        try {
            $kept = $this->normaliser->withoutRetiredCodes($stored);
        } catch (SourceUnavailable) {
            return [new Toast(BotText::plain('common.source_unavailable', [], $ctx->locale))];
        }

        $state = WizardState::seeded(SearchFilters::fromNormalised($kept), 'edit_radar', EditScreenStep::KEY, []);

        try {
            if (! $this->normaliser->knowsCity($radar->city)) {
                self::moveToDefaultCity($wizard->run($ctx, new Conversation(ConversationKind::WizardEdit, 'draft0', null)), $state);
            }
        } catch (FilterRejected|SourceUnavailable) {
            return [new Toast(BotText::plain('common.source_unavailable', [], $ctx->locale))];
        }

        $state->answered = array_map(static fn ($step): string => $step->key(), $wizard->graph()->shown($state));
        $state->step = EditScreenStep::KEY;
        $state->row = $ctx->ledgerRowId;
        $state->outcome = 'e';
        $state->retired = self::retired($stored, $kept);

        $conversation = $ctx->conversation()->begin(ConversationKind::WizardEdit, $ctx->messageId, $state->toData(), editRadar: $radar->id);
        $conversation->step ??= EditScreenStep::KEY;
        $state = WizardState::fromConversation($conversation) ?? $state;

        try {
            $message = $wizard->render($wizard->run($ctx, $conversation), $state);
        } catch (SourceUnavailable) {
            $ctx->conversation()->forget();

            return [new Toast(BotText::plain('common.source_unavailable', [], $ctx->locale))];
        }

        $state->writeTo($conversation);
        $ctx->conversation()->update($conversation);

        return [new SilentAnswer, new EditMessage($message->text, $message->keyboard, $conversation->messageId ?? $ctx->messageId)];
    }

    /**
     * The draft of a radar whose city is gone, in the city a new wizard starts with: the districts, the zones and the
     * area drawn on the map belonged to the old city and go; the metro and «Не дороже рынка» stay only where the new city
     * has them (`WizardRun::change()`).
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    private static function moveToDefaultCity(WizardRun $run, WizardState $state): void
    {
        $city = $run->defaultCity();
        $run->change($state, static fn (array $draft): array => [...$draft, 'city' => $city, 'districts' => [], 'zones' => [], 'polygon' => null]);
        $state->cityReplaced = true;
    }

    /**
     * What the edit lost to the reference data (M1): `area` when every district or every zone of the radar is gone,
     * `renovation` or `appliances` when all of those are; a list that only got shorter is not listed.
     *
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $kept
     * @return list<string>
     */
    private static function retired(array $stored, array $kept): array
    {
        $retired = [];

        foreach (['districts' => 'area', 'zones' => 'area', 'renovation' => 'renovation', 'appliances' => 'appliances'] as $key => $notice) {
            if (is_array($stored[$key] ?? null) && $stored[$key] !== [] && ($kept[$key] ?? null) === []) {
                $retired[] = $notice;
            }
        }

        return array_values(array_unique($retired));
    }

    /**
     * The save of an edit, as a memo of what to answer (`replies()`): `edit` true, and `refused` (kind, key, limit) for
     * a refusal, `gone` for a radar deleted meanwhile, else what the saved message and the starter list need.
     *
     * @return array<string, mixed>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    public function save(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $ctx = $run->ctx;
        $base = ['sid' => $conversation->sid, 'edit' => true, 'message' => $conversation->messageId ?? $ctx->messageId];
        $radar = $conversation->editRadar === null ? null : $ctx->user->radars()->find($conversation->editRadar);

        if (! $radar instanceof Radar) {
            return [...$base, 'gone' => true];
        }

        $filters = $run->normalise([...$state->filters()->toArray(), 'tenant' => $state->tenant]);
        $rows = RadarSummaryRenderer::rows($filters, $run->locale, $run->reference);

        try {
            $mutation = BotRadarWrite::run(fn () => $this->radars->update($ctx->user, $radar, $filters, null, $run->locale, $run->context->currency ?? null));
        } catch (ModelNotFoundException) {
            return [...$base, 'gone' => true];
        } catch (RadarDuplicate) {
            return [...$base, 'refused' => ['toast', 'radar.twin_exists', '']];
        } catch (RadarsDisabled) {
            return [...$base, 'refused' => ['toast', 'radar.soon', '']];
        } catch (Throwable $failure) {
            Log::warning('bot.radar_edit.save_failed', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);

            return [...$base, 'refused' => ['toast', 'common.error', '']];
        }

        $saved = $mutation->radar;

        if ($mutation->changed) {
            app(BotEvents::class)->radar($ctx->user, 'bot_radar_updated', $saved, 'subs');
        }

        return [
            ...$base,
            'radar' => $saved->id,
            'user' => $ctx->user->id,
            'rows' => $rows,
            'active' => $saved->active,
            'status' => RadarCardRenderer::statusKey($saved),
            'count' => $mutation->starter->count,
            'numbers' => $mutation->starter->numbers,
        ];
    }

    /**
     * The replies of a saved or vanished edit, rebuilt from its memo, so a retry of the row returns the same list.
     *
     * @param  array<array-key, mixed>  $memo
     * @return list<Reply>
     */
    public static function replies(BotContext $ctx, array $memo): array
    {
        $locale = $ctx->locale;
        $messageId = is_int($memo['message'] ?? null) ? $memo['message'] : null;

        if (($memo['gone'] ?? false) === true) {
            return [new Alert(BotText::plain('stale.alert', [], $locale)), SubsCommand::list($ctx, edit: true, messageId: $messageId)];
        }

        $radar = is_string($memo['radar'] ?? null) ? $memo['radar'] : '';
        $user = is_int($memo['user'] ?? null) ? $memo['user'] : 0;
        $numbers = array_values(array_filter(is_array($memo['numbers'] ?? null) ? $memo['numbers'] : [], is_int(...)));
        $keyboard = InlineKeyboard::make()
            ->callback(BotText::plain('radar.open_list', [], $locale), CallbackCodec::encode('sb', '0', 'ls'))
            ->callback(BotText::plain('buttons.new_radar', [], $locale), CallbackCodec::encode('nw'));
        $replies = [
            new Toast(BotText::plain('toasts.saved', [], $locale)),
            new EditMessage(RadarScreenText::editSaved(
                array_values(array_filter(is_array($memo['rows'] ?? null) ? $memo['rows'] : [], is_string(...))),
                ($memo['active'] ?? false) === true,
                is_int($memo['count'] ?? null) ? $memo['count'] : 0,
                is_string($memo['status'] ?? null) ? $memo['status'] : 'subs.card.status_paused',
                $locale,
            ), $keyboard, $messageId),
        ];

        if ($numbers !== []) {
            $replies[] = new QueueJob(new SendStarterList($user, $radar, $numbers, false));
        }

        return $replies;
    }
}
