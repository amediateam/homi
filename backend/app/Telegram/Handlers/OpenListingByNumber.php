<?php

namespace App\Telegram\Handlers;

use App\Enums\Delivery\CardOrigin;
use App\Models\Radar;
use App\Services\Delivery\CardSender;
use App\Services\Delivery\CardSendResult;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The handler behind every "open this listing" button of the bot (WP-53, "Callback handlers"; BR-BOT-001): data
 * `k1:ln:<number in base 36>:<origin>[:<radar>]`, origin `f` (the `/fav` list), `s` (a starter list of WP-54, which may
 * name its radar) or `n` (any other number button, WP-57's digests). The card goes as a new message through
 * `CardSender` with that origin, and the press gets a silent answer; the list message is not touched.
 *
 * A radar key is taken only when it names a radar of the actor; any other is ignored (the card is logged without a
 * radar, so a starter list keeps working after its radar is deleted). An unknown number answers the outdated alert
 * and keeps the list's keyboard; a source that is down answers `common.source_unavailable` (logged once a minute).
 * The send is decided once per ledger row: a retry of the update answers again and sends no second card.
 */
final readonly class OpenListingByNumber implements CallbackHandler
{
    private const array ORIGINS = ['f' => CardOrigin::Fav, 's' => CardOrigin::Starter, 'n' => CardOrigin::Number];

    private const string RADAR = '/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    /** How long the outcome of a ledger row is kept: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    public function __construct(private CardSender $sender) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $args = $payload->args;
        $number = CallbackCodec::fromBase36($args[0] ?? '');

        return $payload->action === 'ln'
            && $number !== null && $number > 0
            && isset(self::ORIGINS[$args[1] ?? ''])
            && (count($args) === 2 || (count($args) === 3 && $args[1] === 's' && preg_match(self::RADAR, $args[2]) === 1));
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $number = (int) CallbackCodec::fromBase36($payload->args[0]);
        $origin = self::ORIGINS[$payload->args[1]];
        $memo = $ctx->ledgerRowId === null ? null : 'bot:ln:row:'.$ctx->ledgerRowId;
        $status = $memo === null ? null : Cache::get($memo);

        if (! is_string($status)) {
            $radar = isset($payload->args[2]) ? $ctx->user->radars()->whereKey($payload->args[2])->first() : null;
            $status = $this->sender->send($ctx->user, $number, $origin, $radar instanceof Radar ? $radar : null, locale: $ctx->locale)->status;

            if ($memo !== null) {
                Cache::put($memo, $status, self::ROW_SECONDS);
            }
        }

        return self::answer($ctx->locale, $status);
    }

    /**
     * The answer to a press that opened (or tried to open) a card.
     *
     * @return list<object>
     */
    public static function answer(string $locale, string $status): array
    {
        return match ($status) {
            CardSendResult::NOT_FOUND => StaleCallbackHandler::replies($locale, removeKeyboard: false),
            CardSendResult::SOURCE_UNAVAILABLE => [self::unavailable($locale)],
            default => [new SilentAnswer],
        };
    }

    /** The toast of a card button while the source is down, logged at most once a minute. */
    public static function unavailable(string $locale): Toast
    {
        if (Cache::add('bot:card:unavailable_logged', true, 60)) {
            Log::warning('bot.card.source_unavailable');
        }

        return new Toast(BotText::plain('common.source_unavailable', [], $locale));
    }
}
