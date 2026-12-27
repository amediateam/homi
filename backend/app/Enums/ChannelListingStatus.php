<?php

namespace App\Enums;

/** Where a listing of a Telegram channel stands (WP-103). Only `active` is in the feed. */
enum ChannelListingStatus: string
{
    case Active = 'active';
    case Rented = 'rented';
    case Sold = 'sold';
    /** The post is gone, the collector took it back, or its channel opted out. */
    case Withdrawn = 'withdrawn';
}
