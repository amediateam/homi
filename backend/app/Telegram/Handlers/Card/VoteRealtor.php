<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Personal\ReportReason;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Delivery\CardSender;
use App\Services\Personal\ListingResolver;
use App\Services\Personal\VoteService;
use App\Services\Sources\SourceContext;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `Это риелтор` (`ag:1`) (WP-53, section 7; BTN-041): one weighted `agent` vote through `VoteService` of WP-44 — the
 * author is filed first (`ListingResolver::fileAuthor()`), as the Mini App's report does; the mark on the author is
 * the service's, past its threshold of distinct weighted voters (SEC-REQ-045), and the bot never sets one itself.
 *
 * - `bot.dev010` off (default): the first press votes and answers TXT-BOT-053, a repeat answers TXT-BOT-054 without a
 *   second vote; the card is not edited; `ag:0` never reaches here (`CardCallback` treats it as outdated).
 * - `bot.dev010` on (DEV-010): the first press answers `card.agent.dev010_voted` and the copy shows `↩️ Не риелтор`;
 *   `ag:0` withdraws the vote (`card.agent.withdrawn`) and restores the label; on a card where the button is hidden
 *   (`ListingCardKeyboard::agentShown()`) a stale press answers `card.agent.already` without a vote.
 *
 * Whether a press is the first is decided once per ledger row (`CardRowMemo`), so the retry of a first vote answers
 * TXT-BOT-053 again.
 */
final readonly class VoteRealtor implements CardOperation
{
    public function __construct(private VoteService $votes, private ListingResolver $resolver, private CardSender $sender) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $dev010 = Config::boolean('bot.dev010', false);
        $outcome = CardRowMemo::get($ctx);

        if ($outcome === null) {
            try {
                $outcome = $this->decide($ctx, $card, $value === '1', $dev010);
            } catch (SourceNotFound|SourceUnavailable) {
                return [OpenListingByNumber::unavailable($ctx->locale)];
            }

            CardRowMemo::put($ctx, $outcome);

            if ($dev010 && $outcome !== 'already') {
                $card = $card->with(['agentVotedByViewer' => $outcome === 'voted']);
            }
        }

        if ($dev010 && $outcome !== 'already') {
            $this->sender->rerender($ctx, $card);
        }

        $key = match (true) {
            $outcome === 'already' => 'card.agent.already',
            $outcome === 'withdrawn' => 'card.agent.withdrawn',
            $dev010 => 'card.agent.dev010_voted',
            default => 'card.agent.voted',
        };

        return [new Toast(BotText::plain($key, [], $ctx->locale))];
    }

    /** @return 'voted'|'already'|'withdrawn' */
    private function decide(BotContext $ctx, ListingCardData $card, bool $vote, bool $dev010): string
    {
        $pointer = $card->ref();

        if (! $vote) {
            $numbers = $this->resolver->numbersOf($card->number, $pointer, $ctx->user->listingVotes()->where('reason', ReportReason::Agent->value)->toBase());
            $this->votes->withdraw($ctx->user, $pointer, ReportReason::Agent, $numbers);

            return 'withdrawn';
        }

        if ($card->agentVotedByViewer || ($dev010 && ! ListingCardKeyboard::agentShown($card))) {
            return 'already';
        }

        $this->resolver->fileAuthor($pointer, new SourceContext($card->locale, $card->currency, $ctx->user));
        $this->votes->report($ctx->user, $pointer, ReportReason::Agent);

        return 'voted';
    }
}
