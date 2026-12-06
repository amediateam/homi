<?php

namespace App\Telegram\Handlers\Card;

use App\Models\Radar;

/** The answer of `HideRuleTarget` when the user has several radars and the copy names none: ask which (WP-53). */
final readonly class HideTargetChoice
{
    /** @param  list<Radar>  $radars  the user's radars, active or paused, newest first */
    public function __construct(public array $radars) {}
}
