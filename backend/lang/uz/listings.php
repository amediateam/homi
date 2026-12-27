<?php

/*
| The texts of a native listing's card and preview (WP-86, `NativeListingPresenter`), in the request locale (`ru`,
| `uz`, `en`), in the forms of the stub catalogue (`resources/fixtures/v1/listings/catalog.json`). Legacy formats
| these on its server (`03` §1.12); for an owner's own listing HOMI does. The uz and en forms are HOMI's texts for the
| product owner to approve. `PostedWhenParser` reads the `when` forms back for the mixed feed's order: change both
| together.
*/

return [
    'title_flat' => ':rooms xonali kvartira',
    'title_flat_many' => '5+ xonali kvartira',
    'title_flat_plain' => 'Kvartira',
    'title_room' => 'Xona',
    'title_area' => ':title, :area m²',
    'title_house_plain' => 'Uy',
    'title_house' => ':rooms xonali uy',
    'title_commercial' => 'Tijorat binosi',
    'title_land' => 'Yer uchastkasi',
    'title_daily' => ':title, kunlik ijara',
    'title_sale' => ':title, sotiladi',
    'period_day' => '/kun',
    'rented' => 'Ijaraga berilgan',
    'sold' => 'Sotilgan',
    'contact_author' => 'Eʼlon muallifi',
    'channel' => 'Kanal',
    'period' => '/oy',
    'usd' => '$:amount',
    'uzs' => ':amount soʻm',
    'mln' => ':value mln soʻm',
    'bln' => ':value mlrd soʻm',
    'approx' => '≈ :value',
    'posted' => 'Eʼlon qilingan',
    'today' => 'bugun',
    'yesterday' => 'kecha',
    'days' => ':count kun oldin',
    'unlisted' => 'Eʼlondan olingan',
    'author' => 'Uy egasi',
    'facts' => [
        'land' => 'Yer maydoni',
        'rooms' => 'Xonalar',
        'area' => 'Maydon',
        'floor' => 'Qavat',
        'renovation' => 'Taʼmir',
        'furniture' => 'Mebel',
        'tenants' => 'Kimga',
        'pets' => 'Uy hayvonlari',
    ],
    'values' => [
        'land' => ':area sotix',
        'area' => ':area m²',
        'floor_of' => ':floor / :total',
        'room' => 'Xona',
        'furniture_yes' => 'Bor',
        'furniture_no' => 'Yoʻq',
        'pets_yes' => 'Mumkin',
        'pets_no' => 'Mumkin emas',
        'family' => 'Oilaga',
        'boys' => 'Yigitlarga',
        'girls' => 'Qizlarga',
    ],
];
