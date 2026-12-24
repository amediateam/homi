<?php

namespace App\Services\Ads;

/** The two events HOMI tells Meta about (WP-63, DEC-122), by Meta's standard event names. */
enum MetaEvent: string
{
    /** The first start of the bot through an ad link. */
    case Start = 'CompleteRegistration';

    /** The user's first radar. */
    case Radar = 'Subscribe';

    /** The end of the event's `event_id`, after the click's `event_key`. */
    public function suffix(): string
    {
        return match ($this) {
            self::Start => 'start',
            self::Radar => 'radar',
        };
    }
}
