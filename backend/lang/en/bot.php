<?php

/*
|--------------------------------------------------------------------------
| The bot's texts and button labels, English (WP-51)
|--------------------------------------------------------------------------
|
| The keys of `lang/ru/bot.php`. Captured English texts of the legacy bot (`tb` §3, §13: the commands, the welcome,
| `/settings`, «Saved ✅», the first welcome buttons) are verbatim except brand words and the city names of the welcome
| (LB-BOT-013: they come through `:cities`); everything else is a draft until a person proofreads it (Q-BOT-014).
| `tests/Fixtures/Bot/translation-status.json` says which is which. English place names, sentence case on buttons.
*/

return [

    'profile' => [
        'name' => ':brand · home search',
        'description' => '🇷🇺 RU · Жильё из Telegram-каналов Узбекистана: без повторов, с картой и радаром.

🇺🇿 UZ · Telegram-kanallardan uy-joy: takrorlarsiz, xarita va radar bilan.

🇬🇧 EN · Homes from Uzbekistan\'s Telegram channels in one feed: no duplicates, with a map and a radar for new ones.

Нажмите «Запустить» · «Boshlash»ni bosing · Tap “Start”

💬 :support
🌐 :site',
        'short_description' => 'Homes from Uzbekistan’s Telegram channels: no duplicates, with a map and a radar.
💬: :support
🌐: :site',
        'menu_button' => 'Open',
    ],

    'commands' => [
        'start' => 'Start',
        'app' => 'Open the app',
        'new' => 'New radar',
        'subs' => 'Radar',
        'fav' => 'Favorites',
        'settings' => 'Settings',
        'owner' => 'I’m the owner: verify my number',
        'help' => 'Help and contact',
        'privacy' => 'Privacy',
        'ping' => 'Connection check',
    ],

    'common' => [
        'source_unavailable' => 'Couldn’t load the listings — the source isn’t answering right now. Please try again in a minute.',
        'error' => 'Something broke on my side — sorry. Please try again a little later.',
        'slow_down' => 'Too many requests — please wait a minute.',
        'unknown_command' => 'I don’t know that command. New radar — /new, list — /subs, favorites — /fav, settings — /settings, help — /help.',
    ],

    'welcome' => [
        'intro' => '👋 Hi! :brand gathers home listings from Telegram channels in one place: :cities.',
        'counters' => 'Active right now: :active, new in the last 24 hours: :new.',
        'heading' => 'Why it beats the channels',
        'body' => '• all channels in one feed — no scrolling through dozens of chats
• filters: city, district, price, rooms, no agents
• a tidy card instead of a wall of text: price, district, floor, area, photos
• reposts merged: one flat listed by five agents is one card
• see if it’s cheaper or pricier than usual for the district, and where it is on the map
• 📡 radar: checks the channels for you and sends matching new listings to the chat right away

Browse everything in the app — and here in the chat the radar sends matching new listings as soon as they appear. The radar watches the channels for you.

You can turn on a radar here too: tap the button or type what you’re looking for, e.g. “2-room flat in Yunusobod up to $600”.',
        'demo_notice' => '🧪 Some sections still run on test data — the listings there are not real.',
    ],

    'city_names' => [
        'tashkent' => 'Tashkent',
        'tashkent_region' => 'Tashkent Region',
        'andijan' => 'Andijan',
        'namangan' => 'Namangan',
        'kokand' => 'Kokand',
        'fergana' => 'Fergana',
    ],

    'handoff' => [
        'body' => 'The flat you came for: :title. Open it with the button below 👇',
    ],

    'app' => [
        'body' => 'The listing feed, cards with photo galleries and favorites — in the app:',
    ],

    'help' => [
        'body' => '✉️ A question, a complaint or an idea — write to support: :support. We’ll answer there.',
        'unavailable' => 'Support is coming soon. For now, everything is in the app.',
    ],

    'ping' => [
        'details' => '🏓 pong · DB: ok · PostGIS: :version',
        'public' => '🏓 pong',
        'db_error' => '🏓 pong · DB: error',
    ],

    'wizard' => [
        'frame' => [
            'step' => '📡 New radar · step :n of :m',
            'step_first' => '📡 New radar · step 1',
        ],
        'context' => [
            'line' => '🏠 :deal · :object',
            'line_rooms' => '🏠 :deal · :object · :rooms',
            'rooms' => ':rooms rooms',
            'any_object' => 'any property',
            'deal' => [
                'rent_long' => 'Rent',
                'rent_daily' => 'Daily',
                'sale' => 'Buy',
            ],
            'object' => [
                'flat' => 'flat',
                'house' => 'house',
                'room' => 'room',
                'commercial' => 'commercial space',
                'land' => 'land plot',
            ],
        ],
        'deal' => [
            'question' => 'What are you looking for?',
            'rent_long' => '🔑 Long-term rent',
            'rent_daily' => '🌙 Daily rent',
            'sale' => '🏷 Buy',
        ],
        'object' => [
            'question' => 'What kind of property?',
            'flat' => 'Flat',
            'house' => 'House',
            'flat_or_house' => 'Flat or house',
            'room' => 'Room / shared flat',
            'commercial' => 'Commercial space',
            'land' => 'Land plot',
            'new_builds' => '🏗 New builds only',
        ],
        'rooms' => [
            'question' => 'How many rooms?',
            'any' => 'Doesn’t matter',
        ],
        'area' => [
            'question' => 'Which districts? Tick one or more and tap “Done”.',
            'hint_tashkent' => '“Centre” runs from Amir Temur Square to the Small Ring Road in the east and to Tashkent City and Sebzar in the west (the C-blocks, Oybek, Minor, Darkhan); “Near the centre” is about 2 km more around it, without the centre itself (Parkent, UzBum, Aviagorodok, Chorsu; if you want both, tick both); “Near the metro” means at most about 1 km to the nearest station (works together with a zone or districts). I measure the distance by the block, landmark or metro station in the listing, not by the district: Yunusabad district has both C-4, a kilometre from the centre, and block 19, 7.5 km away. Listings without a clear place won’t come for zones and districts; with “All of Tashkent” all of them come.',
            'hint_region' => 'You can tick towns and districts or keep “All of :city” — then every listing comes. The “Centre” and “Near the metro” zones don’t exist here — so far only Tashkent has them.',
            'hint_city' => 'You can tick districts of the region or keep “All of :city” — then every listing of the city and the region comes. The “Centre” and “Near the metro” zones exist only in Tashkent so far.',
            'hint_kokand' => ':city has no districts yet — every listing of the city comes.',
            'zone_center' => '🏛 Centre',
            'zone_near_center' => '🏙 Near the centre',
            'near_metro' => '🚇 Near the metro (up to ~1 km)',
            'whole_city' => 'All of :city',
            'done' => 'Done (:n)',
            'zone_cleared_districts' => 'District ticks removed: a zone and districts can’t be chosen together.',
        ],
        'budget' => [
            'question' => [
                'rent_long' => 'Monthly budget — up to how much?',
                'rent_daily' => 'Budget per day — up to how much?',
                'sale' => 'Budget to buy — up to how much?',
            ],
            'median_month' => ':city: half of the flats — up to :price a month',
            'median_total' => ':city: half of the flats — up to :price',
            'below_market_hint' => '“Not above market” — the price is not above the usual one of the nearest similar listings (otherwise of the district) and not above the district’s, with up to +10% allowed — that is “at the market level”: rent is compared among flats with the same number of rooms, purchase by the price per m². If there is no usual price (too few listings, no district or area given), a listing doesn’t come with this option.',
            'preset' => 'up to :price',
            'any' => 'Doesn’t matter',
            'own_amount' => '✍️ My own amount',
            'below_market' => '📊 Not above market',
        ],
        'amount' => [
            'prompt' => 'Write the amount in dollars as one number, e.g. 650 or 85000.',
            'invalid' => 'I didn’t get the amount. Write a number in dollars, e.g. 650.',
        ],
        'owner' => [
            'question' => 'Whose listings?',
            'hint' => '“No agents” hides obvious agents; listings without a mark stay. “Owners only” — only those clearly marked as the owner’s; there are noticeably fewer of them.',
            'any' => 'All listings',
            'no_agents' => 'No agents',
            'owners' => 'Owners only',
        ],
        'tenant' => [
            'question' => 'Who will live there?',
            'hint' => 'I’ll hide listings “for girls / guys / families only” that don’t fit you.',
            'family' => '👨‍👩‍👧 Family',
            'men' => '👨 Guy / guys',
            'women' => '👩 Girl / girls',
            'any' => 'Doesn’t matter',
        ],
        'pets' => [
            'question' => '🆕 Are pets OK?',
            'hint' => '“Not forbidden” — I won’t send listings that say “no pets”; where nothing is said about pets, I will. “Allowed” — only where it says “pets welcome”; there are few of those so far.',
            'not_forbidden' => '🐾 Not forbidden',
            'allowed' => '🐾 Allowed',
            'any' => 'Doesn’t matter',
        ],
        'cancel' => '✖️ Cancel',
        'cancelled' => 'Cancelled. New radar — /new, list — /subs',
    ],

    'review' => [
        'title' => '📡 New radar — check it',
        'flow' => [
            'per_day' => '📡 Over the last week — ≈:count listing a day (duplicates from different channels as one card).|📡 Over the last week — ≈:count listings a day (duplicates from different channels as one card).',
            'per_week' => '📡 Over the last week — :count listing a week: the radar will fire rarely.|📡 Over the last week — :count listings a week: the radar will fire rarely.',
            'none' => '📡 There were no such listings last week — the radar will rarely fire.',
        ],
        // DEV-021 (`bot.dev021`, off): the Mini App's flow wording (`sheet.flow*` of the legacy catalogue)
        'flow_shared' => [
            'per_day' => '📡 Radar: ≈:n a day',
            'per_week' => '📡 Radar: :n a week',
            'none' => '📡 None in the past week — radar will rarely go off',
        ],
        'too_broad' => 'That’s a lot: narrow the conditions or, after saving, turn on “📬 Send as a digest” in /subs.',
        'almost_nothing' => 'There are almost no such listings here: this city had only :count listing with this deal and property type last week — even without the other conditions.|There are almost no such listings here: this city had only :count listings with this deal and property type last week — even without the other conditions.',
        'broaden_title' => 'To get more:',
        'broaden_option' => '• :option — :flow',
        'broaden_flow' => [
            'week' => ':n a week',
        ],
        'broaden_options' => [
            'with_agents' => 'with agents too',
        ],
        'closing' => 'The radar will check the channels and send new listings matching these conditions as soon as they appear.',
        'edit' => [
            'deal' => '✏️ Deal',
            'object' => '✏️ Property',
            'rooms' => '✏️ Rooms',
            'area' => '✏️ Districts',
            'budget' => '✏️ Budget',
            'owner' => '✏️ Agents',
            'tenant' => '✏️ Who lives',
            'pets' => '✏️ Pets',
        ],
        'relax' => [
            'with_agents' => '✅ With agents too',
        ],
        'save' => '✅ Save',
    ],

    'summary' => [
        'home' => '🏠 :deal · :object',
        'home_rooms' => '🏠 :deal · :object · :rooms',
        'place' => '📍 :city · :districts',
        'place_whole' => '📍 All of :city',
        'budget' => [
            'month' => '💰 up to :price/month',
            'total' => '💰 up to :price',
            'total_below_market' => '💰 up to :price, not above market',
            'day' => '💰 up to :price/day',
            'month_below_market' => '💰 up to :price/month, not above market',
            'any_below_market' => '💰 any budget, not above market',
            'any' => '💰 any budget',
        ],
        'owner' => [
            'any' => '👤 all listings',
            'no_agents' => '👤 no agents',
            'owners' => '👤 owners only',
        ],
        'tenant' => [
            'family' => '👥 for a family',
            'men' => '👥 for men',
            'women' => '👥 for women',
        ],
        'near_metro' => 'near the metro',
        'pets' => [
            'not_forbidden' => '🐾 pets not forbidden',
            'allowed' => '🐾 pets allowed',
        ],
        'extra_filters' => '➕ and other conditions from the app',
    ],

    'radar' => [
        'edit_step' => 'Editing the radar · step :n of :m',
        'edit_title' => 'Radar — what to change?',
        'saved' => '✅ Radar is on',
        'saved_matches' => 'Matching right now: :n — the list is below. From now on the radar will send new ones as cards as soon as they appear.',
        'soon' => 'Radar is coming soon. We’ll turn on alerts about new listings shortly.',
        'open_list' => '📡 Radar',
        'saved_none' => 'No matching listings yet. From now on the radar will send new ones as cards as soon as they appear.',
        'limit_reached' => 'At most :n radars can be on. Delete or pause one in /subs and save again.',
        'limit_total' => 'At most :n radars in total, on and paused together. Delete one in /subs and save again.',
        'twin_exists' => 'This radar is already on',
        'open' => '📡 Open the radar',
        'edit_save' => '✅ Save',
        // WP-55 (M1): a code of the radar that left the reference data.
        'retired' => [
            'city' => '⚠️ This radar’s city is no longer supported, so the default city was set — check the conditions and save.',
            'area' => '⚠️ This radar’s district is no longer supported — choose the district again, then save.',
            'renovation' => '⚠️ This radar’s renovation is no longer supported — change the radar in the app.',
            'appliances' => '⚠️ This radar’s appliances are no longer supported — change the radar in the app.',
        ],
        'updated' => '✅ Radar changed',
        'updated_paused' => '✅ Changes saved',
        'title' => [
            'budget_month' => 'up to :price/month',
            'budget_day' => 'up to :price/day',
            'budget_total' => 'up to :price',
            'more' => '+:n',
        ],
    ],

    'starter' => [
        'title' => '🗂 Already there from the last 3 days: :n — newest first',
        'row' => ':i. :title · :channel · :time',
        'row_no_channel' => ':i. :title · :time',
        'footer' => 'Tap a number to open the card.',
    ],

    'tip' => [
        'body' => '💡 How to use it
• 📡 The radar checks the channels and sends matching new listings here as soon as they appear.
• Under a card: ⭐ — to favorites; “Agent” — if it’s not the owner writing; “Already rented” — I’ll remove it for everyone; “Hide similar” — this agent, channel or district.
• /subs — pause, edit and delete radars; /settings — quiet hours, so it doesn’t wake you at night.',
        'delivery' => '🔔 How should new listings come?
Right away, one by one — or as a digest in the morning and evening, at :times. You can change it any time: /subs.',
        'instant' => '⚡ Fine — I’ll send new listings right away, one by one. Change it: /subs.',
        'button_instant' => '⚡ Right away',
        'button_digest' => '📬 As a digest',
        // spec — Q-BOT-010
        'digest_chosen' => '📬 Fine — I’ll send a digest at :times. Change it: /subs.',
    ],

    'stale' => [
        'alert' => 'This form is outdated — start again: /new',
    ],

    'freetext' => [
        'review_title' => 'Here’s what I understood — check it',
        'note_deal_default' => 'You didn’t name the deal type — I set the default, fix it with the buttons below.',
        'note_unknown_place' => 'I couldn’t tell which district this is: :place. You can pick districts with the “✏️ Districts” button.',
        'not_understood' => 'I didn’t understand what to look for. Describe the home, e.g. “2-room flat in Yunusabad up to $600, no agents” — or set up a radar with the buttons.',
        // spec — DEV-028
        'unsupported_city' => 'The radar doesn’t know this city yet. Pick a city and districts with the buttons below.',
    ],

    'voice' => [
        // spec — Q-BOT-005
        'too_long' => 'This voice message is too long — I understand up to :seconds seconds. Record a shorter one or describe the home in text.',
    ],

    'card' => [
        'title' => [
            'flat_rooms' => ':rooms-room flat',
        ],
        'body' => [
            'title' => '🏠 :title · :deal',
            'title_plain' => '🏠 :title',
            'price_month' => '💰 :price/month',
            'price' => '💰 :price',
            'market_below' => '📊 :percent% below the usual of the :count nearest in regular buildings (within ~:distance km, ~:median/month)',
            'market_level' => '📊 at the usual level (:area, ~:median/month)',
            'market_level_sqm' => '📊 at the usual level (:area, ~:median/m²/month)',
            'market_below_area' => '📊 :percent% below the usual (:area, ~:median/month)',
            'market_above' => '📊 :percent% above the usual of the :count nearest in regular buildings (within ~:distance km, ~:median/month)',
            'market_above_area' => '📊 :percent% above the usual (:area, ~:median/month)',
            'market_below_sqm' => '📊 :percent% below the usual of the :count nearest in regular buildings (within ~:distance km, ~:median:unit)',
            'market_above_sqm' => '📊 :percent% above the usual of the :count nearest in regular buildings (within ~:distance km, ~:median:unit)',
            'market_below_area_sqm' => '📊 :percent% below the usual (:area, ~:median:unit)',
            'market_above_area_sqm' => '📊 :percent% above the usual (:area, ~:median:unit)',
            'market_level_unit' => '📊 at the usual level (:area, ~:median:unit)',
            'unit_sqm_month' => '/m²/month',
            'unit_sqm' => '/m²',
            'place' => '📍 :place',
            'place_distance' => '📍 :place · ~:km km to the centre',
            'metro' => '🚇 :station · ~:km km to the centre',
            'metro_station' => '🚇 :station',
            'facts' => '🏢 :area m² · floor :floor/:floors',
            'area' => '🏢 :area m²',
            'repair' => '🛠 :repair',
            'terms' => '👨‍👩‍👧 :terms',
            'summary' => '📝 From the listing: :summary',
            'source' => '🔗 :channel · 🕐 :time, :ago',
            'source_more' => '🔗 :channel · :more more · 🕐 :time, :ago',
            'source_plain' => '🔗 :channel',
            'source_more_plain' => '🔗 :channel · :more more',
            'ago_days' => ':n d ago',
            'ago_hours' => ':n h ago',
            'deal' => [
                'rent_long' => 'rent',
                'rent_daily' => 'daily rent',
                'sale' => 'sale',
            ],
        ],
        'venue' => [
            'title' => ':title · :district · :price',
            'address' => ':district · :address',
        ],
        'rented' => [
            'line' => '🚫 Rented — by your mark (we’ll take it down for others once it’s confirmed)',
            'marked' => 'Marked as rented — hidden for you; we’ll take it down for others once more people confirm',
            'undone' => 'Listing is back',
        ],
        // spec — Q-BOT-031
        'withdrawn' => '🚫 Listing withdrawn',
        'withdrawn_toast' => 'Listing withdrawn — the buttons no longer work',
        'fav' => [
            'added' => 'Added to favorites ⭐ — list: /fav',
            'removed' => 'Removed from favorites',
        ],
        'photos_unavailable' => 'Photos are no longer available',
        'deposit' => [
            'required' => '🔐 deposit',
            'not_required' => '🔐 no deposit',
        ],
        'contact_owner' => '✉️ Contact the owner',
        'show_phone' => '📞 Show number',
        'phone' => '📞 :phone',
        'call_link' => 'You can call through the link:',
        'call_button' => '📞 Call',
        'phone_unavailable' => 'The number is not available right now',
        'daily_limit' => 'Today’s viewing limit is used up — try again tomorrow.',
        // DEC-127: the daily report cap the Mini App's reports share
        'report_limit' => 'Today’s report limit is used up — try again tomorrow.',
        'hide' => [
            'prompt' => 'What to hide?',
            'saved' => 'Hidden. Remove the rule — /subs → radar → “Show hidden”',
            'channel' => '📢 Channel :channel',
            'district' => '📍 District :district',
            // spec — Q-BOT-009
            'realtor' => '👤 This agent',
            'cancel' => '✖️ Cancel',
            'which_radar' => 'Hide it in which radar?',
            'no_radar' => 'Rules live in a radar. Turn a radar on first: /new',
            // DEV-034 (bot.hide_rules.scope = user)
            'saved_user' => 'Hidden. To remove the rule — in the app: Settings → Hidden',
        ],
        'agent' => [
            'voted' => 'Saved the number as an agent’s — I’ll mark it in all their listings',
            'already' => 'Already marked',
            // DEV-010 (bot.dev010)
            'dev010_voted' => 'Thanks, we will check',
            'undo' => '↩️ Not an agent',
            'withdrawn' => 'Mark removed',
        ],
        'buttons' => [
            'open_in_app' => '📱 Open in the app',
            'map' => '📍 On the map',
            'original' => '🔗 Open the original',
            'more_photos' => '📷 :n more photos',
            'fav_add' => '⭐ To favorites',
            'fav_on' => '★ In favorites',
            'agent' => 'Agent',
            'rented' => 'Already rented',
            'not_rented' => '↩️ Not rented',
            'hide_similar' => 'Hide similar',
        ],
        // spec — Q-BOT-002
        'radar_line' => '📡 Radar: :title',
        'demo_marker' => '🧪 Demo data',
        // spec — WP-66: the rich card; the names of its rows are those of the Mini App's preview (`settings.cards.demo.*`)
        'rich' => [
            'price_month' => ':price/month',
            'center' => '~:km km to the centre',
            'area_only' => ':area m²',
            'area_floor' => ':area m² · floor :floor/:floors',
            'rows' => [
                'district' => 'District',
                'metro' => 'Metro',
                'area' => 'Area',
                'landlord' => 'Listed by',
                'seller' => 'Listed by',
            ],
            'owner' => '🏠 Owner',
            'details' => '📝 Description',
        ],
    ],

    'subs' => [
        'empty' => 'No radars yet. Describe what you’re looking for and I’ll turn on the first one: it will watch the channels and send matching new listings here, to the chat.',
        'list_title' => '📡 Radar (:k of :max)',
        'list_hint' => 'The radar checks the channels and sends new listings to the chat. ▶️ — on, ⏸ — paused. Tap a radar to change it.',
        'title' => [
            'deal' => [
                'rent_long' => 'Rent',
            ],
            'object' => [
                'flat' => 'flat',
            ],
            'rooms' => ':rooms rooms',
            'districts_more' => ':district +:n',
            'budget_month' => 'up to :price/month',
        ],
        'card' => [
            'status_active' => '▶️ On — new listings come right away',
            'status_paused' => '⏸ Paused — no listings come',
            'status_digest' => '📬 As a digest — a list of new listings at set times (/settings)',
            'hidden' => '🙈 hidden: :rules',
            'hidden_author' => 'agent',
        ],
        'delete_confirm' => 'Delete the radar “:title”?',
        'paused' => 'Paused ⏸',
        'resumed' => 'Radar is on again ▶️ Nothing new that matches yet — I’ll send it when it appears',
        'resumed_found' => 'Radar is on again ▶️ :count listing you haven’t seen is below|Radar is on again ▶️ :count listings you haven’t seen are below',
        'mode_digest' => 'Now — as a digest at set times',
        'mode_instant' => 'Now — right away',
        'hidden_shown' => 'Hidden listings are shown again',
        'hidden_rules' => '🙈 Hidden in this radar. Tap ✖ to show it again:',
        'rule_removed' => 'Showing it again',
        'unhide_all_confirm' => 'Show everything hidden in this radar?',
        'deleted' => 'Radar deleted',
        'row_active' => '▶️ :title',
        'row_paused' => '⏸ :title',
        'buttons' => [
            'pause' => '⏸ Pause',
            'resume' => '▶️ Turn on',
            'mode_digest' => '📬 Send as a digest',
            'mode_instant' => '📡 Send right away',
            'show_hidden' => '🙉 Show hidden',
            'edit' => '✏️ Edit',
            'delete' => '🗑 Delete',
            'delete_yes' => '🗑 Yes, delete',
            'delete_cancel' => '✖️ Cancel',
            'to_list' => '◀️ To the list',
            'hidden_count' => '🙈 Hidden (:n)',
            'unhide_all' => '🙉 Show all hidden',
            'remove_rule' => '✖ :rule',
        ],
    ],

    'found' => [
        'question' => '🏠 Found a home?',
        'question_hint' => 'Tell us with one button — this way we’ll see whether :brand helps you search.',
        'where' => '🏠 Where did you find it?',
        'where_hint' => 'Tell us — this way we’ll see which listings we are missing.',
        'thanks' => '🎉 Congratulations! Thanks for telling us — it helps us get better.',
        // spec — Q-BOT-006
        'searching' => '🔎 Good luck with the search! The radar will keep sending matching new listings.',
        // spec — Q-BOT-006
        'stopped' => '🙅 Got it, thanks. You can pause or delete radars in /subs.',
        'answers' => [
            'here' => '🎉 Yes, through :brand',
            'elsewhere' => '🏠 Yes, somewhere else',
            'searching' => '🔎 Still looking',
            'stopped' => '🙅 Not looking anymore',
        ],
        'where_options' => [
            'telegram' => '📢 Telegram channel',
            'olx' => '🛒 OLX',
            'site' => '🌐 Uybor, Uysot…',
            'agent' => '🤝 Agent',
            'friends' => '👥 Friends',
            'street' => '🪧 On the building, on the street',
            'other' => 'Other',
        ],
    ],

    'fav' => [
        'empty' => 'Favorites are empty. Tap “⭐ To favorites” under a card — it will appear here.',
        'title' => '⭐ Favorites (:n)',
        'row' => ':i. :title · :channel',
        'row_plain' => ':i. :title',
        'footer' => 'Tap a listing to open its card again.',
        'prev' => '◀️',
        'next' => '▶️',
    ],

    'settings' => [
        'panel' => [
            'title' => '⚙️ Settings',
            'quiet' => '🌙 Quiet hours: :value. No cards are sent during this time; everything that appeared overnight comes as one digest in the morning.',
            'quiet_off' => 'off',
            'digest' => '📬 Digests: :value — for radars in “digest” mode (switch it in /subs → radar).',
            'language' => '🌐 Language: :value',
            'currency' => '💱 Currency: :value',
            'news' => '📰 Service news: :value',
            'timezone' => 'Times are in Asia/Tashkent.',
        ],
        'headers' => [
            'quiet' => '🌙 Quiet hours',
            'digest' => '📬 Digest times',
            'language' => '🌐 Language',
            'currency' => '💱 Currency',
            'news' => '📰 Service news',
        ],
        'quiet' => [
            'off' => 'off',
        ],
        'digest' => [
            'and' => ':first and :second',
        ],
        'currency' => [
            'usd' => 'Dollars, $',
            'uzs' => 'Soʻm',
        ],
        'news' => [
            'on' => 'Send',
            'off' => 'Don’t send',
        ],
    ],

    'toasts' => [
        'saved' => 'Saved ✅',
    ],

    'owner_phone' => [
        'set' => '✅ Number confirmed. Return to the listing to choose how people can contact you.',
        'not_own' => 'This is someone else’s contact. Use the button below to share your own number.',
        'not_uz' => 'You need an Uzbekistan number with +998. Share it using the button below.',
        'rejected' => 'We couldn’t confirm this number. Open the listing to see what to do next.',
        'no_window' => 'The confirmation window expired. Open the listing and tap “Share my number” again.',
        'prompt' => 'To confirm the number for your listing, tap “📱 Share my number” below.',
        'cancelled' => 'Okay, we’ll leave the number unconfirmed. You can return to the listing in the app.',
        'back' => '↩️ Return to listing',
    ],

    'owner_new' => [
        'body' => 'Rent out your apartment in the app. Fill out the listing so people looking for a place can find it.',
        'button' => '🏠 Rent out an apartment',
    ],

    'owner' => [
        'intro' => '🏠 Renting out or selling your own flat?

Verify your number — and as soon as :brand can compare it with the numbers in listings, your listings will carry the mark “Owner · number verified”. Many people look for a home without agents, and this mark is visible right away: in the feed, on the map and on the card.

How it works: tap “📱 Share my number” below — Telegram will pass your account’s number to the bot. :brand can’t compare it with the numbers in listings yet: the mark will appear once it can — you won’t need to verify the number again. We don’t store the number itself — only its hash (a digital fingerprint), to compare it with the numbers in listings later.

The mark is for owners who rent out or sell 1–2 of their own flats. If the number is in listings of 3 or more different flats, or it was marked as an agent’s number, we don’t set the mark.',
        'declined' => 'OK, we won’t verify the number. To come back — /owner.',
        'verified' => '✅ Number verified',
        'no_listings' => 'The mark “Owner · number verified” will appear on your listings as soon as :brand can compare the numbers in listings with it — there is no need to verify the number again.',
        'status' => '✅ Your number is verified',
        'removed' => 'Number removed, the “number verified” mark is gone. Verify again — /owner.',
        // spec — Q-BOT-008
        'verified_with_listings' => 'Found listings with this number: :n. They already carry the mark “Owner · number verified”.',
        // spec — Q-BOT-008
        'refused_realtor' => 'This number is marked as an agent’s, so we don’t set the owner mark. If this is a mistake, write to support: /help.',
        // spec — Q-BOT-008
        'refused_many_flats' => 'This number is in listings of 3 or more different flats, so we don’t set the owner mark. If this is a mistake, write to support: /help.',
        // spec — Q-BOT-008
        'not_own_contact' => 'This is not your number. Tap “📱 Share my number” below — Telegram will pass your account’s number.',
        'share_number' => '📱 Share my number',
        'cancel' => 'Cancel',
        'remove' => '🗑 Remove the number',
        'remove_confirm' => 'Remove the verified number? The “number verified” mark will be taken off. You can verify again at any time — /owner.',
        'remove_yes' => '🗑 Yes, remove',
        'remove_cancel' => '✖️ Cancel',
    ],

    'privacy' => [
        // WP-56 (L3, Q-SEC-021): adapted from TXT-BOT-083; the ru text is approved (DEC-141; the paragraphs on channel listings 2026-12-27, DEC-159), this translation waits for a reading
        'text' => '🔒 Privacy

:brand is run by :operator LLC, Uzbekistan, Tashkent. The servers that hold your data are outside Uzbekistan.

What :brand stores about you: your Telegram ID, language and settings, radars (saved search conditions), favorites, the marks under cards, your reports on listings (what exactly you said is wrong — for 180 days), your answers to “Found a home?”, your waiting list request if you made one, which listings you opened in the app and which cards you already received, where you came from (the tag in the link to the bot and, if you came from the site, the visit number) and an action log — what you tapped in the bot and the app and when, without texts (kept for up to 180 days). The bot doesn’t store your name or contacts — except in the cases of the paragraph on the owner cabinet below. A phone for the owner mark — only if you verify it yourself (/owner): then we store not the number itself but its hash under a secret key and the date of verification. Remove it — there, with the “Remove the number” button, or by deleting all your data. To protect the “Already rented” and “Agent” votes and the reports from abuse we store three marks of your Telegram profile — whether you have Premium, a username and a profile photo (not the name or photo themselves), and estimate the age of the account from the Telegram ID.

Owner cabinet: if you post a listing yourself, we store your phone number in plain text with the listing. In “Through :brand” mode only a person whose request you approve gets the number, in “Show my number” mode — anyone who taps “Show number”. The point you put on the map is stored with the listing, but others see a shifted point instead of it. A listing shown in the feed is also visible on the public website: a photo, the price, rooms, area, floor, district and landmark. The phone number and the description are not there. A listing taken down leaves the website within an hour, but search engines may keep a copy of the page longer. We keep the photos while the listing is shown or paused; the listing — until you delete it, and a draft — up to 180 days after its last change. A contact request is stored with your Telegram first name — the owner sees it; the texts of requests are erased 90 days after the request was closed. 90 days after a listing left the feed we erase the number, the point on the map, the texts and the photos — the price, district and area stay for statistics. If we barred a number from listings, we keep its hash under a secret key for three years after the ban or the last attempt to use the number; it is not linked to an account and stays after your data is deleted.

If you posted a listing and other users marked your number as an agent’s or blocked you as an author, a fingerprint of the number computed with a secret key stays with us after your data is deleted: next to their marks while their accounts exist, and with the “agent” mark itself for up to three years. It is not linked to your account.

:llm_text

Geolocation — only if you tap “Detect by geolocation” or “Where am I” on the map yourself: the city is picked and the point is drawn right in the app, these coordinates are not sent to the bot and not stored. The point of your own listing is different: you place it yourself, and we store it as the paragraph on the owner cabinet says.

Why: to send you matching listings, show the feed, know where people come from (the tag in the link) and understand what works in the service and what doesn’t. We don’t sell data. :analytics_text

A message the bot could not process in the end is kept encrypted for about two weeks to find the error, then erased. Each call to a language model is logged and kept for about half a year — the date, model, size, cost and a fingerprint of the input computed with a secret key, without the text itself. The web server logs of the site and the app, with IP addresses, are kept for 14 days.

:contact_text

Listings: everything except the listings of the owner cabinet comes from another service that collects them from public Telegram channels; each has a link to the original. To show and search them, :brand stores the text, price, place, photos, the author’s phone and @username, the channel and the link to the post. We show the phone only after a tap on “Show number” in the app or the bot. The public website may show a photo, the price, rooms, area, floor, district, landmark and the point on the map. The phone and the text are not there. When the service reports a post deleted, or after 60 days without news of it, the listing leaves the feed. 90 days later we erase the text, phone, @username, landmark, map point, photos and link; the price, city, district, number of rooms and area stay for statistics. The original data of every post, even one we don’t show, is kept encrypted for 90 days.

Don’t want your listing or number shown — write to :support with the link to the post or the number. We take down all channel listings with this number, erase their text, phone and photos and take no more posts with it. For that we keep a keyed fingerprint of the number for three years after the request or the last post with it. A listing without a phone is hidden, and erased in the periods above. A whole channel can leave: its listings go the same way and we take no new ones. Backups: see below. The “Delete my data” button does not remove channel listings. The bot changes the cards sent in the last 14 days to “Listing withdrawn”. Map — © OpenStreetMap contributors.

You can delete everything about yourself with the button below: from the database — at once. Database backups keep the data for about three weeks, deleted photos stay in the storage for up to 30 days and in the site’s cache for up to an hour; then everything is erased by itself. After the deletion we keep a record of it: a fingerprint of your Telegram ID computed with a secret key, the block marks, when and how the deletion was requested and, until the analytics service confirms its deletion, its service ids — no name, no contacts, no actions — so that the deletion survives a restore of the database from a backup and a block stays. For 30 more days it also holds how many owners marked you as an agent. Under the same kind of fingerprint we keep which owners blocked you, for 30 days, and how many requests you sent on the day of the deletion, until the end of that day. The bot’s messages about erased data are edited, not deleted; if a message can’t be edited at once, we keep its number and the chat’s until it is, for 30 days at most. Need a copy of your data — write to :support, we put it together by hand. More — :privacy_url',
        'support' => 'Support and questions about your data: write to :support — it is an ordinary Telegram account, and the :brand team answers within 10 days. The bot neither reads nor processes this conversation. Write there too if you disagree that your listing was taken down, is held for review or was not accepted.',
        'support_bot' => 'Support and questions about your data: write to :support, the :brand team answers through a separate bot within 10 days. Write there too if you disagree that your listing was taken down, is held for review or was not accepted. Telegram delivers your message, the support bot passes it to the operators’ own Telegram accounts, and the answer comes in the same chat. We don’t store the text and files — they stay in the Telegram chats. We store the thread: your Telegram ID, the link to your :brand account, the language, listing number, status and times. We erase a closed thread 30 days after the last message, an open one after 180 days, a blocked one after 12 months, and the numbers of the passed messages after 90 days. If support blocked you, we keep your Telegram ID for up to 12 months more after your data is deleted or your last message there.',
        'llm' => 'When you tell the bot what you are looking for, the text is parsed by the language model :llm; phone numbers, usernames, links and e-mails are hidden before it is sent, and the bot doesn’t store the text itself.',
        'llm_none' => ':brand uses no language model at the moment: what you write to the bot is not sent anywhere.',
        'analytics_eu' => 'For statistics we use PostHog (servers in the EU): the action log goes there under a random number — without your Telegram ID, name and phone, and from the app — every tap and screen; phone numbers, listing texts and what you type are hidden. When you delete your data, that number is no longer linked to anyone, and we ask PostHog to erase it with its events — this happens there in the background, not at once.',
        'analytics' => 'For statistics we use PostHog: the action log goes there under a random number — without your Telegram ID, name and phone, and from the app — every tap and screen; phone numbers, listing texts and what you type are hidden. When you delete your data, that number is no longer linked to anyone, and we ask PostHog to erase it with its events — this happens there in the background, not at once.',
        'analytics_none' => 'No analytics service is connected at the moment: the action log and the taps in the app are not sent anywhere.',
        // spec — WP-63 (DEC-122): adapted from legacy's landing policy; the ru text is approved (DEC-141), this translation is a draft
        'ads' => 'Ads on Instagram and Facebook: if you came from our ad, the link went through :site/go/… straight to the bot — there is no page and no cookie there. On that hop we keep Meta’s ad click ID from the link (fbclid), your IP address and browser type for 7 days. If you start the bot from this link within 1 day of the hop, this record is linked to your account. When you start the bot from such a link for the first time and when you turn on your first radar, our server tells Meta about it (Conversions API): we send only that click ID, IP address and browser type — no Telegram ID, name, phone or what you’re searching for. This way Meta learns which ads bring people who find :brand useful and shows them to similar people. After 7 days we delete this record. If it is linked to your account, you can delete it at once: the /privacy command, the “Delete my data” button. A record that is not linked waits for those 7 days: we don’t know whose it is. Database backups keep the record for up to 21 days more.',
        'llm_voice' => 'A voice message goes to speech recognition at :llm as recorded, without hiding numbers; the bot doesn’t store the audio itself.',
        'delete_button' => '🗑 Delete my data',
        'delete_confirm' => 'Delete all your data? Radars, favorites, settings, marks, the owner number verification and the history of received cards will be erased and can’t be restored. Backups keep it for about three weeks more, then lose it by themselves.',
        'delete_yes' => '🗑 Yes, delete everything',
        'delete_cancel' => '✖️ Cancel',
        'deleting' => 'Deleting your data…',
        'delete_failed' => 'Couldn’t delete your data. Send /privacy and try again.',
        'delete_running' => 'Deletion is already in progress',
        'deleted' => 'Done: your data is deleted. To start again — /start.',
    ],

    'digest' => [
        // spec — Q-BOT-003
        'header' => '📬 Digest: :n',
        // spec — Q-BOT-003
        'row_withdrawn' => '🚫 withdrawn',
        'header_morning' => '📬 Morning digest: :n — everything that appeared overnight',
        // spec — Q-BOT-003
        'row' => ':i. :title · :channel · :time',
        // spec — Q-BOT-003
        'row_no_channel' => ':i. :title · :time',
        // spec — Q-BOT-003
        'more' => 'And :n more — in the app.',
    ],

    'buttons' => [
        'open_app' => '📱 Open :brand',
        'radar_on' => '📡 Turn on radar',
        'open_flat' => '🏠 Open the flat',
        'open_application' => '📱 Open the app',
        'write_support' => '✉️ Write to support',
        'lang_ru' => '🇷🇺 Русский',
        'lang_uz' => '🇺🇿 Oʻzbekcha',
        'lang_en' => '🇬🇧 English',
        'back' => '◀️ Back',
        'new_radar' => '➕ New radar',
    ],

    // WP-89 draft copy, pending product approval.
    'requests' => [
        'listing' => 'the flat',
        'answer_closed' => 'This answer can no longer be changed',
        'open_requests' => '📱 Open requests',
        'open_listing' => '📱 Open in the app',
        'open_app' => '📱 Open the app',
        'try_again' => '✉️ Send another request',
        'action' => [
            'give' => 'Share number',
            'decline' => 'Decline',
            'reason_found' => 'Already found someone',
            'reason_agent' => 'Seems to be an agent',
            'undo' => 'Undo',
            'late' => 'Turned out to be an agent',
        ],
        'who' => [
            'one' => 'one person',
            'couple' => 'couple',
            'family' => 'family',
            'students' => 'students',
            'friends' => 'friends',
        ],
        'owner' => [
            'new' => '📩 Request for :title',
            'name' => 'Telegram name: :name',
            'no_name' => 'No name provided',
            'people' => ':count people',
            'move_in' => 'move-in: :when',
            'quote' => '“:message”',
            'more' => '📩 :count more requests for :title in Requests',
            'more_one' => '📩 :count more request for :title in Requests',
            'more_few' => '📩 :count more requests for :title in Requests',
            'given' => 'Number shared',
            'declined' => 'Declined',
            'why' => 'Why did you decline? You can skip this. The seeker will get the same reply.',
            'found' => 'Reason: already found someone else.',
            'agent' => 'Marked as an agent',
            'late' => 'Number shared · turned out to be an agent',
            'expired' => 'No answer',
            'cancelled' => 'Flat rented',
            'erased' => 'Request removed at the user’s request',
            'texts_pruned' => 'The name and message were removed when the retention period ended.',
        ],
        'seeker' => [
            'given' => '✅ The owner is ready to talk: :title. Use the button below for the number.',
            'given_undone' => 'The owner withdrew the answer. The number is currently unavailable.',
            'soft_refusal' => 'The owner of :title isn’t ready to share their number. See similar listings:',
            'soft_refusal_none' => 'The owner of :title isn’t ready to share their number. See new listings in the app.',
            'flat_let' => ':title has already been rented. Find other listings in the app.',
            'expired' => 'The owner of :title didn’t answer in time. You can send another request.',
        ],
    ],

    // spec — Q-BOT-048
    'moderation' => [
        'published' => '🆕 Owner listing #:number: :title',
        'edited' => '✏️ Listing #:number was edited',
        'edited_groups' => '✏️ Listing #:number was edited: :groups',
        'held_review' => '⏸ Listing #:number is under review: :reason',
        'hold_reminder' => '⏰ Listing #:number has awaited a decision since :since: :reason',
        'decision' => 'Decide with owner:release, owner:withdraw or owner:deny-phone',
        'photos' => 'Photos: :count',
        'group_photos' => 'photos',
        'group_description' => 'description',
        'reason_check_agent' => 'agent check',
        'reason_votes_agent' => 'agent reports',
        'reason_votes_fraud' => 'fraud reports',
        'reason_votes_rented' => 'already rented reports',
        'reason_moderator' => 'moderator decision',
        'reason_unknown' => 'reason unspecified',
        'count_legacy_numbers' => 'Listings with the same number: :count',
        'count_marked' => 'Agent flags: :count',
        'count_voters' => 'People who reported: :count',
        'count_weight' => 'Report weight: :count',
        'open' => '📱 Open',
        'hold' => 'Hold',
        'confirm' => 'Yes, hold',
        'cancel' => 'Cancel',
        'held' => 'Removed from the feed',
        'already_held' => 'Already under review',
        'erased' => 'Listing removed',
        'test' => 'Test: :brand owner listing notices will arrive here',
        'contact_quota' => '⚠️ Account :user passed the limit of phone number requests. Listings on :day: :count',
        'contact_quota_block' => 'Block it: :command',
    ],
    'support' => [
        'welcome' => 'Hello! This is :brand support. Send your question in one message and an operator will reply here.',
        'received' => 'We received your message. An operator will reply in this chat.',
        'unavailable' => 'We cannot take your message right now. Please try again later.',
        'too_many' => 'You sent too many messages in a row. Please wait while we read the earlier ones.',
        'unsupported' => 'We accept text, photos, documents, voice messages and videos. Please send one of these formats.',
        'blocked' => 'Your conversation with support has been paused.',
        'error' => 'Something went wrong. Please try again.',
        'operator' => [
            'hello' => 'You are a :brand support operator. Reply to the user’s message. In a reply, use /close to close the thread, /block or /unblock to stop or resume it, and /who to see the thread details. If the thread data was erased, use /unblock t_ followed by the thread number.',
            'header' => 'Thread #:number · language :locale · :who:listing',
            'answered' => 'An operator answered thread #:number:',
            'hint' => 'Reply to the user’s message.',
            'user_unreachable' => 'The user stopped the bot. The reply could not be delivered.',
            'closed' => 'Thread #:number was closed.',
            'blocked' => 'Thread #:number was blocked.',
            'unblocked' => 'Thread #:number was unblocked.',
            'user' => ':brand user #:id',
            'guest' => 'No :brand account',
            'listing' => ' · listing #:listing_number',
        ],
        'profile' => [
            'name' => ':brand · support',
            'description' => 'Send a question in this chat. A :brand support operator will reply here.',
            'short_description' => ':brand support on Telegram.',
            'start' => 'Start a support conversation',
        ],
    ],
];
