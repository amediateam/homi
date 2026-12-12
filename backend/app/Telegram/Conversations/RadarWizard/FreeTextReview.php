<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Telegram\ConversationKind;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Parsing\ParsedQuery;
use App\Services\Search\FilterRejected;
use App\Telegram\Conversations\Conversation;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Reply;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * The review of a typed or spoken query that was understood (WP-55, BOT-054; BR-BOT-052 … BR-BOT-054): a new wizard
 * (`Wizard::open()`, a `WizardNew` that replaces any open wizard, whose message becomes outdated) in mode `create` on
 * the review, titled TXT-BOT-040, with the keyboard of WP-54's review; its `✅ Сохранить` creates the radar through
 * `SaveRadar` like any review.
 *
 * - The parsed filters become the draft through `WizardRun::change()`, so the wizard's own rules apply (the tenant
 *   answer, the rooms of a branch without the rooms step, `near_metro` and `below_median` where they are not offered);
 *   every step the branch shows counts as answered, as for the edit of a saved radar.
 * - The notes block, on the first render only: TXT-BOT-041 when the phrase named no deal, TXT-BOT-042 naming the
 *   places the parser could not map. The place names are the user's words, so they are never stored: not in the
 *   conversation, not in a cache (BR-BOT-055).
 * - `bot.dev028` on (LB-BOT-017), for a phrase whose only place is outside the supported cities (no city recognised):
 *   no review on the fallback city; the wizard opens at the area step as an edit that returns to the review, its draft
 *   on the user's own city (`WizardRun::defaultCity()`), not the fallback, without districts or zones, and the line
 *   `freetext.unsupported_city` appended to the notes (TXT-BOT-041 stays).
 */
final readonly class FreeTextReview
{
    public function __construct(private Wizard $wizard) {}

    /**
     * @return list<Reply>
     *
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    public function replies(BotContext $ctx, ParsedQuery $query): array
    {
        $run = $this->wizard->run($ctx, new Conversation(ConversationKind::WizardNew, 'draft0', null));
        $filters = $query->filters;
        $unsupported = Config::get('bot.dev028') === true && $query->unknownPlaces !== [] && ! in_array('city', $query->recognised, true);
        $area = $unsupported ? ['city' => $run->defaultCity(), 'districts' => [], 'zones' => []] : [];
        $state = WizardState::begin('create');
        $state->tenant = $filters->tenant?->value;
        $run->change($state, static fn (array $draft): array => [...$filters->toArray(), ...$area]);
        $state->freeText = true;
        $state->answered = array_map(static fn (Step $step): string => $step->key(), $this->wizard->graph()->shown($state));
        $state->step = StepGraph::END;

        if ($query->dealDefaulted) {
            $state->notes[] = BotText::get('freetext.note_deal_default', [], $ctx->locale);
        }

        if ($unsupported) {
            $state->mode = 'edit_step';
            $state->returnTo = StepGraph::END;
            $state->step = 'area';
            $state->notes[] = BotText::get('freetext.unsupported_city', [], $ctx->locale);

            return $this->wizard->open($ctx, $state);
        }

        if ($query->unknownPlaces !== []) {
            $state->notes[] = BotText::get('freetext.note_unknown_place', ['place' => implode(', ', $query->unknownPlaces)], $ctx->locale);
        }

        return $this->wizard->open($ctx, $state);
    }
}
