<?php

namespace App\Enums;

/** Who the rent (long or daily) is for (`tenant` filter, BR-API-029, DEC-128). */
enum Tenant: string
{
    case Family = 'family';
    case Men = 'men';
    case Women = 'women';
}
