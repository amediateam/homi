<?php

namespace App\Enums;

enum NoticeKind: string
{
    case RequestNew = 'request_new';
    case RequestMore = 'request_more';
    case RequestGiven = 'request_given';
    case RequestSoftRefusal = 'request_soft_refusal';
    case RequestFlatLet = 'request_flat_let';
    case RequestExpired = 'request_expired';
    case OwnerPublished = 'owner_published';
    case OwnerEdited = 'owner_edited';
    case OwnerHeld = 'owner_held';
    case OwnerHoldReminder = 'owner_hold_reminder';
}
