<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Services\Search\SearchFilters;
use App\Telegram\Conversations\Conversation;
use InvalidArgumentException;

/**
 * The typed view of a wizard conversation (WP-54, "Engine"): the step and the awaited input of the conversation, and
 * its `data` — ids and enum values only (ENT-012), so the conversation store accepts it:
 *
 * - `f`: the draft, the 25 values of `SearchFilters::KEYS` in that order (the store takes no nested map), absent until
 *   a deal is chosen; every value came out of `SearchFiltersNormaliser`;
 * - `mode` (`create`, `edit_step`, `edit_radar`) and `ret`, the step an edit returns to (`returnTo`);
 * - `ans`: the steps the user answered — the filters cannot say that no object was chosen (the normaliser answers
 *   `apartment` for none), so «любой объект» and the ticks read it;
 * - `ac`, `ad`, `pr`: the city codes, district codes and preset amounts of the rendered step, in the order of its
 *   buttons, against which a press is resolved;
 * - `rx`, `snap`: the relax codes offered and the snapshot the review restores (WP-54 part B);
 * - `err`: the message of the typed amount's error, edited in place with `dev029`;
 * - `row`, `out`, `pm`: the ledger row last applied, how it was answered (`e` an edit, `n` the next step as a new
 *   message, `x` the amount refused) and the prompt it replaced — so a retried row answers what its first run decided;
 * - `nt`: a catalogue line the step shows once (`dev026`).
 *
 * The radar an edit seeds (`seedRadarKey`) is the conversation's own `editRadar`, a checked ULID.
 */
final class WizardState
{
    public const array MODES = ['create', 'edit_step', 'edit_radar'];

    public string $step = 'deal';

    public ?string $awaiting = null;

    public ?SearchFilters $filters = null;

    /** @var list<string> */
    public array $answered = [];

    /** @var list<string> */
    public array $cities = [];

    /** @var list<string> */
    public array $districts = [];

    /** @var list<int> */
    public array $presets = [];

    /** @var list<string> */
    public array $relaxCodes = [];

    /** @var list<mixed>|null */
    public ?array $snapshot = null;

    public ?int $errorMessageId = null;

    public ?string $seedRadarKey = null;

    public ?int $row = null;

    public ?string $outcome = null;

    public ?int $promptMessageId = null;

    public ?string $note = null;

    private function __construct(public string $mode, public ?string $returnTo = null)
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("Unknown wizard mode {$mode}.");
        }
    }

    public static function begin(string $mode, ?string $returnTo = null): self
    {
        return new self($mode, $returnTo);
    }

    /** The state of a wizard conversation, or null when its data is not a wizard's (a corrupt or foreign draft). */
    public static function fromConversation(Conversation $conversation): ?self
    {
        $data = $conversation->data;
        $mode = $data['mode'] ?? null;

        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            return null;
        }

        $state = new self($mode, is_string($data['ret'] ?? null) ? $data['ret'] : null);
        $state->step = $conversation->step ?? 'deal';
        $state->awaiting = $conversation->awaiting;
        $state->seedRadarKey = $conversation->editRadar;

        if (is_array($data['f'] ?? null)) {
            if (count($data['f']) !== count(SearchFilters::KEYS)) {
                return null;
            }

            try {
                $state->filters = SearchFilters::fromNormalised(array_combine(SearchFilters::KEYS, array_values($data['f'])));
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        $state->answered = self::strings($data['ans'] ?? []);
        $state->cities = self::strings($data['ac'] ?? []);
        $state->districts = self::strings($data['ad'] ?? []);
        $state->presets = array_values(array_filter(is_array($data['pr'] ?? null) ? $data['pr'] : [], is_int(...)));
        $state->relaxCodes = self::strings($data['rx'] ?? []);
        $state->snapshot = is_array($data['snap'] ?? null) ? array_values($data['snap']) : null;
        $state->errorMessageId = is_int($data['err'] ?? null) ? $data['err'] : null;
        $state->row = is_int($data['row'] ?? null) ? $data['row'] : null;
        $state->outcome = is_string($data['out'] ?? null) ? $data['out'] : null;
        $state->promptMessageId = is_int($data['pm'] ?? null) ? $data['pm'] : null;
        $state->note = is_string($data['nt'] ?? null) ? $data['nt'] : null;

        return $state;
    }

    /** Writes the step, the awaited input and the data into the conversation (saved by the caller). */
    public function writeTo(Conversation $conversation): void
    {
        $conversation->step = $this->step;
        $conversation->awaiting = $this->awaiting;
        $conversation->data = $this->toData();
    }

    /** @return array<string, mixed> */
    public function toData(): array
    {
        return array_filter([
            'mode' => $this->mode,
            'ret' => $this->returnTo,
            'f' => $this->filters === null ? null : array_values($this->filters->toArray()),
            'ans' => $this->answered,
            'ac' => $this->cities,
            'ad' => $this->districts,
            'pr' => $this->presets,
            'rx' => $this->relaxCodes,
            'snap' => $this->snapshot,
            'err' => $this->errorMessageId,
            'row' => $this->row,
            'out' => $this->outcome,
            'pm' => $this->promptMessageId,
            'nt' => $this->note,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    public function filters(): SearchFilters
    {
        return $this->filters ?? throw new \LogicException('The wizard has no draft before a deal is chosen.');
    }

    public function isAnswered(string $step): bool
    {
        return in_array($step, $this->answered, true);
    }

    public function answer(string $step): void
    {
        if (! $this->isAnswered($step)) {
            $this->answered[] = $step;
        }
    }

    public function unanswer(string ...$steps): void
    {
        $this->answered = array_values(array_diff($this->answered, $steps));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
    }
}
