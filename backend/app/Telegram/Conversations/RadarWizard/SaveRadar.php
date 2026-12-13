<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Radar\RadarMutationKind;
use App\Enums\Telegram\ConversationKind;
use App\Enums\Tenant;
use App\Exceptions\Radar\RadarLimit;
use App\Exceptions\Radar\RadarsDisabled;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Telegram\SendStarterList;
use App\Models\Radar;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarMutation;
use App\Services\Radar\RadarService;
use App\Services\Radar\RadarWriteLimit;
use App\Services\Radar\Starter;
use App\Services\Radar\StarterSelector;
use App\Services\Search\FilterRejected;
use App\Support\Telegram\BotRadarWrite;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Handlers\Subs\RadarEdit;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarSavedMessage;
use App\Telegram\Rendering\RadarSummaryRenderer;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\QueueJob;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendSticker;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `✅ Сохранить` of the review (WP-54, BOT-051; SEC-REQ-015): the radar is written once, whatever the presses. Only a
 * new radar's review saves (`Wizard` answers `sv` of an edit as outdated).
 *
 * - Three repeats are told apart. A retry of the saving ledger row finds the row's memo (`bot:wz:sv:<row>`, an hour)
 *   and answers what its first run decided, so the responder sends only what it had not — also when that run died
 *   after the memo and before it marked the review saved, which the retry then does. A later row of the same review —
 *   a second tap delivered after the save — finds the review's `sid` saved (`bot:wz:saved:<user>:<sid>`, as long as a
 *   conversation lives) and is answered silently; `Wizard::accepts()` takes that `sid`, so the saved message keeps its
 *   keyboard instead of the outdated path stripping it. A row that meets the save in progress meets its lock
 *   (`Cache::lock('bot:wz:lock:<user>:<sid>', 30)`, the `array` store in tests) and is answered silently. The lock outlives the
 *   update job that holds it (`ProcessTelegramUpdateJob`, 25 s, killed past it), so slow sources inside `create()`
 *   never let a second press in, and it ends before a dead row is retried (`telegram.updates.processing_timeout`, 60 s).
 * - A run marks the review as being saved (`bot:wz:saving:<user>:<sid>`, the time, an hour) before the write. A run
 *   that finds the mark of an earlier one and the twin of its draft — written as `bot_wizard`, switched on since that
 *   mark — answers as that run would have: the earlier run wrote it and died, or failed after the write, before its
 *   memo. Its starter is selected again (the ledger keeps a listing from being sent twice). A twin switched on before
 *   the mark is `existing`. A refusal by the limit or the switch drops the mark; any other failure keeps it.
 * - Inside the lock: the summary rows first (the reference; a source that is down writes nothing), the draft through
 *   the normaliser once more with the wizard's tenant (SEC-REQ-017), then `RadarService::create()` inside
 *   `BotRadarWrite::run()` with the entry `bot_wizard`, the relax code applied when the context accepts it, the user's
 *   locale and currency. No Bot API call is made here: the replies are run by the responder after the lock is released.
 * - `created` and `reactivated`: toast TXT-BOT-075, the review edited into TXT-BOT-034 with `📡 Радар` (`k1:sb:0:ls`) ·
 *   `➕ Новый радар` (`k1:nw`), the sticker `radar_saved`, then `SendStarterList` with the starter's numbers and the tip
 *   when the radar is the user's only one and he never had the tip (BR-BOT-047) — dispatched by the responder after
 *   the sticker (`QueueJob`). `existing`: toast `radar.twin_exists` and the same text without the count, with
 *   `📡 Открыть радар` (`k1:sb:<radar>:op`); no sticker, no list. Both forget the conversation.
 * - `RadarLimit`: the alert with the limit reached (the active limit or the total cap); the review stays. Any other
 *   failure: the toast `common.error`; the review stays. A refusal is kept for its row too, so a retry of the row
 *   answers it again instead of saving.
 *
 * WP-55: the save of a `WizardEdit` (the edit screen of a saved radar) runs inside the same lock, row memo and "saved"
 * mark, but its write is `RadarEdit::save()` (`RadarService::update()`) and its replies `RadarEdit::replies()`, tagged
 * `edit` in the memo so a retry rebuilds them — no sticker, no tip, no count of a new radar. A refused edit (a twin,
 * the switch, a failure) keeps the edit screen; an edit of a radar deleted meanwhile ends the conversation like a save.
 * An edit whose seed lost every code of a list to the reference data (`WizardState::$retired`, M1) is refused with
 * its notice, before any count. The save of a new radar and the edit save count against the radar-write bucket the bot shares with the API
 * (`RadarWriteLimit`, SEC-REQ-027): over it the toast `common.slow_down`, kept for its row like any refusal, and
 * nothing is written.
 */
final readonly class SaveRadar
{
    /** Above `ProcessTelegramUpdateJob::$timeout` (25 s), below `telegram.updates.processing_timeout` (60 s). */
    private const int LOCK_SECONDS = 30;

    private const int ROW_SECONDS = 3600;

    private const int SAVED_SECONDS = 1800;

    public function __construct(private RadarService $radars, private StarterSelector $starters, private RadarEdit $editor) {}

    /** The key of the save lock of one review: per user, since a `sid` is unique only within a user's conversations. */
    public static function lockKey(int $userId, string $sid): string
    {
        return 'bot:wz:lock:'.$userId.':'.$sid;
    }

    /**
     * @return list<Reply>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    public function save(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $ctx = $run->ctx;
        $lock = Cache::lock(self::lockKey($ctx->user->id, $conversation->sid), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return [new SilentAnswer];
        }

        try {
            $memo = $ctx->ledgerRowId === null ? null : Cache::get(self::rowKey($ctx->ledgerRowId));

            if (is_array($memo) && ($memo['sid'] ?? null) === $conversation->sid) {
                if (is_array($memo['refused'] ?? null)) {
                    return [self::refusal($memo['refused'], $run->locale)];
                }

                $this->markSaved($ctx, $conversation->sid);

                return self::answer($ctx, $memo);
            }

            if (self::savedRow($ctx, $conversation->sid) !== null || ! $ctx->conversation()->matches($conversation->sid)) {
                return [new SilentAnswer];
            }

            return $conversation->kind === ConversationKind::WizardEdit ? $this->edited($run, $conversation, $state) : $this->write($run, $conversation, $state);
        } finally {
            $lock->release();
        }
    }

    /** Whether the review of this `sid` was saved: the press is then one of the repeats `afterSave()` answers. */
    public static function wasSaved(BotContext $ctx, string $sid): bool
    {
        return self::savedRow($ctx, $sid) !== null;
    }

    /**
     * The answer to a press of a review that was saved: the replies of the saving row for a retry of that row,
     * silence for any other.
     *
     * @return list<Reply>
     */
    public static function afterSave(BotContext $ctx, string $sid): array
    {
        $memo = $ctx->ledgerRowId === null ? null : Cache::get(self::rowKey($ctx->ledgerRowId));

        return is_array($memo) && ($memo['sid'] ?? null) === $sid ? self::answer($ctx, $memo) : [new SilentAnswer];
    }

    /**
     * The save of an edit (WP-55): `RadarEdit::save()` decides, the memo is kept for the row, and a save or a vanished
     * radar ends the conversation.
     *
     * @return list<Reply>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    private function edited(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $ctx = $run->ctx;

        if ($state->retired !== []) {
            return self::refuse($ctx, $conversation->sid, ['alert', 'radar.retired.'.$state->retired[0], ''], $run->locale);
        }

        if (! RadarWriteLimit::attempt($ctx->user)) {
            return self::refuse($ctx, $conversation->sid, ['toast', 'common.slow_down', ''], $run->locale);
        }

        $memo = $this->editor->save($run, $conversation, $state);

        if (is_array($memo['refused'] ?? null)) {
            /** @var array{0: 'alert'|'toast', 1: string, 2: string} $refused */
            $refused = $memo['refused'];

            return self::refuse($ctx, $conversation->sid, $refused, $run->locale);
        }

        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::rowKey($ctx->ledgerRowId), $memo, self::ROW_SECONDS);
        }

        $this->markSaved($ctx, $conversation->sid);

        return RadarEdit::replies($ctx, $memo);
    }

    /**
     * The replies of a kept memo: an edit's (`RadarEdit::replies()`) or a new radar's.
     *
     * @param  array<array-key, mixed>  $memo
     * @return list<Reply>
     */
    private static function answer(BotContext $ctx, array $memo): array
    {
        return ($memo['edit'] ?? false) === true ? RadarEdit::replies($ctx, $memo) : self::replies($memo, $ctx->locale);
    }

    /**
     * @return list<Reply>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    private function write(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $ctx = $run->ctx;

        if (! RadarWriteLimit::attempt($ctx->user)) {
            return self::refuse($ctx, $conversation->sid, ['toast', 'common.slow_down', ''], $run->locale);
        }
        $tenant = $state->tenant === null ? null : Tenant::tryFrom($state->tenant);
        $rows = RadarSummaryRenderer::rows($state->filters(), $run->locale, $run->reference, $tenant);
        $filters = $run->normalise([...$state->filters()->toArray(), 'tenant' => $state->tenant]);
        $relaxed = $state->relaxed !== null && preg_match('/^[a-z_]{1,32}$/D', $state->relaxed) === 1 ? $state->relaxed : null;
        $context = new RadarCreateContext('bot_wizard', $relaxed, $run->locale, $run->context->currency ?? 'USD');

        $savingKey = self::savingKey($ctx, $conversation->sid);
        $earlier = Cache::get($savingKey);
        $earlier = is_int($earlier) ? $earlier : null;

        if ($earlier === null) {
            Cache::put($savingKey, now()->getTimestamp(), self::ROW_SECONDS);
        }

        try {
            $mutation = BotRadarWrite::run(fn () => $this->radars->create($ctx->user, $filters, $context));
        } catch (RadarLimit $limit) {
            Cache::forget($savingKey);

            return self::refuse($ctx, $conversation->sid, ['alert', $limit->total ? 'radar.limit_total' : 'radar.limit_reached', (string) $limit->limit], $run->locale);
        } catch (RadarsDisabled) {
            Cache::forget($savingKey);

            return self::refuse($ctx, $conversation->sid, ['toast', 'radar.soon', ''], $run->locale);
        } catch (Throwable $failure) {
            Log::warning('bot.wizard.save_failed', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);

            return self::refuse($ctx, $conversation->sid, ['toast', 'common.error', ''], $run->locale);
        }

        [$existing, $starter] = $this->outcome($mutation, $earlier, $run);

        if ($mutation->kind !== RadarMutationKind::Existing) {
            $event = $mutation->kind === RadarMutationKind::Reactivated ? 'bot_radar_resumed' : 'bot_radar_created';
            app(BotEvents::class)->radar($ctx->user, $event, $mutation->radar, $state->freeText ? 'query' : 'wizard');
        }

        $memo = [
            'sid' => $conversation->sid,
            'existing' => $existing,
            'radar' => $mutation->radar->id,
            'user' => $ctx->user->id,
            'rows' => $rows,
            'count' => $existing ? null : $starter->count,
            'numbers' => $existing ? [] : $starter->numbers,
            'tip' => ! $existing && $ctx->user->first_radar_tip_sent_at === null && $ctx->user->radars()->count() === 1,
            'message' => $conversation->messageId ?? $ctx->messageId,
        ];

        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::rowKey($ctx->ledgerRowId), $memo, self::ROW_SECONDS);
        }

        $this->markSaved($ctx, $conversation->sid);

        return self::replies($memo, $run->locale);
    }

    /**
     * Whether the save answers `existing`, and the starter of its list. An `existing` twin that an earlier run of this
     * review wrote — the mark of that run (`$earlier`) set, the twin written as `bot_wizard` and switched on since —
     * is this review's save: its starter is selected again, as `create()` would have (a new radar's, or a resumed one's).
     *
     * @return array{0: bool, 1: Starter}
     */
    private function outcome(RadarMutation $mutation, ?int $earlier, WizardRun $run): array
    {
        if ($mutation->kind !== RadarMutationKind::Existing) {
            return [false, $mutation->starter];
        }

        $radar = $mutation->radar;

        if ($earlier === null || $radar->entry !== 'bot_wizard' || $radar->activatedAt()->getTimestamp() < $earlier) {
            return [true, Starter::none()];
        }

        return [false, $this->starterOf($radar, $radar->created_at->getTimestamp() >= $earlier, $run)];
    }

    private function starterOf(Radar $radar, bool $created, WizardRun $run): Starter
    {
        $user = $run->ctx->user;
        $currency = $run->context->currency ?? 'USD';

        try {
            return $created
                ? $this->starters->forCreate($user, $radar, $run->locale, $currency)
                : $this->starters->forResume($user, $radar, $run->locale, $currency);
        } catch (Throwable $failure) {
            Log::warning('bot.wizard.starter_failed', ['update_id' => $run->ctx->updateId, 'user_id' => $user->id, 'exception_class' => $failure::class]);

            return Starter::none();
        }
    }

    /** The review is saved: later presses are repeats, the conversation is over. */
    private function markSaved(BotContext $ctx, string $sid): void
    {
        Cache::put(self::savedKey($ctx, $sid), $ctx->ledgerRowId ?? 0, self::SAVED_SECONDS);
        Cache::forget(self::savingKey($ctx, $sid));

        if ($ctx->conversation()->matches($sid)) {
            $ctx->conversation()->forget();
        }
    }

    /**
     * A refused save: its answer, kept for the row (`bot:wz:sv:<row>`), so a retry of the row answers the same — not a
     * save the user's limit allows by then — while a later press of the review tries again.
     *
     * @param  array{0: 'alert'|'toast', 1: string, 2: string}  $refused  the kind, the catalogue key, the limit (`n`)
     * @return list<Reply>
     */
    private static function refuse(BotContext $ctx, string $sid, array $refused, string $locale): array
    {
        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::rowKey($ctx->ledgerRowId), ['sid' => $sid, 'refused' => $refused], self::ROW_SECONDS);
        }

        return [self::refusal($refused, $locale)];
    }

    /** @param  array<array-key, mixed>  $refused */
    private static function refusal(array $refused, string $locale): Reply
    {
        $key = is_string($refused[1] ?? null) ? $refused[1] : 'common.error';
        $text = BotText::plain($key, in_array($key, ['common.error', 'radar.soon', 'common.slow_down'], true) ? [] : ['n' => is_string($refused[2] ?? null) ? $refused[2] : ''], $locale);

        return ($refused[0] ?? null) === 'alert' ? new Alert($text) : new Toast($text);
    }

    /**
     * The replies of a save, rebuilt from its memo, so a retry of the row returns the same list.
     *
     * @param  array<array-key, mixed>  $memo
     * @return list<Reply>
     */
    private static function replies(array $memo, string $locale): array
    {
        $radar = is_string($memo['radar'] ?? null) ? $memo['radar'] : '';
        $rows = array_values(array_filter(is_array($memo['rows'] ?? null) ? $memo['rows'] : [], is_string(...)));
        $messageId = is_int($memo['message'] ?? null) ? $memo['message'] : null;

        if (($memo['existing'] ?? false) === true) {
            return [
                new Toast(BotText::plain('radar.twin_exists', [], $locale)),
                new EditMessage(RadarSavedMessage::text($rows, null, $locale), InlineKeyboard::make()->callback(BotText::plain('radar.open', [], $locale), CallbackCodec::encode('sb', $radar, 'op')), $messageId),
            ];
        }

        $numbers = array_values(array_filter(is_array($memo['numbers'] ?? null) ? $memo['numbers'] : [], is_int(...)));
        $tip = ($memo['tip'] ?? false) === true;
        $keyboard = InlineKeyboard::make()
            ->callback(BotText::plain('radar.open_list', [], $locale), CallbackCodec::encode('sb', '0', 'ls'))
            ->callback(BotText::plain('buttons.new_radar', [], $locale), CallbackCodec::encode('nw'));
        $replies = [
            new Toast(BotText::plain('toasts.saved', [], $locale)),
            new EditMessage(RadarSavedMessage::text($rows, is_int($memo['count'] ?? null) ? $memo['count'] : 0, $locale), $keyboard, $messageId),
            new SendSticker('radar_saved'),
        ];

        if ($numbers !== [] || $tip) {
            $replies[] = new QueueJob(new SendStarterList(is_int($memo['user'] ?? null) ? $memo['user'] : 0, $radar, $numbers, $tip));
        }

        return $replies;
    }

    private static function savedRow(BotContext $ctx, string $sid): ?int
    {
        $row = Cache::get(self::savedKey($ctx, $sid));

        return is_int($row) ? $row : null;
    }

    private static function rowKey(int $row): string
    {
        return 'bot:wz:sv:'.$row;
    }

    private static function savedKey(BotContext $ctx, string $sid): string
    {
        return 'bot:wz:saved:'.$ctx->user->id.':'.$sid;
    }

    private static function savingKey(BotContext $ctx, string $sid): string
    {
        return 'bot:wz:saving:'.$ctx->user->id.':'.$sid;
    }
}
