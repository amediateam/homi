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
 *   a deal is chosen; every value came out of `SearchFiltersNormaliser`. The city and the district codes are reference
 *   codes, which the legacy driver passes through unchanged (Q-API-012) and which the store might refuse (a dot, nine
 *   digits, more than 32 characters): each is kept as the list of its bytes, so no reference code can fail a write;
 * - `tn`: the tenant answer (DEC-128: kept for daily rent too, which the normaliser drops until WP-64);
 * - `mode` (`create`, `edit_step`, `edit_radar`) and `ret`, the step an edit returns to (`returnTo`);
 * - `ans`: the steps the user answered — the filters cannot say that no object was chosen (the normaliser answers
 *   `apartment` for none), so «любой объект» and the ticks read it;
 * - `ak`: the fingerprint of the area keyboard the step rendered (its cities and sorted districts), letters only; a
 *   city or district press carries a position, resolved against the reference data again only while the fingerprint
 *   still matches;
 * - `pr`: the preset amounts of the rendered budget step, against which a press is resolved;
 * - `rx`, `snap`: the relax codes offered and the snapshot the review restores (WP-54 part B);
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

    public ?string $areaKey = null;

    public ?string $tenant = null;

    /** @var list<int> */
    public array $presets = [];

    /** @var list<string> */
    public array $relaxCodes = [];

    /** @var list<mixed>|null */
    public ?array $snapshot = null;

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
                $state->filters = SearchFilters::fromNormalised(self::decodeCodes(array_combine(SearchFilters::KEYS, array_values($data['f']))));
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        $state->answered = self::strings($data['ans'] ?? []);
        $state->areaKey = is_string($data['ak'] ?? null) ? $data['ak'] : null;
        $state->tenant = is_string($data['tn'] ?? null) ? $data['tn'] : null;
        $state->presets = array_values(array_filter(is_array($data['pr'] ?? null) ? $data['pr'] : [], is_int(...)));
        $state->relaxCodes = self::strings($data['rx'] ?? []);
        $state->snapshot = is_array($data['snap'] ?? null) ? array_values($data['snap']) : null;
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
            'f' => $this->filters === null ? null : array_values(self::encodeCodes($this->filters->toArray())),
            'ans' => $this->answered,
            'ak' => $this->areaKey,
            'tn' => $this->tenant,
            'pr' => $this->presets,
            'rx' => $this->relaxCodes,
            'snap' => $this->snapshot,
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
     * The city and the district codes as lists of their bytes.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function encodeCodes(array $filters): array
    {
        $bytes = static fn (string $code): array => array_values(unpack('C*', $code) ?: []);
        $filters['city'] = is_string($filters['city']) ? $bytes($filters['city']) : $filters['city'];
        $filters['districts'] = array_map(static fn (mixed $code): mixed => is_string($code) ? $bytes($code) : $code, is_array($filters['districts']) ? $filters['districts'] : []);

        return $filters;
    }

    /**
     * The codes `encodeCodes()` wrote, as strings again.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function decodeCodes(array $filters): array
    {
        $code = static fn (mixed $value): mixed => is_array($value) && $value !== [] && array_filter($value, static fn (mixed $byte): bool => ! is_int($byte) || $byte < 0 || $byte > 255) === []
            ? pack('C*', ...$value)
            : $value;
        $filters['city'] = $code($filters['city']);
        $filters['districts'] = array_map($code, is_array($filters['districts']) ? $filters['districts'] : []);

        return $filters;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
    }
}
