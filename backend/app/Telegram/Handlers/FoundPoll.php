<?php

namespace App\Telegram\Handlers;

use App\Enums\Personal\FoundAnswerType;
use App\Enums\Personal\FoundPlace;
use App\Enums\Personal\FoundTrigger;
use App\Models\User;
use App\Services\Personal\FoundSurveyService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Keyboards\FoundPollKeyboard;
use App\Telegram\Rendering\RadarScreenText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;

/**
 * The poll «Нашли жильё?» (WP-55; BOT-069 … BOT-071, BR-BOT-067, BR-BOT-070, BR-BOT-071).
 *
 * - `maybeSend()`: the poll as a new message (TXT-BOT-068, `FoundPollKeyboard::ask()`) after a pause or a delete when
 *   the caller's `FoundAskPolicy::shouldAsk()` said yes — this class never decides whether to ask.
 * - `k1:fp:<p or d>:<hm, el, se or st>` stores the answer with its trigger (`FoundSurveyService::answer()`, the codes
 *   of WP-13: `homi`, not legacy's `kvadro`) and edits the poll: `hm` → TXT-BOT-070, `se` → `found.searching`, `st` →
 *   `found.stopped`, all without buttons; `el` → «Где нашли?» with the seven places. `k1:fp:w:<place>` fills the place
 *   (`FoundSurveyService::where()`, the latest `elsewhere` row) and ends with TXT-BOT-070. «Больше не ищу» pauses
 *   nothing. An answer the poll takes is answered silently; a poll too old to edit gets its reply as a new message.
 * - An answer needs the open poll: once the poll is sent (`SendMessage::whenSent()`), `bot:fp:open:<user>` holds its
 *   trigger and message id (`p:<id>` or `d:<id>`, 31 days); an answer `p`/`d` is taken only on that message with that
 *   trigger and clears it. A retry of the ledger row that sends the poll again (`bot:fp:sent:<row>`, one hour)
 *   reopens it only while the row's earlier poll is still the open one — never after it was answered or superseded.
 *   Any other `p`/`d` press — an older poll (of either trigger) once a newer one was sent or any poll answered, the
 *   other trigger, a forged `k1:fp:p:…` on another message — is answered like an outdated button
 *   (`StaleCallbackHandler`: the alert, that message's keyboard removed) and stores nothing. A place (`w`) needs no
 *   open poll: when the poll could not be edited, «Где нашли?» came as a new message that has no mark of its own.
 * - One answer per poll: the first press removes the buttons, and the marks of the user's polls — one key per user,
 *   `bot:fp:marks:<user>` (message id → `el` while the place is awaited, then `done`; the latest `MARKS_KEPT`, 31 days)
 *   — turn any later press into a silent answer; a lock per user (`bot:fp:lock:<user>`, 30 s) keeps two presses at once
 *   from both storing. The keys hold the internal user id (a private chat's id is the user's Telegram id), and the
 *   erasure of WP-47 forgets them (`marksKey()`, `openKey()`). The actor is always the presser: a press stores his own
 *   answer, never another user's.
 * - Once per ledger row: the stage a row decided is kept with it (`bot:fp:row:<row>`), so a retry answers the same
 *   replies and stores nothing more.
 *
 * Not a radar entry (no radar mark): a poll exists only after a pause or a delete.
 */
final readonly class FoundPoll implements CallbackHandler
{
    /** How long a poll stays answered (s): longer than the poll's suppression window of WP-45 (30 days). */
    private const int MARK_SECONDS = 31 * 86_400;

    private const int ROW_SECONDS = 3600;

    private const int LOCK_SECONDS = 30;

    /** How many poll marks of a user are kept (the newest). */
    private const int MARKS_KEPT = 20;

    /** @var array<string, FoundAnswerType> */
    private const array ANSWERS = ['hm' => FoundAnswerType::Homi, 'el' => FoundAnswerType::Elsewhere, 'se' => FoundAnswerType::Searching, 'st' => FoundAnswerType::Stopped];

    /** @var array<string, FoundPlace> */
    private const array PLACES = [
        'tg' => FoundPlace::Telegram, 'ol' => FoundPlace::Olx, 'si' => FoundPlace::Site, 'ag' => FoundPlace::Agent,
        'fr' => FoundPlace::Friends, 'st' => FoundPlace::Street, 'ot' => FoundPlace::Other,
    ];

    public function __construct(private FoundSurveyService $survey) {}

    /**
     * The poll after a pause or a delete, when the policy said to ask.
     *
     * @return list<Reply>
     */
    public static function maybeSend(BotContext $ctx, FoundTrigger $trigger, bool $askFound): array
    {
        if (! $askFound) {
            return [];
        }

        $userId = $ctx->user->id;
        $row = $ctx->ledgerRowId;
        $kind = $trigger === FoundTrigger::Delete ? 'd' : 'p';
        $text = RadarScreenText::paragraphs(['found.question', 'found.question_hint'], $ctx->locale);
        $send = new SendMessage($text, FoundPollKeyboard::ask($trigger, $ctx->locale));

        return [$send->whenSent(static function (int $messageId) use ($userId, $row, $kind): void {
            if ($row !== null) {
                $earlier = Cache::get(self::sentKey($row));

                if (is_string($earlier) && Cache::get(self::openKey($userId)) !== $earlier) {
                    return;
                }

                Cache::put(self::sentKey($row), $kind.':'.$messageId, self::ROW_SECONDS);
            }

            Cache::put(self::openKey($userId), $kind.':'.$messageId, self::MARK_SECONDS);
        })];
    }

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;

        return $payload->action === 'fp' && count($args) === 2 && $ctx->messageId !== null
            && (in_array($args[0], ['p', 'd'], true) ? isset(self::ANSWERS[$args[1]]) : ($args[0] === 'w' && isset(self::PLACES[$args[1]])));
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $decided = $ctx->ledgerRowId === null ? null : Cache::get('bot:fp:row:'.$ctx->ledgerRowId);

        if (is_string($decided)) {
            return self::replies($decided, $ctx->locale);
        }

        $lock = Cache::lock('bot:fp:lock:'.$ctx->user->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return [new SilentAnswer];
        }

        try {
            $stage = $this->decide($ctx, (int) $ctx->messageId, $payload->args[0], $payload->args[1]);
        } finally {
            $lock->release();
        }

        if ($stage === null) {
            return [new SilentAnswer];
        }

        if ($stage !== 'stale') {
            [$kind, $code] = $payload->args;
            $props = $kind === 'w'
                ? ['place' => self::PLACES[$code]->value]
                : ['answer' => self::ANSWERS[$code]->value, 'trigger' => ($kind === 'd' ? FoundTrigger::Delete : FoundTrigger::Pause)->value];
            app(BotEvents::class)->add($ctx->user, 'bot_found_answered', $props);
        }

        if ($ctx->ledgerRowId !== null) {
            Cache::put('bot:fp:row:'.$ctx->ledgerRowId, $stage, self::ROW_SECONDS);
        }

        return self::replies($stage, $ctx->locale);
    }

    /**
     * Stores the answer of a press the poll still takes; the stage of its reply, `stale` for an answer without the open
     * poll of its trigger, or null for a press on a poll already answered.
     */
    private function decide(BotContext $ctx, int $messageId, string $kind, string $code): ?string
    {
        $userId = $ctx->user->id;
        $marks = self::marks($userId);
        $mark = $marks[$messageId] ?? null;

        if ($kind === 'w') {
            if ($mark === 'done') {
                return null;
            }

            $this->survey->where($ctx->user, self::PLACES[$code]);
            self::mark($userId, $marks, $messageId, 'done');

            return 'thanks';
        }

        if ($mark !== null) {
            return null;
        }

        if (Cache::get(self::openKey($userId)) !== $kind.':'.$messageId) {
            return 'stale';
        }

        $this->survey->answer($ctx->user, self::ANSWERS[$code], $kind === 'd' ? FoundTrigger::Delete : FoundTrigger::Pause);
        Cache::forget(self::openKey($userId));
        self::mark($userId, $marks, $messageId, $code === 'el' ? 'el' : 'done');

        return $code === 'el' ? 'where' : $code;
    }

    /** The cache key of the user's poll marks (message id → stage); WP-47's erasure forgets it. */
    public static function marksKey(int $userId): string
    {
        return 'bot:fp:marks:'.$userId;
    }

    /** The cache key of the user's open poll (`<p or d>:<message id>`); WP-47's erasure forgets it. */
    public static function openKey(int $userId): string
    {
        return 'bot:fp:open:'.$userId;
    }

    /** The poll a ledger row sent (`<p or d>:<message id>`, one hour): a retry that sends it again reopens it only while it is still the open one. */
    private static function sentKey(int $row): string
    {
        return 'bot:fp:sent:'.$row;
    }

    /** @return array<int, string> message id => stage */
    private static function marks(int $userId): array
    {
        $marks = Cache::get(self::marksKey($userId));

        return is_array($marks) ? array_filter($marks, static fn (mixed $stage, mixed $id): bool => is_int($id) && is_string($stage), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** @param  array<int, string>  $marks */
    private static function mark(int $userId, array $marks, int $messageId, string $stage): void
    {
        unset($marks[$messageId]);
        $marks[$messageId] = $stage;
        Cache::put(self::marksKey($userId), array_slice($marks, -self::MARKS_KEPT, null, true), self::MARK_SECONDS);
    }

    /** @return list<Reply> */
    private static function replies(string $stage, string $locale): array
    {
        if ($stage === 'stale') {
            return StaleCallbackHandler::replies($locale);
        }

        if ($stage === 'where') {
            $text = RadarScreenText::paragraphs(['found.where', 'found.where_hint'], $locale);

            return [new SilentAnswer, new EditMessage($text, FoundPollKeyboard::where($locale), orSend: true)];
        }

        $key = match ($stage) {
            'se' => 'found.searching',
            'st' => 'found.stopped',
            default => 'found.thanks',
        };

        return [new SilentAnswer, new EditMessage(RadarScreenText::text($key, $locale), null, orSend: true)];
    }
}
