<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Personal\HiddenReason;
use App\Enums\Personal\ReportReason;
use App\Services\Delivery\CardSender;
use App\Services\Personal\HiddenService;
use App\Services\Personal\ListingResolver;
use App\Services\Personal\VoteService;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * `Уже сдано` (`rt:1`) and `↩️ Не сдано` (`rt:0`) (WP-53, section 6; BOT-060, BTN-042, BTN-043), through the services
 * the Mini App's `POST` and `DELETE /listings/{number}/reports` use:
 *
 * - `rt:1` → `VoteService::report(…, Rented)`: one weighted vote per user and listing, the listing hidden for the voter
 *   inside the service; toast TXT-BOT-055; the pressed copy becomes the `Rented` variant;
 * - `rt:0` → `VoteService::withdraw(…, Rented)` under every number of the user's votes and report-hidden rows merged
 *   into the card's (`ListingResolver::numbersOf()`), then `HiddenService::unhideReported()` — a hide of another reason
 *   (a manual one) stays, as in the Mini App; toast TXT-BOT-056; the `Default` variant.
 *
 * The write runs once per ledger row (`CardRowMemo`); only the pressed copy is re-rendered (`CardSender::rerender()`).
 */
final readonly class MarkRented implements CardOperation
{
    public function __construct(
        private VoteService $votes,
        private HiddenService $hidden,
        private ListingResolver $resolver,
        private CardSender $sender,
    ) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $rented = $value === '1';

        if (CardRowMemo::get($ctx) === null) {
            $rented ? $this->report($ctx, $card) : $this->withdraw($ctx, $card);
            CardRowMemo::put($ctx, $rented ? 'rented' : 'not_rented');
            $card = $card->with(['rentedByViewer' => $rented]);
        }

        $this->sender->rerender($ctx, $card);

        return [new Toast(BotText::plain($rented ? 'card.rented.marked' : 'card.rented.undone', [], $ctx->locale))];
    }

    private function report(BotContext $ctx, ListingCardData $card): void
    {
        $this->votes->report($ctx->user, $card->ref(), ReportReason::Rented);
    }

    private function withdraw(BotContext $ctx, ListingCardData $card): void
    {
        $user = $ctx->user;
        $pointer = $card->ref();
        $numbers = $this->resolver->numbersOf(
            $card->number,
            $pointer,
            $user->listingVotes()->where('reason', ReportReason::Rented->value)->toBase(),
            $user->hiddenListings()->where('reason', HiddenReason::ReportRented->value)->toBase(),
        );

        $this->votes->withdraw($user, $pointer, ReportReason::Rented, $numbers);
        $this->hidden->unhideReported($user, $numbers, HiddenReason::ReportRented);
    }
}
