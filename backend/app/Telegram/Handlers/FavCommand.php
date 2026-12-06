<?php

namespace App\Telegram\Handlers;

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Personal\FavoriteService;
use App\Services\Personal\PersonalCursor;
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
 * `FavListKeyboard`. `◀️` and `▶️` (`k1:fl:<page>`, base 36) edit the same message to that page, read again: a cursor
 * does not fit into callback data, so the page's keyset position is found in the database (`cursorAt()`) and a page
 * of any depth is one source read. A page beyond the last — the list shrank, or the data was forged — shows the last
 * page, bounded by the actor's own count before any read; a first page whose listings the source knows none of
 * answers TXT-BOT-072 without a keyboard. WP-44 sets no cap on the number of favourites. The list is a snapshot: its buttons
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

    /**
     * The keyset cursor of page `$page` (`FavoriteService::page()`'s cursor, the row id the page starts after): the id
     * of the user's favourite row at the page's offset, newest first, found in the database — so a page costs one
     * source read however deep it is. Null for the first page, or when the list no longer reaches the page.
     */
    public static function cursorAt(User $user, int $page, int $size): ?string
    {
        if ($page <= 1) {
            return null;
        }

        $id = $user->favorites()->orderByDesc('id')->skip(($page - 1) * $size - 1)->value('id');

        return is_int($id) ? PersonalCursor::encode([$id]) : null;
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
        $page = max(1, min($wanted, intdiv($total + $size - 1, $size)));
        $context = new SourceContext($locale, $ctx->user->settings?->currency->value ?? 'USD', $ctx->user);
        $read = $this->favorites->page($ctx->user, self::cursorAt($ctx->user, $page, $size), $size, $context);

        if ($read->items === [] && $page === 1 && $read->nextCursor === null) {
            return $edit ? new EditMessage(FavListText::empty($locale)) : new SendMessage(FavListText::empty($locale));
        }

        $text = FavListText::page($read->items, ($page - 1) * $size + 1, $total, $locale);
        $keyboard = FavListKeyboard::for($read->items, ($page - 1) * $size + 1, $page, $read->nextCursor !== null, $locale);

        return $edit ? new EditMessage($text, $keyboard) : new SendMessage($text, $keyboard);
    }
}
