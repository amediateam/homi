<?php

namespace App\Telegram\Handlers;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Personal\FavoriteService;
use App\Services\Sources\SourceContext;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\FavListKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\FavListText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `/fav` (WP-53, section 10; BOT-016, BOT-072, BOT-073, DEC-53): the actor's favourites through
 * `FavoriteService::page()` — newest first, `bot.fav.page_size` (20) a page — as one message: `FavListText` (TXT-BOT-073,
 * the title with the count of the actor's favourites; TXT-BOT-072 without a keyboard when there is none) and
 * `FavListKeyboard`. `◀️` and `▶️` (`k1:fl:<page>`, base 36) edit the
 * same message to that page, read again: a cursor does not fit into callback data, so page `p` is reached by following
 * `nextCursor` from the first page. A page beyond the last — the list shrank, or the data was forged — shows the last
 * page; the number of pages is bounded by the actor's own count before any read. The list is a snapshot: its buttons
 * open their cards whatever changed since (BR-BOT-072).
 *
 * A source that is down answers `common.source_unavailable`: a message to `/fav`, a toast to a page button. Reads only,
 * so a retried update repeats nothing.
 */
final readonly class FavCommand implements CallbackHandler, CommandHandler
{
    public function __construct(private FavoriteService $favorites) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $page = count($payload->args) === 1 ? CallbackCodec::fromBase36($payload->args[0]) : null;

        return $payload->action === 'fl' && $page !== null && $page >= 1;
    }

    /** @param  string|CallbackPayload  $payload  the command's text, or the pressed `k1:fl:<page>` */
    public function handle(BotContext $ctx, string|CallbackPayload $payload): array
    {
        $callback = $payload instanceof CallbackPayload;

        try {
            $list = $this->page($ctx, $callback ? (int) CallbackCodec::fromBase36($payload->args[0]) : 1, $callback);
        } catch (SourceUnavailable) {
            return $callback
                ? [OpenListingByNumber::unavailable($ctx->locale)]
                : [new SendMessage(BotText::get('common.source_unavailable', [], $ctx->locale))];
        }

        return $callback ? [new SilentAnswer, $list] : [$list];
    }

    /** The list at the page wanted, clamped to the last one: a new message, or the edit of the pressed one. */
    private function page(BotContext $ctx, int $wanted, bool $edit): SendMessage|EditMessage
    {
        $locale = $ctx->locale;
        $total = $ctx->user->favorites()->count();

        if ($total === 0) {
            return $edit ? new EditMessage(FavListText::empty($locale)) : new SendMessage(FavListText::empty($locale));
        }

        $size = max(1, Config::integer('bot.fav.page_size', 20));
        $page = min($wanted, intdiv($total + $size - 1, $size));
        $context = new SourceContext($locale, $ctx->user->settings?->currency->value ?? 'USD', $ctx->user);
        $read = $this->favorites->page($ctx->user, null, $size, $context);
        $at = 1;

        while ($at < $page && $read->nextCursor !== null) {
            $next = $this->favorites->page($ctx->user, $read->nextCursor, $size, $context);

            if ($next->items === []) {
                break;
            }

            $read = $next;
            $at++;
        }

        $text = FavListText::page($read->items, ($at - 1) * $size + 1, $total, $locale);
        $keyboard = FavListKeyboard::for($read->items, ($at - 1) * $size + 1, $at, $read->nextCursor !== null, $locale);

        return $edit ? new EditMessage($text, $keyboard) : new SendMessage($text, $keyboard);
    }
}
