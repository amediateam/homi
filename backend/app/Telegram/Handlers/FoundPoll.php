<?php

namespace App\Telegram\Handlers;

use App\Enums\Personal\FoundAnswerType;
use App\Enums\Personal\FoundPlace;
use App\Enums\Personal\FoundTrigger;
use App\Models\User;
use App\Services\Personal\FoundSurveyService;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Keyboards\FoundPollKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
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
 *   nothing. Every press is answered silently; a poll too old to edit gets its reply as a new message.
 * - One answer per poll: the first press removes the buttons, and a mark per poll message and actor
 *   (`bot:fp:mark:<user>:<message>`: `el` while the place is awaited, then `done`) turns any later press into a silent
 *   answer; a lock on the same message (`bot:fp:lock:…`, 30 s) keeps two presses at once from both storing. The keys
 *   hold the internal user id (a private chat's id is the user's Telegram id). The actor is always the presser: a press
 *   stores his own answer, never another user's.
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
    public static function maybeSend(User $user, FoundTrigger $trigger, bool $askFound, string $locale): array
    {
        if (! $askFound) {
            return [];
        }

        $text = Html::raw(BotText::get('found.question', [], $locale)."\n\n".BotText::get('found.question_hint', [], $locale));

        return [new SendMessage($text, FoundPollKeyboard::ask($trigger, $locale))];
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

        $poll = $ctx->user->id.':'.$ctx->messageId;
        $lock = Cache::lock('bot:fp:lock:'.$poll, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return [new SilentAnswer];
        }

        try {
            $stage = $this->decide($ctx, $poll, $payload->args[0], $payload->args[1]);
        } finally {
            $lock->release();
        }

        if ($stage === null) {
            return [new SilentAnswer];
        }

        if ($ctx->ledgerRowId !== null) {
            Cache::put('bot:fp:row:'.$ctx->ledgerRowId, $stage, self::ROW_SECONDS);
        }

        return self::replies($stage, $ctx->locale);
    }

    /** Stores the answer of a press the poll still takes; the stage of its reply, or null for a press it no longer takes. */
    private function decide(BotContext $ctx, string $poll, string $kind, string $code): ?string
    {
        $markKey = 'bot:fp:mark:'.$poll;
        $mark = Cache::get($markKey);

        if ($kind === 'w') {
            if ($mark === 'done') {
                return null;
            }

            $this->survey->where($ctx->user, self::PLACES[$code]);
            Cache::put($markKey, 'done', self::MARK_SECONDS);

            return 'thanks';
        }

        if ($mark !== null) {
            return null;
        }

        $this->survey->answer($ctx->user, self::ANSWERS[$code], $kind === 'd' ? FoundTrigger::Delete : FoundTrigger::Pause);
        Cache::put($markKey, $code === 'el' ? 'el' : 'done', self::MARK_SECONDS);

        return $code === 'el' ? 'where' : $code;
    }

    /** @return list<Reply> */
    private static function replies(string $stage, string $locale): array
    {
        if ($stage === 'where') {
            $text = Html::raw(BotText::get('found.where', [], $locale)."\n\n".BotText::get('found.where_hint', [], $locale));

            return [new SilentAnswer, new EditMessage($text, FoundPollKeyboard::where($locale), orSend: true)];
        }

        $key = match ($stage) {
            'se' => 'found.searching',
            'st' => 'found.stopped',
            default => 'found.thanks',
        };

        return [new SilentAnswer, new EditMessage(Html::raw(BotText::get($key, [], $locale)), null, orSend: true)];
    }
}
