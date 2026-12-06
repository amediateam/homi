<?php

namespace App\Telegram\Conversations\RadarWizard;

/**
 * Where a press takes the wizard (WP-54, "Engine"): `stay()` re-renders the step (a toggle), `next()` goes to the next
 * shown step (in an edit mode to the step it returns to), `to()` to a named step, `review()` to the end of the graph,
 * `newMessage()` to the next step as a new message (the typed amount, BR-BOT-035), `stale()` answers the outdated-button
 * alert and changes nothing. `note` names a catalogue line the re-rendered step shows once (`dev026`).
 */
final readonly class Transition
{
    public const string STAY = 'stay';

    public const string NEXT = 'next';

    public const string TO = 'to';

    public const string NEW_MESSAGE = 'new_message';

    public const string STALE = 'stale';

    private function __construct(public string $kind, public ?string $target = null, public ?string $note = null) {}

    public static function stay(?string $note = null): self
    {
        return new self(self::STAY, note: $note);
    }

    public static function next(): self
    {
        return new self(self::NEXT);
    }

    public static function to(string $step): self
    {
        return new self(self::TO, $step);
    }

    public static function review(): self
    {
        return new self(self::TO, StepGraph::END);
    }

    public static function newMessage(): self
    {
        return new self(self::NEW_MESSAGE);
    }

    public static function stale(): self
    {
        return new self(self::STALE);
    }
}
