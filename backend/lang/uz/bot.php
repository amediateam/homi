<?php

/*
|--------------------------------------------------------------------------
| The bot's texts and button labels, Uzbek in Latin script (WP-51)
|--------------------------------------------------------------------------
|
| The keys of `lang/ru/bot.php`. Captured Uzbek texts of the legacy bot (`tb` §13: `/settings`, «Saqlab qoʻydim ✅»,
| the language button) are verbatim with the glossary fixes LB-BOT-010 … LB-BOT-012 (`oʻch.` with one dot, one term
| «Sokin soatlar», `Soʻm`); everything else is a draft until a person proofreads it (Q-BOT-014), listed in
| `tests/Fixtures/Bot/translation-status.json`. Latin script only: `ʻ` (U+02BB) in `oʻ` and `gʻ`, `ʼ` (U+02BC) for
| the glottal stop, never `'` or `‘`; the only Cyrillic is the label `🇷🇺 Русский` and the trilingual profile text.
*/

return [

    'profile' => [
        'name' => ':brand · uy-joy qidiruvi',
        'description' => '🇷🇺 RU · Жильё из Telegram-каналов Узбекистана: без повторов, с картой и радаром.

🇺🇿 UZ · Telegram-kanallardan uy-joy: takrorlarsiz, xarita va radar bilan.

🇬🇧 EN · Homes from Uzbekistan\'s Telegram channels in one feed: no duplicates, with a map and a radar for new ones.

Нажмите «Запустить» · «Boshlash»ni bosing · Tap “Start”

💬 :support
🌐 :site',
        'short_description' => 'Oʻzbekiston Telegram-kanallaridan uy-joy: takrorlarsiz, xarita va radar bilan.
💬: :support
🌐: :site',
        'menu_button' => 'Ochish',
    ],

    'commands' => [
        'start' => 'Boshlash',
        'app' => 'Ilovani ochish',
        'new' => 'Yangi radar',
        'subs' => 'Radar',
        'fav' => 'Saralanganlar',
        'settings' => 'Sozlamalar',
        'owner' => 'Men egasiman: raqamni tasdiqlash',
        'help' => 'Yordam va aloqa',
        'privacy' => 'Maxfiylik',
        'ping' => 'Aloqani tekshirish',
    ],

    'common' => [
        'source_unavailable' => 'Eʼlonlarni yuklay olmadim — manba hozir javob bermayapti. Bir daqiqadan keyin qayta urinib koʻring.',
        'error' => 'Men tomonda nimadir buzildi — uzr. Birozdan keyin qayta urinib koʻring.',
        'slow_down' => 'Soʻrovlar juda koʻp — bir daqiqa kuting.',
        'unknown_command' => 'Bunday buyruqni bilmayman. Yangi radar — /new, roʻyxat — /subs, saralanganlar — /fav, sozlamalar — /settings, yordam — /help.',
    ],

    'welcome' => [
        'intro' => '👋 Salom! :brand uy-joy eʼlonlarini Telegram-kanallardan bir joyga yigʻadi: :cities.',
        'counters' => 'Hozir faol eʼlonlar — :active, bir kunda yangilari — :new.',
        'heading' => 'Kanallardan nimasi qulay',
        'body' => '• barcha kanallar bitta lentada — oʻnlab chatlarni varaqlash shart emas
• filtrlar: shahar, tuman, narx, xonalar, rieltorlarsiz
• uzun matn oʻrniga ixcham kartochka: narx, tuman, qavat, maydon, rasmlar
• takrorlar birlashtirilgan: beshta rieltordagi bitta kvartira — bitta kartochka
• tuman uchun odatdagidan arzon yoki qimmatligi va xaritada qayerdaligi koʻrinadi
• 📡 radar: kanallarni siz uchun tekshiradi va mos yangi eʼlonlarni darhol chatga yuboradi

Hammasini ilovada koʻring, bu yerga, chatga esa radar mos yangi eʼlonlarni paydo boʻlishi bilan yuboradi. Radar kanallarni siz uchun kuzatadi.

Radarni shu yerda ham yoqish mumkin: tugmani bosing yoki nima qidirayotganingizni yozing, masalan «Yunusobodda 600$ gacha ikki xonali».',
        'demo_notice' => '🧪 Baʼzi boʻlimlar hozircha sinov maʼlumotlarida ishlaydi — ulardagi eʼlonlar haqiqiy emas.',
    ],

    'city_names' => [
        'tashkent' => 'Toshkent',
        'tashkent_region' => 'Toshkent viloyati',
        'andijan' => 'Andijon',
        'namangan' => 'Namangan',
        'kokand' => 'Qoʻqon',
        'fergana' => 'Fargʻona',
    ],

    'handoff' => [
        'body' => 'Siz kelgan kvartira: :title. Uni pastdagi tugma bilan oching 👇',
    ],

    'app' => [
        'body' => 'Eʼlonlar lentasi, galereyali kartochkalar va saralanganlar — ilovada:',
    ],

    'help' => [
        'body' => '✉️ Savol, shikoyat yoki gʻoya — qoʻllab-quvvatlashga yozing: :support. Oʻsha yerda javob beramiz.',
        'unavailable' => 'Qoʻllab-quvvatlash tez orada paydo boʻladi. Hozircha barcha savollar — ilovada.',
    ],

    'ping' => [
        'details' => '🏓 pong · MB: ok · PostGIS: :version',
        'public' => '🏓 pong',
        'db_error' => '🏓 pong · MB: xato',
    ],

    'wizard' => [
        'frame' => [
            'step' => '📡 Yangi radar · :n-qadam, jami :m',
            'step_first' => '📡 Yangi radar · 1-qadam',
        ],
        'context' => [
            'line' => '🏠 :deal · :object',
            'line_rooms' => '🏠 :deal · :object · :rooms',
            'rooms' => ':rooms xonali',
            'any_object' => 'istalgan obyekt',
            'deal' => [
                'rent_long' => 'Ijara',
                'rent_daily' => 'Kunlik',
                'sale' => 'Sotib olish',
            ],
            'object' => [
                'flat' => 'kvartira',
                'house' => 'uy',
                'room' => 'xona',
                'commercial' => 'tijorat joyi',
                'land' => 'yer uchastkasi',
            ],
        ],
        'deal' => [
            'question' => 'Nima qidiryapsiz?',
            'rent_long' => '🔑 Uzoq muddatga ijara',
            'rent_daily' => '🌙 Kunlik ijara',
            'sale' => '🏷 Sotib olish',
        ],
        'object' => [
            'question' => 'Qanday obyekt?',
            'flat' => 'Kvartira',
            'house' => 'Uy',
            'flat_or_house' => 'Kvartira yoki uy',
            'room' => 'Xona / sherikchilik',
            'commercial' => 'Tijorat joyi',
            'land' => 'Yer uchastkasi',
            'new_builds' => '🏗 Faqat yangi binolar',
        ],
        'rooms' => [
            'question' => 'Necha xona?',
            'any' => 'Farqi yoʻq',
        ],
        'area' => [
            'question' => 'Qaysi tumanlar? Bir yoki bir nechtasini belgilang va «Tayyor»ni bosing.',
            'hint_tashkent' => '«Markaz» — Amir Temur xiyobonidan sharqda Kichik halqa yoʻligacha va gʻarbda Tashkent City va Sebzorgacha (C-kvartallar, Oybek, Minor, Darxon), «Markazga yaqin» — atrofida yana ~2 km, markazning oʻzisiz (Parkent, UzBum, Aviagorodok, Chorsu; ikkalasi kerak boʻlsa — ikkalasini belgilang), «Metro yonida» — eng yaqin bekatgacha ~1 km dan oshmaydi (zona yoki tumanlar bilan birga ham boʻladi). Masofani tuman boʻyicha emas, eʼlondagi kvartal, moʻljal yoki metro boʻyicha hisoblayman: Yunusobod tumanida markazdan bir kilometrdagi C-4 ham, 7,5 km dagi 19-kvartal ham bor. Joyi aniq boʻlmagan eʼlonlar zona va tumanlar boʻyicha kelmaydi; «Butun Toshkent» — hammasi keladi.',
            'hint_region' => 'Shahar va tumanlarni belgilash yoki «Butun :city»ni qoldirish mumkin — unda barcha eʼlonlar keladi. Bu yerda «Markaz» va «Metro yonida» zonalari yoʻq — ular hozircha faqat Toshkentda bor.',
            'hint_city' => 'Viloyat tumanlarini belgilash yoki «Butun :city»ni qoldirish mumkin — unda shahar va viloyatning barcha eʼlonlari keladi. «Markaz» va «Metro yonida» zonalari hozircha faqat Toshkentda bor.',
            'hint_kokand' => ':city shahri uchun hozircha tumanlar yoʻq — shaharning barcha eʼlonlari keladi.',
            'zone_center' => '🏛 Markaz',
            'zone_near_center' => '🏙 Markazga yaqin',
            'near_metro' => '🚇 Metro yonida (~1 km gacha)',
            'whole_city' => 'Butun :city',
            'done' => 'Tayyor (:n)',
            'zone_cleared_districts' => 'Tuman belgilari olib tashlandi: zona va tumanlar birga tanlanmaydi.',
        ],
        'budget' => [
            'question' => [
                'rent_long' => 'Oylik byudjet — qanchagacha?',
                'rent_daily' => 'Kunlik byudjet — qanchagacha?',
                'sale' => 'Xarid byudjeti — qanchagacha?',
            ],
            'median_month' => ':city: kvartiralarning yarmi — oyiga :price gacha',
            'median_total' => ':city: kvartiralarning yarmi — :price gacha',
            'below_market_hint' => '«Bozordan qimmat emas» — narx eng yaqin oʻxshash eʼlonlarning odatdagi narxidan (aks holda tumanning narxidan) yuqori emas va tumandan qimmat emas, +10% gacha farq bilan — bu «bozor darajasida»: ijara — xonalari soni bir xil kvartiralar orasida, xarid — m² narxi boʻyicha. Odatdagi narx boʻlmasa (eʼlonlar kam, tuman yoki maydon koʻrsatilmagan), bu belgi bilan eʼlon kelmaydi.',
            'preset' => ':price gacha',
            'any' => 'Farqi yoʻq',
            'own_amount' => '✍️ Oʻz summam',
            'below_market' => '📊 Bozordan qimmat emas',
        ],
        'amount' => [
            'prompt' => 'Summani dollarda bitta raqam bilan yozing, masalan 650 yoki 85000.',
            'invalid' => 'Summani tushunmadim. Dollarda raqam yozing, masalan 650.',
        ],
        'owner' => [
            'question' => 'Kimning eʼlonlari?',
            'hint' => '«Rieltorlarsiz» aniq rieltorlarni yashiradi, belgisiz eʼlonlar qoladi. «Faqat egalari» — faqat egasi aniq belgilangan eʼlonlar, ular ancha kam.',
            'any' => 'Barcha eʼlonlar',
            'no_agents' => 'Rieltorlarsiz',
            'owners' => 'Faqat egalari',
        ],
        'tenant' => [
            'question' => 'Kim yashaydi?',
            'hint' => 'Sizga mos kelmaydigan «faqat qizlarga / yigitlarga / oilaga» eʼlonlarini yashiraman.',
            'family' => '👨‍👩‍👧 Oila',
            'men' => '👨 Yigit / yigitlar',
            'women' => '👩 Qiz / qizlar',
            'any' => 'Farqi yoʻq',
        ],
        'pets' => [
            'question' => '🆕 Uy hayvonlari bilan mumkinmi?',
            'hint' => '«Taqiqlanmagan» — «hayvonsiz» eʼlonlarni yubormayman; hayvonlar haqida hech narsa yozilmagan boʻlsa — yuboraman. «Ruxsat etilgan» — faqat «hayvon bilan mumkin» deb aniq yozilganlari, ular hozircha kam.',
            'not_forbidden' => '🐾 Taqiqlanmagan',
            'allowed' => '🐾 Ruxsat etilgan',
            'any' => 'Farqi yoʻq',
        ],
        'cancel' => '✖️ Bekor qilish',
        'cancelled' => 'Bekor qildim. Yangi radar — /new, roʻyxat — /subs',
    ],

    'review' => [
        'title' => '📡 Yangi radar — tekshiring',
        'flow' => [
            'per_day' => '📡 Oxirgi hafta boʻyicha — kuniga ≈:count ta eʼlon (turli kanallardagi takrorlar — bitta kartochka).',
            'per_week' => '📡 Oxirgi hafta boʻyicha — haftasiga :count ta eʼlon: radar kamdan-kam ishlaydi.',
            'none' => '📡 Oxirgi haftada bunday eʼlonlar boʻlmadi — radar juda kam ishlaydi.',
        ],
        // DEV-021 (`bot.dev021`, off): the Mini App's flow wording (`sheet.flow*` of the legacy catalogue)
        'flow_shared' => [
            'per_day' => '📡 Radar: kuniga ≈:n',
            'per_week' => '📡 Radar: haftasiga :n ta',
            'none' => '📡 Bir haftada bunday eʼlon boʻlmadi — radar kam ishlaydi',
        ],
        'too_broad' => 'Bu koʻp: shartlarni toraytiring yoki saqlagandan keyin /subs da «📬 Toʻplam bilan yuborish»ni yoqing.',
        'almost_nothing' => 'Bu yerda bunday eʼlonlar deyarli yoʻq: bu shaharda bir haftada bunday bitim va uy-joy turi bilan jami :count ta eʼlon — boshqa shartlarsiz ham.',
        'broaden_title' => 'Koʻproq kelishi uchun:',
        'broaden_option' => '• :option — :flow',
        'broaden_flow' => [
            'week' => 'haftasiga :n ta',
        ],
        'broaden_options' => [
            'with_agents' => 'rieltorlar bilan birga',
        ],
        'closing' => 'Radar kanallarni tekshiradi va shu shartlarga mos yangi eʼlonlarni paydo boʻlishi bilan yuboradi.',
        'edit' => [
            'deal' => '✏️ Bitim',
            'object' => '✏️ Obyekt',
            'rooms' => '✏️ Xonalar',
            'area' => '✏️ Tumanlar',
            'budget' => '✏️ Byudjet',
            'owner' => '✏️ Rieltorlar',
            'tenant' => '✏️ Kim yashaydi',
            'pets' => '✏️ Hayvonlar',
        ],
        'relax' => [
            'with_agents' => '✅ Rieltorlar bilan birga',
        ],
        'save' => '✅ Saqlash',
    ],

    'summary' => [
        'home' => '🏠 :deal · :object',
        'home_rooms' => '🏠 :deal · :object · :rooms',
        'place' => '📍 :city · :districts',
        'place_whole' => '📍 Butun :city',
        'budget' => [
            'month' => '💰 oyiga :price gacha',
            'total' => '💰 :price gacha',
            'total_below_market' => '💰 :price gacha, bozordan qimmat emas',
            'day' => '💰 sutkasiga :price gacha',
            'month_below_market' => '💰 oyiga :price gacha, bozordan qimmat emas',
            'any_below_market' => '💰 istalgan byudjet, bozordan qimmat emas',
            'any' => '💰 istalgan byudjet',
        ],
        'owner' => [
            'any' => '👤 barcha eʼlonlar',
            'no_agents' => '👤 rieltorlarsiz',
            'owners' => '👤 faqat egalari',
        ],
        'tenant' => [
            'family' => '👥 oila uchun',
            'men' => '👥 yigitlar uchun',
            'women' => '👥 qizlar uchun',
        ],
        'near_metro' => 'metro yaqinida',
        'pets' => [
            'not_forbidden' => '🐾 hayvonlar taqiqlanmagan',
            'allowed' => '🐾 hayvonlar bilan mumkin',
        ],
        'extra_filters' => '➕ va ilovadagi boshqa shartlar',
    ],

    'radar' => [
        'edit_step' => 'Radarni oʻzgartirish · :n-qadam, jami :m',
        'edit_title' => 'Radar — nimani oʻzgartiramiz?',
        'saved' => '✅ Radar yoqildi',
        'saved_matches' => 'Hozirning oʻzida mos keladi: :n — roʻyxat pastda. Bundan keyin radar yangilarini paydo boʻlishi bilan kartochka qilib yuboradi.',
        'soon' => 'Radar tez orada ishga tushadi. Yangi eʼlonlar haqidagi bildirishnomalarni yaqin orada yoqamiz.',
        'open_list' => '📡 Radar',
        'saved_none' => 'Hozircha mos eʼlonlar yoʻq. Bundan keyin radar yangilarini paydo boʻlishi bilan kartochka qilib yuboradi.',
        'limit_reached' => 'Eng koʻpi :n ta radar yoqilishi mumkin. Ortiqchasini /subs da oʻchiring yoki pauza qiling va qayta saqlang.',
        'limit_total' => 'Jami eng koʻpi :n ta radar, yoqilgan va pauzadagilar birga. Ortiqchasini /subs da oʻchiring va qayta saqlang.',
        'twin_exists' => 'Bunday radar allaqachon yoqilgan',
        'open' => '📡 Radarni ochish',
        'edit_save' => '✅ Saqlash',
        // WP-55 (M1): a code of the radar that left the reference data.
        'retired' => [
            'city' => '⚠️ Bu radardagi shahar endi qoʻllab-quvvatlanmaydi, shuning uchun standart shahar qoʻyildi — shartlarni tekshirib, saqlang.',
            'area' => '⚠️ Bu radardagi tuman endi qoʻllab-quvvatlanmaydi — tumanni qaytadan tanlang, keyin saqlang.',
            'renovation' => '⚠️ Bu radardagi taʼmir endi qoʻllab-quvvatlanmaydi — radarni ilovada oʻzgartiring.',
            'appliances' => '⚠️ Bu radardagi maishiy texnika endi qoʻllab-quvvatlanmaydi — radarni ilovada oʻzgartiring.',
        ],
        'updated' => '✅ Radar oʻzgartirildi',
        'updated_paused' => '✅ Oʻzgarishlar saqlandi',
        'title' => [
            'budget_month' => ':price/oy gacha',
            'budget_day' => ':price/sutka gacha',
            'budget_total' => ':price gacha',
            'more' => '+:n',
        ],
    ],

    'starter' => [
        'title' => '🗂 Oxirgi 3 kunda allaqachon bor: :n — yangilari tepada',
        'row' => ':i. :title · :channel · :time',
        'row_no_channel' => ':i. :title · :time',
        'footer' => 'Kartochkani ochish uchun raqamni bosing.',
    ],

    'tip' => [
        'body' => '💡 Qanday foydalanish kerak
• 📡 Radar kanallarni tekshiradi va mos yangi eʼlonlarni paydo boʻlishi bilan shu yerga yuboradi.
• Kartochka ostida: ⭐ — saralanganlarga; «Bu rieltor» — egasi yozmayotgan boʻlsa; «Allaqachon ijaraga berilgan» — hammadan olib tashlayman; «Oʻxshashlarini yashirish» — shu rieltor, kanal yoki tuman.
• /subs — radarlarni toʻxtatish, oʻzgartirish va oʻchirish; /settings — tunda bezovta qilmasligi uchun sokin soatlar.',
        'delivery' => '🔔 Yangi eʼlonlar qanday yuborilsin?
Darhol, bittadan — yoki ertalab va kechqurun toʻplam bilan, :times da. Istalgan vaqtda oʻzgartirish mumkin: /subs.',
        'instant' => '⚡ Yaxshi — yangi eʼlonlarni darhol, bittadan yuboraman. Oʻzgartirish: /subs.',
        'button_instant' => '⚡ Darhol',
        'button_digest' => '📬 Toʻplam bilan',
        // spec — Q-BOT-010
        'digest_chosen' => '📬 Yaxshi — :times da toʻplam qilib yuboraman. Oʻzgartirish: /subs.',
    ],

    'stale' => [
        'alert' => 'Shakl eskirgan — qaytadan boshlang: /new',
    ],

    'freetext' => [
        'review_title' => 'Mana nimani tushundim — tekshiring',
        'note_deal_default' => 'Bitim turini aytmadingiz — standart qiymatni qoʻydim, pastdagi tugmalar bilan tuzating.',
        'note_unknown_place' => 'Qaysi tumanga tegishli ekanini tushunmadim: :place. Tumanlarni «✏️ Tumanlar» tugmasi bilan tanlash mumkin.',
        'not_understood' => 'Nima qidirishni tushunmadim. Uy-joyni tasvirlab bering, masalan: «Yunusobodda 600$ gacha rieltorlarsiz ikki xonali» — yoki radarni tugmalar bilan sozlang.',
        // spec — DEV-028
        'unsupported_city' => 'Bu shaharni radar hali bilmaydi. Shahar va tumanlarni pastdagi tugmalar bilan tanlang.',
    ],

    'voice' => [
        // spec — Q-BOT-005
        'too_long' => 'Ovozli xabar juda uzun — :seconds soniyagacha tushunaman. Qisqaroq yozib yuboring yoki uy-joyni matn bilan tasvirlang.',
    ],

    'card' => [
        'title' => [
            'flat_rooms' => ':rooms xonali kvartira',
        ],
        'body' => [
            'title' => '🏠 :title · :deal',
            'title_plain' => '🏠 :title',
            'price_month' => '💰 :price/oy',
            'price' => '💰 :price',
            'market_below' => '📊 oddiy uylardagi :count ta eng yaqin eʼlonning odatdagi narxidan :percent% past (~:distance km gacha, ~:median/oy)',
            'market_level' => '📊 odatdagi darajada (:area, ~:median/oy)',
            'market_level_sqm' => '📊 odatdagi darajada (:area, ~:median/m²/oy)',
            'market_below_area' => '📊 odatdagi narxdan :percent% past (:area, ~:median/oy)',
            'market_above' => '📊 oddiy uylardagi :count ta eng yaqin eʼlonning odatdagi narxidan :percent% yuqori (~:distance km gacha, ~:median/oy)',
            'market_above_area' => '📊 odatdagi narxdan :percent% yuqori (:area, ~:median/oy)',
            'market_below_sqm' => '📊 oddiy uylardagi :count ta eng yaqin eʼlonning odatdagi narxidan :percent% past (~:distance km gacha, ~:median:unit)',
            'market_above_sqm' => '📊 oddiy uylardagi :count ta eng yaqin eʼlonning odatdagi narxidan :percent% yuqori (~:distance km gacha, ~:median:unit)',
            'market_below_area_sqm' => '📊 odatdagi narxdan :percent% past (:area, ~:median:unit)',
            'market_above_area_sqm' => '📊 odatdagi narxdan :percent% yuqori (:area, ~:median:unit)',
            'market_level_unit' => '📊 odatdagi darajada (:area, ~:median:unit)',
            'unit_sqm_month' => '/m²/oy',
            'unit_sqm' => '/m²',
            'place' => '📍 :place',
            'place_distance' => '📍 :place · markazgacha ~:km km',
            'metro' => '🚇 :station · markazgacha ~:km km',
            'metro_station' => '🚇 :station',
            'facts' => '🏢 :area m² · :floor/:floors qavat',
            'area' => '🏢 :area m²',
            'repair' => '🛠 :repair',
            'terms' => '👨‍👩‍👧 :terms',
            'summary' => '📝 Eʼlondan: :summary',
            'source' => '🔗 :channel · 🕐 :time, :ago',
            'source_more' => '🔗 :channel · yana :more · 🕐 :time, :ago',
            'source_plain' => '🔗 :channel',
            'source_more_plain' => '🔗 :channel · yana :more',
            'ago_days' => ':n kun oldin',
            'ago_hours' => ':n soat oldin',
            'deal' => [
                'rent_long' => 'ijara',
                'rent_daily' => 'kunlik ijara',
                'sale' => 'sotuv',
            ],
        ],
        'venue' => [
            'title' => ':title · :district · :price',
            'address' => ':district · :address',
        ],
        'rented' => [
            'line' => '🚫 Ijaraga berilgan — sizning belgingiz boʻyicha (boshqalar uchun tasdiqlanganda olib tashlaymiz)',
            'marked' => 'Ijaraga berilgan deb belgiladim — sizda yashirildi; boshqalar uchun yana tasdiqlashsa olib tashlaymiz',
            'undone' => 'Eʼlonni qaytardim',
        ],
        // spec — Q-BOT-031
        'withdrawn' => '🚫 Eʼlon olib tashlandi',
        'withdrawn_toast' => 'Eʼlon olib tashlandi — tugmalar endi ishlamaydi',
        'fav' => [
            'added' => 'Saralanganlarga qoʻshdim ⭐ — roʻyxat: /fav',
            'removed' => 'Saralanganlardan olib tashladim',
        ],
        'photos_unavailable' => 'Rasmlar endi mavjud emas',
        'deposit' => [
            'required' => '🔐 depozit',
            'not_required' => '🔐 depozitsiz',
        ],
        'contact_owner' => '✉️ Uy egasi bilan bogʻlanish',
        'show_phone' => '📞 Raqamni koʻrsatish',
        'phone' => '📞 :phone',
        'call_link' => 'Havola orqali qoʻngʻiroq qilish mumkin:',
        'call_button' => '📞 Qoʻngʻiroq qilish',
        'phone_unavailable' => 'Raqam hozir mavjud emas',
        'daily_limit' => 'Bugungi koʻrish limiti tugadi — ertaga urinib koʻring.',
        // DEC-127: the daily report cap the Mini App's reports share
        'report_limit' => 'Bugungi belgilar limiti tugadi — ertaga urinib koʻring.',
        'hide' => [
            'prompt' => 'Nimani yashiramiz?',
            'saved' => 'Yashirdim. Qoidani olib tashlash — /subs → radar → «Yashirilganni koʻrsatish»',
            'channel' => '📢 Kanal :channel',
            'district' => '📍 Tuman :district',
            // spec — Q-BOT-009
            'realtor' => '👤 Shu rieltor',
            'cancel' => '✖️ Bekor qilish',
            'which_radar' => 'Qaysi radarda yashiray?',
            'no_radar' => 'Qoidalar radarda saqlanadi. Avval radarni yoqing: /new',
            // DEV-034 (bot.hide_rules.scope = user)
            'saved_user' => 'Yashirdim. Qoidani olib tashlash — ilovada: Sozlamalar → Yashirilganlar',
        ],
        'agent' => [
            'voted' => 'Raqamni rieltorniki deb eslab qoldim — uning barcha eʼlonlarida belgilayman',
            'already' => 'Allaqachon belgilangan',
            // DEV-010 (bot.dev010)
            'dev010_voted' => 'Rahmat, tekshiramiz',
            'undo' => '↩️ Rieltor emas',
            'withdrawn' => 'Belgini olib tashladim',
        ],
        'buttons' => [
            'open_in_app' => '📱 Ilovada ochish',
            'map' => '📍 Xaritada',
            'original' => '🔗 Asl eʼlonni ochish',
            'more_photos' => '📷 Yana :n ta rasm',
            'fav_add' => '⭐ Saralanganlarga',
            'fav_on' => '★ Saralanganlarda',
            'agent' => 'Bu rieltor',
            'rented' => 'Allaqachon ijaraga berilgan',
            'not_rented' => '↩️ Ijaraga berilmagan',
            'hide_similar' => 'Oʻxshashlarini yashirish',
        ],
        // spec — Q-BOT-002
        'radar_line' => '📡 Radar: :title',
        'demo_marker' => '🧪 Demo maʼlumotlar',
        // spec — WP-66: the rich card; the names of its rows are those of the Mini App's preview (`settings.cards.demo.*`)
        'rich' => [
            'price_month' => ':price/oy',
            'center' => 'markazgacha ~:km km',
            'area_only' => ':area m²',
            'area_floor' => ':area m² · :floor/:floors qavat',
            'rows' => [
                'district' => 'Tuman',
                'metro' => 'Metro',
                'area' => 'Maydon',
                'landlord' => 'Beradi',
                'seller' => 'Sotadi',
            ],
            'owner' => '🏠 Uy egasi',
            'details' => '📝 Tavsif',
        ],
    ],

    'subs' => [
        'empty' => 'Hali radarlar yoʻq. Nima qidirayotganingizni yozing — birinchisini yoqaman: u kanallarni kuzatadi va mos yangi eʼlonlarni shu yerga, chatga yuboradi.',
        'list_title' => '📡 Radar (:k / :max)',
        'list_hint' => 'Radar kanallarni tekshiradi va yangi eʼlonlarni chatga yuboradi. ▶️ — yoqilgan, ⏸ — pauzada. Oʻzgartirish uchun radarni bosing.',
        'title' => [
            'deal' => [
                'rent_long' => 'Ijara',
            ],
            'object' => [
                'flat' => 'kvartira',
            ],
            'rooms' => ':rooms xonali',
            'districts_more' => ':district +:n',
            'budget_month' => 'oyiga :price gacha',
        ],
        'card' => [
            'status_active' => '▶️ Yoqilgan — yangi eʼlonlar darhol keladi',
            'status_paused' => '⏸ Pauzada — eʼlonlar kelmaydi',
            'status_digest' => '📬 Toʻplam bilan — yangi eʼlonlar roʻyxati belgilangan vaqtda (/settings)',
            'hidden' => '🙈 yashirilgan: :rules',
            'hidden_author' => 'rieltor',
        ],
        'delete_confirm' => '«:title» radarini oʻchiraymi?',
        'paused' => 'Pauzada ⏸',
        'resumed' => 'Radar yana yoqildi ▶️ Hozircha yangi mos eʼlon yoʻq — paydo boʻlishi bilan yuboraman',
        'resumed_found' => 'Radar yana yoqildi ▶️ Siz koʻrmagan :count ta eʼlon — pastda',
        'mode_digest' => 'Endi — belgilangan vaqtda toʻplam bilan',
        'mode_instant' => 'Endi — darhol',
        'hidden_shown' => 'Yashirilganlar yana koʻrsatiladi',
        'hidden_rules' => '🙈 Bu radarda yashirilganlar. Qayta koʻrsatish uchun ✖ ni bosing:',
        'rule_removed' => 'Yana koʻrsataman',
        'unhide_all_confirm' => 'Bu radardagi barcha yashirilganlarni koʻrsataymi?',
        'deleted' => 'Radar oʻchirildi',
        'row_active' => '▶️ :title',
        'row_paused' => '⏸ :title',
        'buttons' => [
            'pause' => '⏸ Pauza',
            'resume' => '▶️ Yoqish',
            'mode_digest' => '📬 Toʻplam bilan yuborish',
            'mode_instant' => '📡 Darhol yuborish',
            'show_hidden' => '🙉 Yashirilganni koʻrsatish',
            'edit' => '✏️ Oʻzgartirish',
            'delete' => '🗑 Oʻchirish',
            'delete_yes' => '🗑 Ha, oʻchirish',
            'delete_cancel' => '✖️ Bekor qilish',
            'to_list' => '◀️ Roʻyxatga',
            'hidden_count' => '🙈 Yashirilgan (:n)',
            'unhide_all' => '🙉 Hammasini koʻrsatish',
            'remove_rule' => '✖ :rule',
        ],
    ],

    'found' => [
        'question' => '🏠 Uy-joy topdingizmi?',
        'question_hint' => 'Bitta tugma bilan ayting — shunda :brand qidirishga yordam beryaptimi, bilib olamiz.',
        'where' => '🏠 Qayerdan topdingiz?',
        'where_hint' => 'Ayting — shunda bizga qanday eʼlonlar yetishmayotganini bilib olamiz.',
        'thanks' => '🎉 Tabriklaymiz! Aytganingiz uchun rahmat — bu bizga yaxshiroq boʻlishga yordam beradi.',
        // spec — Q-BOT-006
        'searching' => '🔎 Qidiruvda omad! Radar mos yangi eʼlonlarni yuborishda davom etadi.',
        // spec — Q-BOT-006
        'stopped' => '🙅 Tushundim, rahmat. Radarlarni /subs da pauzaga qoʻyish yoki oʻchirish mumkin.',
        'answers' => [
            'here' => '🎉 Ha, :brand orqali',
            'elsewhere' => '🏠 Ha, boshqa joyda',
            'searching' => '🔎 Hali qidiryapman',
            'stopped' => '🙅 Endi qidirmayman',
        ],
        'where_options' => [
            'telegram' => '📢 Telegram-kanal',
            'olx' => '🛒 OLX',
            'site' => '🌐 Uybor, Uysot…',
            'agent' => '🤝 Rieltor',
            'friends' => '👥 Tanishlar',
            'street' => '🪧 Uy ustida, koʻchada',
            'other' => 'Boshqa',
        ],
    ],

    'fav' => [
        'empty' => 'Saralanganlar boʻsh. Kartochka ostidagi «⭐ Saralanganlarga»ni bosing — u shu yerda paydo boʻladi.',
        'title' => '⭐ Saralanganlar (:n)',
        'row' => ':i. :title · :channel',
        'row_plain' => ':i. :title',
        'footer' => 'Kartochkani yana ochish uchun eʼlonni bosing.',
        'prev' => '◀️',
        'next' => '▶️',
    ],

    'settings' => [
        'panel' => [
            'title' => '⚙️ Sozlamalar',
            'quiet' => '🌙 Sokin soatlar: :value. Bu vaqtda kartochkalar kelmaydi; tunda chiqqanlarning hammasi ertalab bitta toʻplamda keladi.',
            'quiet_off' => 'oʻch',
            'digest' => '📬 Toʻplamlar: :value — «toʻplam» rejimidagi radarlar uchun (/subs → radar).',
            'language' => '🌐 Til: :value',
            'currency' => '💱 Valyuta: :value',
            'news' => '📰 Xizmat yangiliklari: :value',
            'timezone' => 'Vaqt — Asia/Tashkent vaqti bilan.',
        ],
        'headers' => [
            'quiet' => '🌙 Sokin soatlar',
            'digest' => '📬 Toʻplamlar vaqti',
            'language' => '🌐 Til',
            'currency' => '💱 Valyuta',
            'news' => '📰 Xizmat yangiliklari',
        ],
        'quiet' => [
            'off' => 'oʻch.',
        ],
        'digest' => [
            'and' => ':first va :second',
        ],
        'currency' => [
            'usd' => 'Dollar, $',
            'uzs' => 'Soʻm',
        ],
        'news' => [
            'on' => 'Yuborish',
            'off' => 'Yubormaslik',
        ],
    ],

    'toasts' => [
        'saved' => 'Saqlab qoʻydim ✅',
    ],

    'owner_phone' => [
        'set' => '✅ Raqam tasdiqlandi. Eʼlonga qayting va siz bilan qanday bogʻlanishlarini tanlang.',
        'not_own' => 'Bu boshqa kishining kontakti. Pastdagi tugma orqali oʻz raqamingizni ulashing.',
        'not_uz' => 'Oʻzbekiston raqami (+998) kerak. Uni pastdagi tugma orqali ulashing.',
        'rejected' => 'Bu raqamni tasdiqlab boʻlmadi. Keyingi qadam eʼlonda koʻrsatilgan.',
        'no_window' => 'Tasdiqlash vaqti tugadi. Eʼlonni oching va «Raqamni ulashish» tugmasini yana bosing.',
        'prompt' => 'Eʼlon uchun raqamni tasdiqlashga pastdagi «📱 Raqamni ulashish» tugmasini bosing.',
        'cancelled' => 'Mayli, raqamni tasdiqlamaymiz. Ilovada eʼlonga qaytishingiz mumkin.',
        'back' => '↩️ Eʼlonga qaytish',
    ],

    'owner_new' => [
        'body' => 'Kvartirani ilovada ijaraga berishingiz mumkin: eʼlonni toʻldiring, uni uy izlayotganlar koʻradi.',
        'button' => '🏠 Kvartirani ijaraga berish',
    ],

    'owner' => [
        'intro' => '🏠 Oʻz kvartirangizni ijaraga berasizmi yoki sotasizmi?

Raqamni tasdiqlang — :brand uni eʼlonlardagi raqamlar bilan solishtira boshlashi bilan eʼlonlaringiz «Egasi · raqam tasdiqlangan» belgisini oladi. Koʻpchilik uy-joyni rieltorlarsiz qidiradi va bu belgi darhol koʻrinadi: lentada, xaritada va kartochkada.

Bu qanday ishlaydi: pastdagi «📱 Raqamni ulashish»ni bosing — Telegram botga akkauntingiz raqamini beradi. :brand hozircha uni eʼlonlardagi raqamlar bilan solishtira olmaydi: solishtirish ishga tushganda belgi paydo boʻladi — raqamni qayta tasdiqlash shart boʻlmaydi. Raqamning oʻzini saqlamaymiz — faqat uning xeshini (raqamli izini), keyinroq eʼlonlardagi raqamlar bilan solishtirish uchun.

Belgi oʻzining 1–2 ta kvartirasini ijaraga beradigan yoki sotadigan egalar uchun. Agar raqam 3 va undan koʻp turli kvartiralar haqidagi eʼlonlarda boʻlsa yoki u rieltor raqami deb belgilangan boʻlsa, belgi qoʻyilmaydi.',
        'declined' => 'Yaxshi, raqamni tasdiqlamaymiz. Qaytish — /owner.',
        'verified' => '✅ Raqam tasdiqlandi',
        'no_listings' => ':brand eʼlonlardagi raqamlarni u bilan solishtira olishi bilan eʼlonlaringizda «Egasi · raqam tasdiqlangan» belgisi paydo boʻladi — raqamni qayta tasdiqlash shart emas.',
        'status' => '✅ Raqamingiz tasdiqlangan',
        'removed' => 'Raqam olib tashlandi, «raqam tasdiqlangan» belgisi olindi. Qayta tasdiqlash — /owner.',
        // spec — Q-BOT-008
        'verified_with_listings' => 'Bu raqam bilan eʼlonlar topildi: :n. Ularda «Egasi · raqam tasdiqlangan» belgisi allaqachon bor.',
        // spec — Q-BOT-008
        'refused_realtor' => 'Bu raqam rieltor raqami deb belgilangan, shuning uchun egasi belgisi qoʻyilmaydi. Agar bu xato boʻlsa — qoʻllab-quvvatlashga yozing: /help.',
        // spec — Q-BOT-008
        'refused_many_flats' => 'Bu raqam 3 va undan koʻp turli kvartiralar haqidagi eʼlonlarda bor, shuning uchun egasi belgisi qoʻyilmaydi. Agar bu xato boʻlsa — qoʻllab-quvvatlashga yozing: /help.',
        // spec — Q-BOT-008
        'not_own_contact' => 'Bu sizning raqamingiz emas. Pastdagi «📱 Raqamni ulashish»ni bosing — Telegram akkauntingiz raqamini beradi.',
        'share_number' => '📱 Raqamni ulashish',
        'cancel' => 'Bekor qilish',
        'remove' => '🗑 Raqamni olib tashlash',
        'remove_confirm' => 'Tasdiqlangan raqam olib tashlansinmi? «Raqam tasdiqlangan» belgisi olinadi. Istalgan vaqtda qayta tasdiqlash mumkin — /owner.',
        'remove_yes' => '🗑 Ha, olib tashlash',
        'remove_cancel' => '✖️ Bekor qilish',
    ],

    'privacy' => [
        // WP-56 (L3, Q-SEC-021): adapted from TXT-BOT-083; the ru text is approved (DEC-141; the paragraphs on channel listings 2026-12-27, DEC-159), this translation waits for a reading
        'text' => '🔒 Maxfiylik

:brand xizmatini «:operator» MChJ yuritadi, Oʻzbekiston, Toshkent. Maʼlumotlaringiz saqlanadigan serverlar Oʻzbekistondan tashqarida joylashgan.

:brand siz haqingizda nimani saqlaydi: Telegram ID, til va sozlamalar, radarlar (saqlangan qidiruv shartlari), saralanganlar, kartochkalar ostidagi belgilar, eʼlonlarga shikoyatlar (aynan nima notoʻgʻriligi — 180 kun), «Uy-joy topdingizmi?» savoliga javoblar, kutish roʻyxatiga yozilgan boʻlsangiz, arizangiz, ilovada qaysi eʼlonlarni ochganingiz va qaysi kartochkalarni olganingiz, qayerdan kelganingiz (botga havoladagi belgi va, saytdan kelgan boʻlsangiz, tashrif raqami) va harakatlar jurnali — botda va ilovada nimani qachon bosganingiz, matnlarsiz (180 kungacha saqlanadi). Bot ism va kontaktlarni saqlamaydi — quyidagi eʼlon egasi kabineti haqidagi xatboshidagi holatlardan tashqari. Egasi belgisi uchun telefon — faqat uni oʻzingiz tasdiqlasangiz (/owner): unda raqamning oʻzini emas, maxfiy kalit bilan olingan xeshini va tasdiqlash sanasini saqlaymiz. Olib tashlash — oʻsha yerda «Raqamni olib tashlash» tugmasi bilan yoki barcha maʼlumotlarni oʻchirib. «Allaqachon ijaraga berilgan», «Bu rieltor» ovozlari va shikoyatlarni suiisteʼmoldan himoya qilish uchun Telegram profilidan uchta belgini saqlaymiz — Premium, foydalanuvchi nomi va profil rasmi bor-yoʻqligi (ism va rasmning oʻzi emas), Telegram ID boʻyicha esa akkauntning taxminiy yoshini baholaymiz.

Eʼlon egasi kabineti: eʼlonni oʻzingiz joylashtirsangiz, telefon raqamini eʼlon bilan birga ochiq matnda saqlaymiz. «:brand orqali» rejimida raqamni faqat siz soʻrovini maʼqullagan kishi oladi, «Raqamni koʻrsatish» rejimida — eʼlondagi «Raqamni koʻrsatish» tugmasini bosgan har bir kishi. Xaritada qoʻygan nuqtangizni eʼlon bilan birga saqlaymiz, lekin boshqalarga uni emas, surilgan nuqtani koʻrsatamiz. Lentada koʻrinayotgan eʼlon ochiq saytda ham koʻrinadi: rasm, narx, xonalar, maydon, qavat, tuman va moʻljal. Telefon raqami va tavsif u yerda yoʻq. Olib tashlangan eʼlon saytdan bir soat ichida yoʻqoladi, lekin qidiruv tizimlari sahifa nusxasini uzoqroq saqlashi mumkin. Rasmlarni eʼlon koʻrsatilayotgan yoki pauzada turgan paytda saqlaymiz; eʼlonni — uni oʻchirmaguningizcha, qoralamani esa oxirgi oʻzgarishdan keyin 180 kungacha. Kontakt soʻrovi Telegramdagi ismingiz bilan saqlanadi — uni eʼlon egasi koʻradi; soʻrov matnlarini soʻrov yopilganidan 90 kun oʻtib oʻchiramiz. Eʼlon lentadan ketganidan 90 kun oʻtib raqam, xaritadagi nuqta, matnlar va rasmlarni oʻchiramiz — statistika uchun narx, tuman va maydon qoladi. Biror raqam bilan eʼlon joylashni taqiqlagan boʻlsak, uning maxfiy kalit bilan olingan xeshini taqiqdan yoki raqamdan foydalanishga oxirgi urinishdan keyin uch yil saqlaymiz; u akkauntga bogʻlanmagan va maʼlumotlaringiz oʻchirilgandan keyin ham qoladi.

Eʼlon joylagan boʻlsangiz va boshqa foydalanuvchilar raqamingizni rieltor raqami deb belgilagan yoki sizni muallif sifatida bloklagan boʻlsa, maʼlumotlaringiz oʻchirilgach, raqamning maxfiy kalitli izi bizda qoladi: ularning belgilari yonida — akkauntlari bor ekan, «rieltor» belgisining oʻzida — uch yilgacha. U akkauntingizga bogʻlanmagan.

:llm_text

Geolokatsiya — faqat xaritada «Geolokatsiya boʻyicha aniqlash» yoki «Men qayerdaman»ni oʻzingiz bossangiz: shahar tanlanadi va nuqta toʻgʻridan-toʻgʻri ilovada chiziladi, bu koordinatalar botga yuborilmaydi va saqlanmaydi. Eʼloningiz nuqtasini oʻzingiz qoʻyasiz — uni eʼlon egasi kabineti haqidagi xatboshida aytilganidek saqlaymiz.

Nima uchun: mos eʼlonlarni yuborish, lentani koʻrsatish, bizga qayerdan kelishlarini (havoladagi belgi) bilish va xizmatda nima ishlayotganini, nima ishlamayotganini tushunish uchun. Maʼlumotlarni sotmaymiz. :analytics_text

Bot qayta ishlay olmagan xabarni xatoni topish uchun taxminan ikki hafta shifrlangan holda saqlaymiz, keyin oʻchiramiz. Til modeliga har bir murojaatni yozib, taxminan yarim yil saqlaymiz — sana, model, hajm, narx va soʻrovning maxfiy kalit bilan olingan izi, matnning oʻzisiz. Sayt va ilova veb-serverlarining IP-manzillar yozilgan jurnallarini 14 kun saqlaymiz.

:contact_text

Eʼlonlar: eʼlon egasi kabinetidagilardan tashqari hammasi ochiq Telegram-kanallardan ularni yigʻadigan boshqa xizmatdan keladi; har birida asl eʼlonga havola bor. Ularni koʻrsatish va qidirish uchun :brand matn, narx, joy, rasmlar, muallif telefoni va @username, kanal va post havolasini saqlaydi. Telefonni faqat ilovada yoki botda «Raqamni koʻrsatish» bosilgandan keyin koʻrsatamiz. Ochiq saytda rasm, narx, xonalar, maydon, qavat, tuman, moʻljal va xaritadagi nuqta koʻrinishi mumkin. Telefon va matn u yerda yoʻq. Xizmat post oʻchirilganini xabar qilsa yoki 60 kun yangilik boʻlmasa, eʼlon lentadan ketadi. Yana 90 kundan keyin matn, telefon, @username, moʻljal, nuqta, rasmlar va havolani oʻchiramiz; statistika uchun narx, shahar, tuman, xonalar soni va maydon qoladi. Har bir postning asl maʼlumotlarini, koʻrsatmasak ham, 90 kun shifrlab saqlaymiz.

Eʼloningiz yoki raqamingiz koʻrsatilishini istamasangiz — post havolasi yoki raqam bilan :support ga yozing. Shu raqamli kanal eʼlonlarini olib tashlaymiz, matni, telefoni va rasmlarini oʻchiramiz, bunday postlarni olmaymiz. Buning uchun raqamning maxfiy kalitli izini iltimosdan yoki bunday oxirgi postdan keyin uch yil saqlaymiz. Telefonsiz eʼlonni yashiramiz, yuqoridagi muddatda oʻchiramiz. Kanal chiqishi ham mumkin: eʼlonlarini shunday oʻchiramiz, yangilarini olmaymiz. Zaxira nusxalar haqida — quyida. «Maʼlumotlarimni oʻchirish» tugmasi kanal eʼlonlarini oʻchirmaydi. Oxirgi 14 kunda yuborilgan kartochkalarni bot «Eʼlon olib tashlandi» deb tuzatadi. Xarita — © OpenStreetMap contributors.

Oʻzingiz haqingizdagi hamma narsani pastdagi tugma bilan oʻchirishingiz mumkin: bazadan — darhol. Baza zaxira nusxalarida maʼlumotlar taxminan uch hafta, xotiradagi oʻchirilgan rasmlar 30 kungacha, sayt keshida bir soatgacha qoladi; keyin hammasi oʻzi oʻchadi. Oʻchirilgandan keyin bizda oʻchirish yozuvi qoladi: Telegram ID kalitli izi, bloklash belgilari, oʻchirish qachon va qanday soʻralgani va statistika xizmati oʻchirishni tasdiqlaguncha uning xizmat raqamlari — ismsiz, kontaktlarsiz, harakatlarsiz: baza nusxadan tiklansa ham oʻchirish bekor boʻlmaydi, bloklash saqlanadi. Unda yana 30 kun nechta uy egasi sizni rieltor deb belgilagani saqlanadi. Xuddi shunday iz ostida qaysi uy egalari sizni bloklaganini 30 kun, oʻchirish kuni nechta soʻrov yuborganingizni esa oʻsha kun oxirigacha saqlaymiz. Oʻchirilgan maʼlumotlar haqidagi bot xabarlarini oʻchirmaymiz, balki tuzatamiz; xabarni darhol tuzatib boʻlmasa, chat va xabar raqamini tuzatguncha saqlaymiz, lekin 30 kundan oshirmaymiz. Maʼlumotlaringiz nusxasi kerak boʻlsa, :support ga yozing — uni qoʻlda tayyorlaymiz. Batafsil — :privacy_url',
        'support' => 'Qoʻllab-quvvatlash va maʼlumotlaringiz haqidagi savollar: :support ga yozing — bu Telegramdagi oddiy akkaunt, :brand jamoasi 10 kun ichida javob beradi. Bot bu yozishmani oʻqimaydi va qayta ishlamaydi. Eʼloningiz olib tashlangani, tekshiruvda turgani yoki qabul qilinmaganiga rozi boʻlmasangiz ham shu yerga yozing.',
        'support_bot' => 'Qoʻllab-quvvatlash va maʼlumotlaringiz haqidagi savollar: :support ga yozing, :brand jamoasi alohida bot orqali 10 kun ichida javob beradi. Eʼloningiz olib tashlangani, tekshiruvda turgani yoki qabul qilinmaganiga rozi boʻlmasangiz ham shu yerga yozing. Xabaringizni Telegram yetkazadi, yordam boti uni operatorlarning oʻz Telegram akkauntlariga uzatadi, javob shu chatda keladi. Matn va fayllarni saqlamaymiz — ular Telegram chatlarida qoladi. Murojaatning oʻzini saqlaymiz: Telegram ID, :brand akkauntingiz bilan bogʻliqlik, til, eʼlon raqami, holat va vaqt. Yopilgan murojaatni oxirgi xabardan 30 kun, ochiq murojaatni 180 kun, bloklanganini 12 oy oʻtib, uzatilgan xabarlar raqamlarini esa 90 kun oʻtib oʻchiramiz. Qoʻllab-quvvatlashda bloklangan boʻlsangiz, Telegram ID raqamingizni maʼlumotlaringiz oʻchirilganidan yoki u yerga oxirgi xabaringizdan keyin yana 12 oygacha saqlaymiz.',
        'llm' => 'Botga nima qidirayotganingizni yozsangiz, matnni :llm til modeli tahlil qiladi; telefon raqamlari, foydalanuvchi nomlari, havolalar va e-mailni yuborishdan oldin yashiramiz, matnning oʻzini bot saqlamaydi.',
        'llm_none' => ':brand hozir til modellaridan foydalanmaydi: botga yozganlaringiz hech qayerga yuborilmaydi.',
        'analytics_eu' => 'Statistika uchun PostHog xizmatidan foydalanamiz (serverlari YeIda): u yerga harakatlar jurnali tasodifiy raqam ostida ketadi — Telegram ID, ism va telefonsiz, ilovadan esa har bir bosish va ekran; telefon raqamlari, eʼlon matnlari va siz kiritgan narsalar yashirilgan. Maʼlumotlaringizni oʻchirganingizda bu raqam endi hech kim bilan bogʻlanmaydi va PostHog dan uni hodisalar bilan birga oʻchirishni soʻraymiz — u yerda bu darhol emas, fonda boʻladi.',
        'analytics' => 'Statistika uchun PostHog xizmatidan foydalanamiz: u yerga harakatlar jurnali tasodifiy raqam ostida ketadi — Telegram ID, ism va telefonsiz, ilovadan esa har bir bosish va ekran; telefon raqamlari, eʼlon matnlari va siz kiritgan narsalar yashirilgan. Maʼlumotlaringizni oʻchirganingizda bu raqam endi hech kim bilan bogʻlanmaydi va PostHog dan uni hodisalar bilan birga oʻchirishni soʻraymiz — u yerda bu darhol emas, fonda boʻladi.',
        'analytics_none' => 'Statistika xizmati hozir ulanmagan: harakatlar jurnali va ilovadagi bosishlar hech qayerga yuborilmaydi.',
        // spec — WP-63 (DEC-122): adapted from legacy's landing policy; the ru text is approved (DEC-141), this translation is a draft
        'ads' => 'Instagram va Facebookdagi reklama: agar siz reklamamiz orqali kelgan boʻlsangiz, havola :site/go/… orqali toʻgʻridan-toʻgʻri botga olib kelgan — u yerda sahifa ham, cookie ham yoʻq. Shu oʻtishda havoladagi Meta reklama belgisini (fbclid), IP-manzil va brauzer turini 7 kunga eslab qolamiz. Oʻtishdan keyin 1 kun ichida shu havola orqali botni ishga tushirsangiz, bu yozuv akkauntingizga bogʻlanadi. Shunday havola orqali botni birinchi marta ishga tushirganingizda va birinchi radarni yoqqaningizda serverimiz bu haqda Metaga xabar beradi (Conversions API): faqat shu belgi, IP-manzil va brauzer turi yuboriladi — Telegram ID, ism, telefon va nima qidirayotganingizsiz. Shunda Meta qaysi reklama :brand foydali boʻlgan odamlarni olib kelishini tushunadi va uni oʻxshash odamlarga koʻrsatadi. 7 kundan keyin yozuv oʻchiriladi. Akkauntingizga bogʻlangan boʻlsa, darhol oʻchirish mumkin: /privacy buyrugʻi, «Maʼlumotlarimni oʻchirish» tugmasi. Bogʻlanmagan yozuv shu 7 kunni kutadi: kimniki ekanini bilmaymiz. Bazaning zaxira nusxalarida yozuv yana 21 kungacha qoladi.',
        'llm_voice' => 'Ovozli xabar :llm ga nutqni aniqlash uchun qanday boʻlsa shunday, raqamlar yashirilmasdan ketadi; audioning oʻzini bot saqlamaydi.',
        'delete_button' => '🗑 Maʼlumotlarimni oʻchirish',
        'delete_confirm' => 'Barcha maʼlumotlaringiz oʻchirilsinmi? Radarlar, saralanganlar, sozlamalar, belgilar, eʼlon egasi raqamining tasdigʻi va olingan kartochkalar tarixi oʻchiriladi, ularni qaytarib boʻlmaydi. Zaxira nusxalarida ular yana taxminan uch hafta saqlanadi va oʻzi yoʻqoladi.',
        'delete_yes' => '🗑 Ha, hammasini oʻchirish',
        'delete_cancel' => '✖️ Bekor qilish',
        'deleting' => 'Maʼlumotlaringiz oʻchirilmoqda…',
        'delete_failed' => 'Maʼlumotlarni oʻchirib boʻlmadi. /privacy buyrugʻini yuboring va qayta urinib koʻring.',
        'delete_running' => 'Maʼlumotlar allaqachon oʻchirilmoqda',
        'deleted' => 'Tayyor: maʼlumotlaringiz oʻchirildi. Qaytadan boshlash uchun — /start.',
    ],

    'digest' => [
        // spec — Q-BOT-003
        'header' => '📬 Toʻplam: :n',
        // spec — Q-BOT-003
        'row_withdrawn' => '🚫 olib tashlandi',
        'header_morning' => '📬 Ertalabki toʻplam: :n — tunda chiqqanlarning hammasi',
        // spec — Q-BOT-003
        'row' => ':i. :title · :channel · :time',
        // spec — Q-BOT-003
        'row_no_channel' => ':i. :title · :time',
        // spec — Q-BOT-003
        'more' => 'Yana :n ta — ilovada.',
    ],

    'buttons' => [
        'open_app' => '📱 :brand ni ochish',
        'radar_on' => '📡 Radarni yoqish',
        'open_flat' => '🏠 Kvartirani ochish',
        'open_application' => '📱 Ilovani ochish',
        'write_support' => '✉️ Qoʻllab-quvvatlashga yozish',
        'lang_ru' => '🇷🇺 Русский',
        'lang_uz' => '🇺🇿 Oʻzbekcha',
        'lang_en' => '🇬🇧 English',
        'back' => '◀️ Orqaga',
        'new_radar' => '➕ Yangi radar',
    ],

    // WP-89 draft copy, pending product approval.
    'requests' => [
        'listing' => 'uy',
        'answer_closed' => 'Bu javobni endi oʻzgartirib boʻlmaydi',
        'open_requests' => '📱 «Soʻrovlar»ni ochish',
        'open_listing' => '📱 Ilovada ochish',
        'open_app' => '📱 Ilovani ochish',
        'try_again' => '✉️ Qayta soʻrov yuborish',
        'action' => [
            'give' => 'Raqamni berish',
            'decline' => 'Mos kelmaydi',
            'reason_found' => 'Allaqachon kelishdim',
            'reason_agent' => 'Rieltorga oʻxshaydi',
            'undo' => 'Bekor qilish',
            'late' => 'Rieltor ekan',
        ],
        'who' => [
            'one' => 'yolgʻiz',
            'couple' => 'juftlik',
            'family' => 'oila',
            'students' => 'talabalar',
            'friends' => 'doʻstlar',
        ],
        'owner' => [
            'new' => '📩 Uy uchun soʻrov: :title',
            'name' => 'Telegramdagi ism: :name',
            'no_name' => 'Ism koʻrsatilmagan',
            'people' => ':count kishi',
            'move_in' => 'koʻchish: :when',
            'quote' => '«:message»',
            'more' => '📩 :title uchun yana :count ta soʻrov — «Soʻrovlar»da',
            'more_one' => '📩 :title uchun yana :count ta soʻrov — «Soʻrovlar»da',
            'more_few' => '📩 :title uchun yana :count ta soʻrov — «Soʻrovlar»da',
            'given' => 'Raqam berildi',
            'declined' => 'Mos kelmadi',
            'why' => 'Nega mos kelmadi? Javob berish shart emas — foydalanuvchiga bir xil xabar yuboramiz.',
            'found' => 'Sabab: boshqa odam bilan kelishilgan.',
            'agent' => 'Rieltor deb belgilandi',
            'late' => 'Raqam berildi · rieltor ekan',
            'expired' => 'Javobsiz',
            'cancelled' => 'Uy ijaraga berilgan',
            'erased' => 'Soʻrov foydalanuvchi iltimosiga koʻra oʻchirildi',
            'texts_pruned' => 'Saqlash muddati tugagani uchun ism va xabar oʻchirildi.',
        ],
        'seeker' => [
            'given' => '✅ Uy egasi suhbatga tayyor: :title. Raqam quyidagi tugmada.',
            'given_undone' => 'Uy egasi javobini bekor qildi — raqam hozircha yoʻq.',
            'soft_refusal' => ':title uyining egasi hozircha raqam berishga tayyor emas. Oʻxshash eʼlonlar:',
            'soft_refusal_none' => ':title uyining egasi hozircha raqam berishga tayyor emas. Yangi uylar ilovada.',
            'flat_let' => ':title allaqachon ijaraga berilgan. Boshqa uylar ilovada.',
            'expired' => ':title uyining egasi vaqtida javob bermadi. Yana soʻrov yuborishingiz mumkin.',
        ],
    ],

    // spec — Q-BOT-048
    'moderation' => [
        'published' => '🆕 Uy egasining :number-raqamli eʼloni: :title',
        'edited' => '✏️ :number-raqamli eʼlon oʻzgartirildi',
        'edited_groups' => '✏️ :number-raqamli eʼlon oʻzgartirildi: :groups',
        'held_review' => '⏸ :number-raqamli eʼlon tekshiruvda: :reason',
        'hold_reminder' => '⏰ :number-raqamli eʼlon :since dan beri qaror kutmoqda: :reason',
        'decision' => 'Qaror uchun: owner:release, owner:withdraw yoki owner:deny-phone',
        'photos' => 'Rasmlar: :count',
        'group_photos' => 'rasmlar',
        'group_description' => 'tavsif',
        'reason_check_agent' => 'rieltorlik tekshiruvi',
        'reason_votes_agent' => '«Bu rieltor» shikoyatlari',
        'reason_votes_fraud' => 'firibgarlik haqida shikoyatlar',
        'reason_votes_rented' => '«Ijaraga berilgan» shikoyatlari',
        'reason_moderator' => 'operator qarori',
        'reason_unknown' => 'sabab koʻrsatilmagan',
        'count_legacy_numbers' => 'Bir xil raqamli eʼlonlar: :count',
        'count_marked' => 'Rieltor belgilari: :count',
        'count_voters' => 'Shikoyat qilganlar: :count kishi',
        'count_weight' => 'Shikoyatlar vazni: :count',
        'open' => '📱 Ochish',
        'hold' => 'Olib tashlash',
        'confirm' => 'Ha, olib tashlash',
        'cancel' => 'Bekor qilish',
        'held' => 'Lentadan olib tashlandi',
        'already_held' => 'Allaqachon tekshiruvda',
        'erased' => 'Eʼlon oʻchirildi',
        'test' => 'Sinov: :brand uy egalarining eʼlonlari shu yerga keladi',
        'contact_quota' => '⚠️ :user-akkaunt raqam soʻrash chegarasidan oshdi. :day kuni soʻralgan eʼlonlar: :count',
        'contact_quota_block' => 'Bloklash: :command',
    ],
    'support' => [
        'welcome' => 'Assalomu alaykum! Bu :brand yordam xizmati. Savolingizni bitta xabarda yozing, operator shu yerda javob beradi.',
        'received' => 'Xabaringiz qabul qilindi. Operator shu chatda javob beradi.',
        'unavailable' => 'Hozir xabaringizni qabul qila olmaymiz. Iltimos, keyinroq urinib koʻring.',
        'too_many' => 'Ketma-ket juda koʻp xabar yuborildi. Bir oz kuting, oldingi xabarlarni oʻqiyapmiz.',
        'unsupported' => 'Matn, surat, hujjat, ovozli xabar va video qabul qilamiz. Iltimos, shu formatlardan birini yuboring.',
        'blocked' => 'Yordam xizmati bilan yozishma toʻxtatildi.',
        'error' => 'Xatolik yuz berdi. Qayta urinib koʻring.',
        'operator' => [
            'hello' => 'Siz :brand yordam xizmati operatorisiz. Foydalanuvchi xabariga javob yozing. Javobda /close bilan murojaatni yoping, /block va /unblock bilan yozishmani toʻxtating yoki tiklang, /who bilan murojaatni koʻring. Maʼlumotlar oʻchirilgan boʻlsa, murojaatning /unblock t_raqam buyrugʻini kiriting.',
            'header' => 'Murojaat №:number · til :locale · :who:listing',
            'answered' => 'Operator №:number murojaatga javob berdi:',
            'hint' => 'Foydalanuvchining xabariga javob yozing.',
            'user_unreachable' => 'Foydalanuvchi botni toʻxtatgan. Javob yetkazilmadi.',
            'closed' => '№:number murojaat yopildi.',
            'blocked' => '№:number yozishma toʻxtatildi.',
            'unblocked' => '№:number yozishma tiklandi.',
            'user' => ':brand foydalanuvchisi №:id',
            'guest' => ':brand hisobi yoʻq',
            'listing' => ' · eʼlon №:listing_number',
        ],
        'profile' => [
            'name' => ':brand · yordam xizmati',
            'description' => 'Savolingizni shu chatga yozing. :brand yordam xizmati operatori shu yerda javob beradi.',
            'short_description' => 'Telegramdagi :brand yordam xizmati.',
            'start' => 'Yordam xizmatiga yozish',
        ],
    ],
];
