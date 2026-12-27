<?php

namespace App\Enums;

/** Whether HOMI has its own copy of a channel listing's photo (WP-103, WP-104). Only `ready` is shown. */
enum ChannelPhotoStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
}
