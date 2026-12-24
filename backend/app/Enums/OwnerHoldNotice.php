<?php

namespace App\Enums;

/**
 * Why a listing is on hold, as its owner is told (WP-86): one neutral value for every hold, so the answer never says
 * whether HOMI's check, the users' votes or an operator took the listing out of the feed. The client shows «На проверке».
 */
enum OwnerHoldNotice: string
{
    case OnHold = 'on_hold';
}
