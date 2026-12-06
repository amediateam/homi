<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Radar\RadarMutationKind;
use App\Enums\Tenant;
use App\Exceptions\Radar\RadarLimit;
use App\Exceptions\Radar\RadarsDisabled;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Telegram\SendStarterList;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Search\FilterRejected;
use App\Support\Telegram\BotRadarWrite;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\Conversation;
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
 * `✅ Сохранить` of the review (WP-54, BOT-051; SEC-REQ-015): the radar is written once, whatever the presses.
 *
 * - Three repeats are told apart. A retry of the saving ledger row finds the row's memo (`bot:wz:sv:<row>`, an hour)
 *   and answers what its first run decided, so the responder sends only what it had not. A later row of the same
 *   review — a second tap delivered after the save — finds the review's `sid` saved (`bot:wz:saved:<user>:<sid>`, as
 *   long as a conversation lives) and is answered silently; `Wizard::accepts()` takes that `sid`, so the saved message
 *   keeps its keyboard instead of the outdated path stripping it. A row that meets the save in progress meets its lock
 *   (`Cache::lock('bot:save:<sid>', 10)`, the `array` store in tests) and is answered silently.
 * - Inside the lock: the summary rows first (the reference; a source that is down writes nothing), the draft through
 *   the normaliser once more with the wizard's tenant (SEC-REQ-017), then `RadarService::create()` inside
 *   `BotRadarWrite::run()` with the entry `bot_wizard`, the relax code applied when the context accepts it, the user's
 *   locale and currency. No Bot API call is made here: the replies are run by the responder after the lock is released.
 * - `created` and `reactivated`: toast TXT-BOT-075, the review edited into TXT-BOT-034 with `📡 Радар` (`k1:sb:0:ls`) ·
 *   `➕ Новый радар` (`k1:nw`), the sticker `radar_saved`, then `SendStarterList` with the starter's numbers and the tip
 *   for a user who never had it — dispatched by the responder after the sticker (`QueueJob`). `existing`: toast
 *   `radar.twin_exists` and the same text without the count, with `📡 Открыть радар` (`k1:sb:<radar>:op`); no sticker,
 *   no list. Both forget the conversation.
 * - `RadarLimit`: the alert with the limit reached (the active limit or the total cap); the review stays. Any other
 *   failure: the toast `common.error`; the review stays and nothing is written. A refusal is kept for its row too, so
 *   a retry of the row answers it again instead of saving.
 */
final readonly class SaveRadar
{
    private const int LOCK_SECONDS = 10;

    private const int ROW_SECONDS = 3600;

    private const int SAVED_SECONDS = 1800;

    public function __construct(private RadarService $radars) {}

    /**
     * @return list<Reply>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    public function save(WizardRun $run, Conversation $conversation, WizardState $state): array
    {
        $ctx = $run->ctx;
        $lock = Cache::lock('bot:save:'.$conversation->sid, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return [new SilentAnswer];
        }

        try {
            $refused = $ctx->ledgerRowId === null ? null : Cache::get(self::rowKey($ctx->ledgerRowId));

            if (is_array($refused) && ($refused['sid'] ?? null) === $conversation->sid && is_array($refused['refused'] ?? null)) {
                return [self::refusal($refused['refused'], $run->locale)];
            }

            if (self::savedRow($ctx, $conversation->sid) !== null || ! $ctx->conversation()->matches($conversation->sid)) {
                return [new SilentAnswer];
            }

            return $this->write($run, $conversation, $state);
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

        return is_array($memo) && ($memo['sid'] ?? null) === $sid ? self::replies($memo, $ctx->locale) : [new SilentAnswer];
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
        $tenant = $state->tenant === null ? null : Tenant::tryFrom($state->tenant);
        $rows = RadarSummaryRenderer::rows($state->filters(), $run->locale, $run->reference, $tenant);
        $filters = $run->normalise([...$state->filters()->toArray(), 'tenant' => $state->tenant]);
        $relaxed = $state->relaxed !== null && preg_match('/^[a-z_]{1,32}$/D', $state->relaxed) === 1 ? $state->relaxed : null;
        $context = new RadarCreateContext('bot_wizard', $relaxed, $run->locale, $run->context->currency ?? 'USD');

        try {
            $mutation = BotRadarWrite::run(fn () => $this->radars->create($ctx->user, $filters, $context));
        } catch (RadarLimit $limit) {
            return self::refuse($ctx, $conversation->sid, ['alert', $limit->total ? 'radar.limit_total' : 'radar.limit_reached', (string) $limit->limit], $run->locale);
        } catch (RadarsDisabled) {
            return self::refuse($ctx, $conversation->sid, ['toast', 'radar.soon', ''], $run->locale);
        } catch (Throwable $failure) {
            Log::warning('bot.wizard.save_failed', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);

            return self::refuse($ctx, $conversation->sid, ['toast', 'common.error', ''], $run->locale);
        }

        $existing = $mutation->kind === RadarMutationKind::Existing;
        $memo = [
            'sid' => $conversation->sid,
            'existing' => $existing,
            'radar' => $mutation->radar->id,
            'user' => $ctx->user->id,
            'rows' => $rows,
            'count' => $existing ? null : $mutation->starter->count,
            'numbers' => $existing ? [] : $mutation->starter->numbers,
            'tip' => ! $existing && $ctx->user->first_radar_tip_sent_at === null,
            'message' => $conversation->messageId ?? $ctx->messageId,
        ];

        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::rowKey($ctx->ledgerRowId), $memo, self::ROW_SECONDS);
        }

        Cache::put(self::savedKey($ctx, $conversation->sid), $ctx->ledgerRowId ?? 0, self::SAVED_SECONDS);
        $ctx->conversation()->forget();

        return self::replies($memo, $run->locale);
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
        $text = BotText::plain($key, $key === 'common.error' || $key === 'radar.soon' ? [] : ['n' => is_string($refused[2] ?? null) ? $refused[2] : ''], $locale);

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
}
