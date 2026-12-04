<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The photos or the description of an `active` owner listing changed (WP-84, DEC-73): WP-89 folds the edits of an hour
 * into one notice to the operators. Raised after the commit; the same change of a listing its owner paused is kept in
 * `paused_edits` instead and announced at the resume. Carries the listing's id and the changed groups, never a text.
 */
final class OwnerListingEdited
{
    use Dispatchable;

    /** @param  list<string>  $fields  `photos`, `description` */
    public function __construct(public readonly string $listingId, public readonly array $fields) {}
}
