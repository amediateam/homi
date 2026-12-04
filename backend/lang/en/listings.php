<?php

/*
| The texts of a native listing's card and preview (WP-86, `NativeListingPresenter`), in the request locale (`ru`,
| `uz`, `en`), in the forms of the stub catalogue (`resources/fixtures/v1/listings/catalog.json`). Legacy formats
| these on its server (`03` §1.12); for an owner's own listing HOMI does. The uz and en forms are HOMI's texts for the
| product owner to approve. `PostedWhenParser` reads the `when` forms back for the mixed feed's order: change both
| together.
*/

return [
    'title_flat' => ':rooms-room apartment',
    'title_flat_many' => '5+-room apartment',
    'title_flat_plain' => 'Apartment',
    'title_room' => 'Room',
    'title_area' => ':title, :area m²',
    'period' => '/mo',
    'usd' => '$:amount',
    'uzs' => ':amount UZS',
    'mln' => ':valueM UZS',
    'bln' => ':valueB UZS',
    'approx' => '≈ :value',
    'posted' => 'Published',
    'today' => 'today',
    'yesterday' => 'yesterday',
    'days' => ':count day ago|:count days ago',
    'unlisted' => 'Unlisted',
    'author' => 'Owner',
    'facts' => [
        'rooms' => 'Rooms',
        'area' => 'Area',
        'floor' => 'Floor',
        'renovation' => 'Renovation',
        'furniture' => 'Furniture',
        'tenants' => 'Tenants',
        'pets' => 'Pets',
    ],
    'values' => [
        'area' => ':area m²',
        'floor_of' => ':floor of :total',
        'room' => 'Room',
        'furniture_yes' => 'Yes',
        'furniture_no' => 'No',
        'pets_yes' => 'Allowed',
        'pets_no' => 'Not allowed',
        'family' => 'Family',
        'boys' => 'Men',
        'girls' => 'Women',
    ],
];
