<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Personal\ReportReason;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Delivery\CardSender;
use App\Services\Personal\ListingResolver;
use App\Services\Personal\ReportQuota;
use App\Services\Personal\VoteService;
use App\Services\Sources\SourceContext;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\SilentAnswer;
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
 * `ag:1` counts towards the daily report cap the Mini App's reports share (DEC-127, `ReportQuota`) when it would
 * vote: past it the toast `card.report_limit` and no vote; a repeat («Уже отмечено») and a withdrawal are not counted.
 * `ag:0` with no vote to withdraw answers silently. A listing the source no longer knows while its author is filed
 * answers the outdated alert TXT-BOT-039 (section 11), the keyboard kept.
 *
 * Whether a press is the first is decided once per ledger row (`CardRowMemo`), so the retry of a first vote answers
 * TXT-BOT-053 again and is not counted again; a row older than the latest `ag` press of the user on the listing
 * writes nothing and answers silently (`CardRowMemo::superseded()`).
 */
final readonly class VoteRealtor implements CardOperation
{
    public function __construct(private VoteService $votes, private ListingResolver $resolver, private CardSender $sender, private ReportQuota $quota) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $dev010 = Config::boolean('bot.dev010', false);
        $outcome = CardRowMemo::get($ctx);

        if ($outcome === null) {
            if (CardRowMemo::superseded($ctx, $card->number, 'ag')) {
                return [new SilentAnswer];
            }

            try {
                $outcome = $this->decide($ctx, $card, $value === '1', $dev010);
            } catch (SourceNotFound) {
                return StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
            } catch (SourceUnavailable) {
                return [OpenListingByNumber::unavailable($ctx->locale)];
            }

            CardRowMemo::put($ctx, $outcome);

            if (in_array($outcome, ['voted', 'withdrawn'], true)) {
                $card = $card->with(['agentVotedByViewer' => $outcome === 'voted']);
            }
        }

        if ($dev010 && in_array($outcome, ['voted', 'withdrawn', 'none'], true)) {
            $this->sender->rerender($ctx, $card);
        }

        if (in_array($outcome, ['voted', 'withdrawn'], true)) {
            app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => $outcome === 'voted' ? 'agent' : 'agent_undo']);
        }

        $key = match (true) {
            $outcome === 'none' => null,
            $outcome === 'limit' => 'card.report_limit',
            $outcome === 'already' => 'card.agent.already',
            $outcome === 'withdrawn' => 'card.agent.withdrawn',
            $dev010 => 'card.agent.dev010_voted',
            default => 'card.agent.voted',
        };

        return [$key === null ? new SilentAnswer : new Toast(BotText::plain($key, [], $ctx->locale))];
    }

    /** @return 'voted'|'already'|'limit'|'withdrawn'|'none' */
    private function decide(BotContext $ctx, ListingCardData $card, bool $vote, bool $dev010): string
    {
        $pointer = $card->ref();

        if (! $vote) {
            $votes = $ctx->user->listingVotes()->where('reason', ReportReason::Agent->value);
            $numbers = $this->resolver->numbersOf($card->number, $pointer, (clone $votes)->toBase());

            if (! $votes->whereIn('listing_number', $numbers)->whereNull('withdrawn_at')->exists()) {
                return 'none';
            }

            $this->votes->withdraw($ctx->user, $pointer, ReportReason::Agent, $numbers);

            return 'withdrawn';
        }

        if ($card->agentVotedByViewer || ($dev010 && ! ListingCardKeyboard::agentShown($card))) {
            return 'already';
        }

        if ($this->quota->refused($ctx->user)) {
            return 'limit';
        }

        $this->resolver->fileAuthor($pointer, new SourceContext($card->locale, $card->currency, $ctx->user));
        $this->quota->count($ctx->user);
        $this->votes->report($ctx->user, $pointer, ReportReason::Agent);

        return 'voted';
    }
}
