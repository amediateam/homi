<?php

namespace App\Exceptions\Intake;

use App\Exceptions\ApiException;

/** `403 source_inactive`: HOMI switched this collector off (`sources.is_active`, WP-102). */
class SourceInactive extends ApiException
{
    public function __construct()
    {
        parent::__construct('This source is switched off.', 403, 'source_inactive');
    }
}
