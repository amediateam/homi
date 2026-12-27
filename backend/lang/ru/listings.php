<?php

/*
| The texts of a native listing's card and preview (WP-86, `NativeListingPresenter`), in the request locale (`ru`,
| `uz`, `en`), in the forms of the stub catalogue (`resources/fixtures/v1/listings/catalog.json`). Legacy formats
| these on its server (`03` §1.12); for an owner's own listing HOMI does. The uz and en forms are HOMI's texts for the
| product owner to approve. `PostedWhenParser` reads the `when` forms back for the mixed feed's order: change both
| together.
*/

return [
    'title_flat' => ':rooms-комн. квартира',
    'title_flat_many' => '5+-комн. квартира',
    'title_flat_plain' => 'Квартира',
    'title_room' => '1-комн. комната',
    'title_area' => ':title, :area м²',
    'title_house_plain' => 'Дом',
    'title_house' => ':rooms-комн. дом',
    'title_commercial' => 'Помещение',
    'title_land' => 'Участок',
    'title_daily' => ':title посуточно',
    'title_sale' => ':title на продажу',
    'period_day' => '/сутки',
    'rented' => 'Сдано',
    'sold' => 'Продано',
    'contact_author' => 'Автор объявления',
    'channel' => 'Канал',
    'period' => '/мес',
    'usd' => '$:amount',
    'uzs' => ':amount сум',
    'mln' => ':value млн сум',
    'bln' => ':value млрд сум',
    'approx' => '≈ :value',
    'posted' => 'Опубликовано',
    'today' => 'сегодня',
    'yesterday' => 'вчера',
    'days' => ':count день назад|:count дня назад|:count дней назад',
    'unlisted' => 'Снято с публикации',
    'author' => 'Хозяин',
    'facts' => [
        'land' => 'Участок',
        'rooms' => 'Комнат',
        'area' => 'Площадь',
        'floor' => 'Этаж',
        'renovation' => 'Ремонт',
        'furniture' => 'Мебель',
        'tenants' => 'Кому сдаётся',
        'pets' => 'Животные',
    ],
    'values' => [
        'land' => ':area сот.',
        'area' => ':area м²',
        'floor_of' => ':floor из :total',
        'room' => 'Комната',
        'furniture_yes' => 'Есть',
        'furniture_no' => 'Нет',
        'pets_yes' => 'Можно',
        'pets_no' => 'Нельзя',
        'family' => 'Семье',
        'boys' => 'Парням',
        'girls' => 'Девушкам',
    ],
];
