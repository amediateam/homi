# Privacy facts

**Status: the Russian texts are approved.** The newest part, the paragraphs on the listings of Telegram channels (WP-107), was approved on 2026-12-27 (section 4, DEC-159); their Uzbek and English versions were not read. On 2026-12-24 the head of OOO HOMITECH approved the Russian texts of the bot and of the landing as they stand in commit `92ab443d`, and on 2026-12-25 one more paragraph, on the fingerprint of an owner's number (section 4, DEC-141, DEC-153); no lawyer reviews them. The Uzbek and English texts are drafts until they are read with the other translations: Uzbek before the launch, English after it (DEC-149). An approval of the wording confirms no fact: what this file calls open, not confirmed or not deployed stays so. This is the one source of facts for two texts, which are changed together in ru, uz and en (WP-70, "Legal texts"):

- the bot's `/privacy`: `privacy.*` of `backend/lang/{ru,uz,en}/bot.php`, put together by `backend/app/Telegram/Rendering/PrivacyText.php`;
- the landing's page: `frontend/packages/i18n/messages/privacy/{ru,uz,en}.json`, shown by `frontend/landing/components/landing/PrivacyPage.tsx`.

No text a user sees carries a draft mark any more. The status of the bot's translations is in `backend/tests/Fixtures/Bot/translation-status.json`, where every `bot.privacy.*` key of uz and en is a `draft`; the landing's files have no such list, so this file is the only place that says it of them.

Each fact below was read in the code on 2026-12-24; no test was run. The rows of section 2 marked **Corrected** were then corrected in the texts, before the approval; they are on `main` since #287 and not deployed yet. "Bot" and "landing" in the tables mean the two texts above.

## 1. Facts

### 1.1 Who and where

| Fact | What the repository holds | State |
|---|---|---|
| The operator of HOMI | OOO HOMITECH, Uzbekistan, Tashkent (the developer's answer of 2026-12-24). Both texts name it: `brand.operator` of `backend/config/brand.php` in the bot, `operator` of the landing files. The legal form is written ООО in ru, MChJ in uz, LLC in en. | Approved with the Russian texts. The name was not compared here with the registration certificate, in any of the three languages |
| The contact, for support and for questions about one's data | One ordinary Telegram account, answered by people within 10 days (the developer's answer of 2026-12-24): `TELEGRAM_SUPPORT_USERNAME`, `NEXT_PUBLIC_SUPPORT_USERNAME`, the same name in both. While it is unset the landing says the contact is unavailable, and the bot's sentences have a gap where the name goes. | `@homisupport` (DEC-142). It is a value of the environment, never of a text: both keys were written on the servers on 2026-12-24, and the texts are not published yet |
| Where the servers are | Outside Uzbekistan (the developer's answer of 2026-12-24). Both texts say so and name no country, provider or address. | Answered |
| The legal basis | Nothing (Q-SEC-021). The texts name none. | Open; no lawyer is asked |

### 1.2 Data of a user

| Data | Where it is kept | How long |
|---|---|---|
| Telegram id, language, three profile flags (Premium, has a username, has a photo), whether the bot can write, first start parameter, last visit, a random analytics id | `users` (`backend/database/migrations/2026_11_26_100040_add_telegram_identity_to_users_table.php`) | While the account exists |
| Settings: language, currency, theme, city, quiet hours, digest hours, card style, service news | `user_settings` | While the account exists |
| Radars, favourites, hidden listings, blocked authors, opened listings with the times and the count of openings, answers to the "found a home?" survey | `radars`, `favorites`, `hidden_listings`, `blocked_authors`, `listing_views`, `found_answers` | While the account exists |
| Votes and reports on listings; a "wrong data" report may name what is wrong (`detail`: one of `price`, `rooms`, `place`, `photos`, `other`; no free text) | `listing_votes` | The detail 180 days, the vote while the account exists |
| Received cards | `radar_deliveries`, `bot_listing_messages` | The chat and message ids 30 days, the row while the account exists |
| The body of a sent digest | `bot_digest_snapshots` | 30 days |
| Where the user came from: the tag of the link, the site's visit number | `user_attributions` | While the account exists |
| The action log: what was pressed and when, no message text | `user_action_log` | 145 to 180 days. A month goes whole, 145 days after it ended, so its oldest row never passes 180 days: 31 days of the month, 145, one day until the next run, and three failed runs still fit (`backend/config/partitions.php`). It is the only partitioned table, and no code of HOMI reads it back. The copy in PostHog (1.6) follows PostHog's own period, which this repository does not set |
| Bot updates | `telegram_updates`: encrypted; the text is removed after processing; an update that failed keeps its text, encrypted | 14 days |
| The keyed hash of a number confirmed with `/owner`, and the date | `owner_verifications` | Until «Убрать номер» or the erasure |
| The place in the owner waiting list | `owner_waitlist` | While the account exists |
| Sign-in tokens (hashes) | `personal_access_tokens` | 24 hours (`backend/config/access.php`), pruned a day later |

The periods are those of `backend/config/retention.php`. All these tables are in the erasure registry `backend/config/erasure.php`.

### 1.3 Not kept

| Data | Fact | Source |
|---|---|---|
| Name, username, e-mail, phone of a user | Not written, but for the owner cabinet (1.4). The starter kit's columns `users.name`, `email`, `password` exist, are nullable and stay empty for a Telegram user. | the migration above; `backend/tests/Feature/Bot/PrivacyPromisesTest.php:49,65` |
| Text and voice of a search | Not kept once processed. A failed update is the exception (1.2). | `backend/tests/Feature/Bot/UserQueryNoTraceTest.php:65` |
| Location | "Detect my city" and "Where am I" stay on the device. A location sent to the bot is removed before the update is stored. The point of an owner listing is kept (1.4). | `PrivacyPromisesTest.php:165` |

### 1.4 Owner cabinet, off until DEC-81's gates (`OWNER_CABINET_ENABLED`)

| Fact | Source |
|---|---|
| The owner's number is kept in plain text with his listing, to show it to him and to the people he opens it to (DEC-72). | `owner_listings.phone` |
| The listing keeps its **true point** and a shifted "shown point". Only the shown point leaves in public answers. | `owner_listings.location`, `shown_location`; `backend/tests/Feature/Listings/Native/ShownPointLeakTest.php:126` |
| The public site can show the first photo, price, room count, area, floor, district, landmark and shifted map point of an owner listing in the feed (DEC-157). The phone number, description, true point and owner's name are withheld. A listing taken down leaves the site within an hour, and search engines may keep a copy longer. | `backend/app/Services/Sources/Native/NativeLandingSource.php`, WP-101 N7 |
| 90 days after a listing left the feed for good, the number, texts, points and photos are erased. Price, city, district, rooms and area stay. | `backend/config/retention.php` (`owner_listings`), command `owner:purge` |
| A draft or refused listing is deleted after 180 days without a change. | the same |
| A request keeps the seeker's Telegram first name, message and move-in date. All three are erased 90 days after it closed or was answered. A request nobody closes or answers expires after 48 hours by default. | `backend/config/retention.php` (`contact_requests`), `REQUEST_EXPIRE_HOURS` |
| The bot's copies of a request in the owner's chat are edited, not deleted. A chat that blocked the bot cannot be edited and keeps the text. | `docs/infrastructure/telegram-webhook.md` |
| A keyed hash of a number the operators refused is kept three years after its last hit, else after the refusal. It has no link to an account, so an erasure leaves it. | `backend/config/retention.php` (`owner_phone_denials`) |
| The relay of a request to another service (DEC-71) is **not built**: WP-87 waits for that service's operator. The texts do not mention it; the sentence comes back together with WP-87. | `docs/migration/wave-1/README.md` |
| The consent line at the phone step says HOMI keeps the number and shows it only the way the owner chooses. | `own.phoneKept` of `frontend/packages/i18n/messages/homi/{ru,uz,en}.json`; the Russian line is accepted and needs no further approval (DEC-87, DEC-141, DEC-149) |

### 1.5 Support bot (WP-59), off until its token, secret and URL are set

**It stays off at launch** (the developer's answer of 2026-12-24); support is the ordinary account of 1.1, and no text a user can see mentions the bot. The rows below, the kept block included, become true, and are told, only when it is switched on: `privacy.support_bot` in the bot, the drafts under section 2 on the landing.

| Fact | Source |
|---|---|
| A person writes to a separate support bot. It copies the message to the private Telegram chats of up to 10 operators and brings the answer back. | `backend/app/Telegram/Support/`, `docs/infrastructure/telegram-webhook.md` "Support bot" |
| HOMI does not store the content. It keeps the thread: Telegram chat id, link to the account, language, listing number, status, times. | `support_threads`, `support_relays`; `backend/tests/Feature/Support/SupportPrivacyTest.php:182` |
| Copies stay in the operators' Telegram chats after an erasure. An operator deletes them by hand, "best effort". | `docs/infrastructure/telegram-webhook.md` "Operations" |
| A closed thread goes after 30 days without messages, an open one after 180, a blocked one after 12 months; pointers to copies after 90 days. | `backend/config/retention.php` |
| After an erasure a **blocked** person's row stays with the Telegram chat id in clear text, the status and the block time. It goes 12 months after the latest of the block, the last message before the erasure and any message the person sends to support after it: each new message starts the 12 months again. | `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php`, `intakeThread()` of `backend/app/Telegram/Support/SupportUserFlow.php`, `telegram:support-prune` |
| A copy of a person's data is put together by hand on request, with the support bot or without it; no command does it. | `docs/infrastructure/telegram-webhook.md` "A copy of a person's data" |

### 1.6 Who else receives data

| Receiver | What it gets | When |
|---|---|---|
| Telegram | Everything the bots send and receive | Always |
| The language-model provider | The search text with phones, handles, links and e-mails masked. The team may change the provider (DEC-55); `BRAND_LLM_VENDOR` changes in the same step. | `llm:feature query-parsing on` and a configured provider |
| The speech-to-text provider | The voice as recorded, **not masked** | `llm:feature voice-queries on` and a configured provider |
| PostHog, HOMI's own project | The action log under a random id; taps and screens of the Mini App. Session recording is built but **off** (`client.replay` in `backend/config/analytics.php`, no env key); the texts do not mention it, and it goes on only together with a sentence on it. The region is the EU (DEC-148); the bot reads it from `POSTHOG_HOST`, blank in `backend/.env.example`, so the servers have to set it. | Once the keys and `ANALYTICS_FORWARD_TO_POSTHOG` (server) or `NEXT_PUBLIC_POSTHOG_KEY` (apps) are set |
| The listing service (DEC-42) | HOMI's reads. It supplies the listings, phones and photos of public channels. | While a method runs on `legacy`; no server's default since WP-111 |
| The collector of the channels (WP-102) | Nothing but the result of each push: ids, versions and field errors. It sends the listings to HOMI (1.10) | While a collector has a token |
| Meta | 1.7 | `META_ADS_ENABLED` |
| The operators' Telegram accounts | Messages to support; notices about held owner listings | WP-59, WP-89 |

HOMI keeps a row per language-model call for 180 days: date, task, provider, model, tokens, cost, outcome and an HMAC of the masked input under `APP_KEY`. The row has no text and no link to a user (`llm_calls`, `backend/app/Services/Parsing/LlmGateway.php`).

### 1.7 Meta ads (WP-63), off by default

| Fact | Source |
|---|---|
| The ad link `/go/<code>` answers with a redirect to the bot: no page, no cookie. | `backend/app/Http/Controllers/Pages/AdGoController.php` |
| A valid click keeps `fbclid`, the IP address, the browser string, the campaign code and the time. When the person starts the bot from the link within 1 day of the click, the row is **linked to the account**; a later start links nothing. | `ad_clicks` (`user_id`), `AdAttribution::botStarted()`, `meta_ads.link_days` of `backend/config/meta_ads.php`: in the code, not deployed yet |
| The row is deleted after 7 days by an hourly job, whatever the switch says; a row linked to the account also at once on erasure. | `backend/config/retention.php`, `backend/routes/console.php` |
| Meta gets two events, the first start (`CompleteRegistration`) and the first radar (`Lead`): event name, time, a technical event id, and `fbclid` with the click time, IP address and browser string. No Telegram id, name, phone or search. | `backend/app/Services/Ads/MetaConversions.php` |
| The site has no ad counter. | `frontend/landing/lib/security-headers.ts` allows no Meta host |

### 1.8 The site

| Fact | Source |
|---|---|
| No cookies. | `localeCookie: false` in `frontend/landing/i18n/routing.ts` |
| The browser keeps the chosen language (`localStorage`) and a random visit number, which travels into the bot by its search buttons. | `frontend/landing/lib/analytics/visit.ts` |
| PostHog runs without cookies, with memory storage and recording disabled. | `frontend/landing/lib/analytics/posthog.ts` |
| «×11» and «40%» in the owners' block are another product's measurements (DEC-124). | `frontend/packages/i18n/messages/{landing,homi-landing}/ru.json` |

### 1.9 Deletion, backups, logs

| Fact | Source |
|---|---|
| «Удалить мои данные» erases the database rows in one transaction, at once; a second pass runs a minute later. | `backend/config/erasure.php`, `ErasureService` |
| What stays: the keyed hash of the Telegram id, the block marks, time, source, status, PostHog ids until PostHog confirms, and, for 30 days, how many owners marked the erased **seeker** as a realtor. A support block also stays once the support bot is on (1.5). | `erasure_requests` (`seeker_marks`), `backend/app/Services/Requests/SeekerMarks.php` |
| Two limits of an erased **seeker** stay beside the ledger, under the same keyed hash of the Telegram id (HMAC, not encryption), with the owner's id and the count in plain columns: which owners blocked him, 30 days from the erasure (`erasure.seeker_block_days`), and how many requests he sent that day, until the end of that day in Tashkent. A row past its end no longer counts; `privacy:purge-operational` deletes it at the next 04:30. An owner's own erasure deletes his rows earlier. | `erased_seeker_limits`, `App\Services\Requests\ErasedSeekerLimits`: in the code, not deployed yet |
| When other users marked an **owner's** number as a realtor's or blocked him as an author, the keyed fingerprint of his number (HMAC) stays after his erasure: with their `agent` votes and blocks while their accounts exist (a report for another reason stores no fingerprint since 2026-12-25, `VoteService::report()`), and with the mark and its decision record up to three years. It is not tied to his account, and a mark cannot be cleared by erasing the data. | `listing_votes`, `blocked_authors`, `radar_hide_rules`, `author_marks`, `vote_decisions`; `backend/config/retention.php` (1095 days) |
| A bot notice that carries erased data keeps its chat id and message id until the bot has edited it, 30 days at most. The chat may be the erased person's or the other party's. | `bot_notices` (status `erasing`), `backend/app/Console/Commands/Notices/SweepErasingNotices.php` |
| The database backup is kept 14 days, and its older version 7 more: **up to 21 days**. | `docs/infrastructure/backup-recovery.md` "Where and how long" |
| The backups are **not encrypted** (the first developer's decision of 2026-11-13). | the same file |
| A deleted media file can be restored for 30 days. | `docs/infrastructure/cdn.md` "Versioning" |
| The public copies of an owner's photos stay in the edge cache up to an hour. Files under `/originals/` and `/derived/` stay up to 30 days; the owner cabinet publishes nothing there. | `infra/production/minio-host/nginx/cdn.homi.conf:50,95`; `backend/app/Services/Owner/PublicPhotoWriter.php` |
| nginx writes an access log with the IP address, the browser string and the request line on every host; `/go/` and `/call/` are the exceptions of the next row. **The texts say these logs are kept 14 days. That depends on the servers.** On the web host the logrotate file (13 files and today's, `maxage 14`) is installed since 2026-12-24; no old file was seen to go yet. The vhosts in `infra/`, not installed, log the path without the query, so without `fbclid`. **Not confirmed for the CDN:** its logs follow that host's own `/etc/logrotate.d/nginx-vhosts.conf`, which is not in the repository. | `infra/production/nginx/*.conf`, `infra/production/logrotate/homi-nginx`, `docs/infrastructure/cdn.md` |
| `/go/` (an ad click) and `/call/` (a call token) get no line in any nginx log: `access_log off;` and `error_log /dev/null crit;` in both locations, on production and staging. So the ads paragraph's 7 days for the IP address and the browser type of a click hold beside the 14 days of the other logs. **True once the vhosts of `main` (#298) are installed**, which comes before the ads are switched on. | `infra/production/nginx/{homi,api.homi}.conf`, `infra/staging/nginx/{staging.homi,api.staging.homi}.conf` |

### 1.10 Listings of Telegram channels (WP-102 to WP-110)

Read in the code on 2026-12-27. The people in these listings never signed up with HOMI.

| Fact | Source |
|---|---|
| Stored of a post: the text and the phone (encrypted), and in clear text the author's Telegram username, the price, the place (city, district, landmark, point), the photos' addresses, the channel and the link to the post. | `channel_listings`, `channel_listing_photos`, `source_channels`; the casts of `ChannelListing` |
| HOMI keeps its own copies of the photos, public at an address that cannot be guessed, without metadata. | `ChannelPhotoWriter` (WP-104 P1, P3) |
| Every accepted push is also kept whole, encrypted, for 90 days from its receipt, with every phone in it. That includes posts HOMI does not show. | `intake_events` in `backend/config/retention.php` |
| The phone is answered only by `POST /listings/{number}/contact` and «Показать номер» in the bot. Without a phone, the card links to the author's username at once, without a tap. | `ChannelListingSource::contact()`, `ChannelListingPresenter` |
| Numbers in the text and the landmark are masked. A number that the collector did not name and that is written in an unusual form (KI-80), and a number drawn on a photo, stay readable. | WP-105 R5, "Left open" |
| The site can show a photo, the price, rooms, area, floor, district, landmark and the point **as the post gave it**, not shifted, for flats in Tashkent. No phone, text, channel or link to the post. | WP-110 L5, `ChannelLanding` |
| A listing leaves the feed when the collector says so (post deleted, let, sold), or after 60 days without an accepted event. HOMI does not look at Telegram itself. | `ChannelListingWriter::withdraw()`, `intake:expire`, `intake.expire_after_days` |
| 90 days later the text, phone, username, landmark, point, author key, link and photo rows are erased. The price with its history, city, district, rooms, area, floor and the channel stay. | `intake:purge`, `channel_listings` in `retention.php` |
| The photo files go with the next daily `photos:sweep` that finds them older than a day, so within two days. A file that another listing uses stays. The storage and cache periods of 1.9 follow. | `SweepPhotos` |
| `intake:remove-phone` erases every listing whose author has the number and every stored event that names it, and refuses later posts that name it as a contact. A keyed hash of the number stays three years after the last such post, else after the request. The price and the other rest of the row above stay. | `RemovePhone`, `ChannelPrivacy`, `channel_phone_denials` |
| A listing without a phone has no such command: `delivery:withdraw` hides it from the feed, the map, the card and the site (the number of results still counts it). Its text and photos stay stored until the ordinary periods end. | `RemovePhone::namedKey()` |
| `intake:channel --opt-out` erases the listings and events of a channel and stores only a marker for its new posts. The channel's id, name and title stay. | `ManageChannel` |
| «Удалить мои данные» does not touch these listings: nothing links them to an account. The marks other users gave the number stay as in 1.9. | `backend/config/erasure.php` |
| **Open fault, found on 2026-12-27:** a removal does not take the sent cards down as WP-109 K2 says. `EditCardWithdrawn` leaves without an edit, because the removal sets no takedown mark. `delivery:recheck-delivered` then edits cards of the last 14 days as "withdrawn"; photos and phone replies in the chats stay. The support procedure runs `delivery:withdraw` first, which edits them all. | `EditCardWithdrawn::handle()`, `ChannelListingWriter::withdrawAndPurge()`; [rollback 3.15](../launch/rollback.md#315-an-author-or-a-channel-wants-to-leave) |

**The periods need a scheduler.** Every period above is applied by a command of `backend/routes/console.php`. The timers `homi-schedule` and `homi-staging-schedule` that start it are installed on the servers and not enabled (blocker 2 of `docs/launch/checklist.md`); only Telescope has its own timer. Until they run, HOMI keeps none of these periods, the 7 days of `ad_clicks` and the 180 days of the action log included. The 14 days of the web server's logs depend on the servers too, on logrotate (the table above).

## 2. Where the texts, the code and the specification differ

| # | Subject | Bot | Landing | Code or documents | Specification (WP-70) |
|---|---|---|---|---|---|
| 1 | Support | "An ordinary Telegram conversation; the bot neither reads nor processes it" | "We have no separate support bot" (`team`) | A support bot is built and relays every message to the operators' accounts (1.5). `PrivacyPromisesTest.php:210` pins the old wording, so the test changes with the text. | WP-59 asks WP-70 to name Telegram and the operators' accounts as processors. **Corrected in the bot:** `privacy.support` while the support bot is not configured, `privacy.support_bot` once it is. At launch the support bot is off (1.5): both default texts now speak only of the ordinary account, the 10 days and an owner who disagrees with a decision on the listing, and the landing's sentence on a separate support bot is gone. The landing's replacement for the day the bot is switched on is under this table. |
| 2 | What stays after a deletion | Only the record with the keyed fingerprint | The same (`record`) | A person blocked in support also keeps the Telegram id in clear text, for up to 12 months | Asks for this sentence; neither text had it. **Corrected:** the sentence stands in the bot's `privacy.support_bot` and in the landing's drafts under this table, so it is shown only once the support bot is on. Before that no such row can exist. |
| 3 | Backups | "About three weeks" | "Up to 21 days" | 14 + 7 days | The retention rows say 14 days, the owner-cabinet row says 21. The texts are right. |
| 4 | Backup encryption | Not mentioned | Not mentioned | Not encrypted, by decision | Asks for encrypted backups |
| 5 | Session recording | "A recording of how you scroll and tap" goes to PostHog | The same (`botAnalytics`) | Built, switched off. The texts say more than happens. | **Corrected:** the sentence is gone from both texts, and "recordings" from the sentence on PostHog's deletion. |
| 6 | Action log | "Kept for 180 days" | The same | Up to about 7 months, because a month is dropped whole | 180 days. **Corrected in the code:** no row outlives 180 days (1.2). Both texts say "up to 180 days". |
| 7 | Relay to another service | "A request … is passed to its operator" | The same (`relay`) | Not built (WP-87) | Lists it as a fact. **Corrected:** the sentence is gone from both texts until WP-87 is built. |
| 8 | Ad click | 7 days, then deleted | The same | The row also names the account once the bot is started; neither text says so. The copy in the backups lives up to 21 days more. | Lists only `fbclid`, IP and browser. **Corrected:** the link is made only within 1 day of the click (it was 7), and both texts say so. They also say that the backups hold it up to 21 days more. |
| 9 | "Delete the ad data at once" | The `/privacy` button | `/privacy` | Works only for a click linked to an account. A click that is not linked (the bot never started, or started later than 1 day after the click) waits the 7 days. | **Corrected:** both texts limit the deletion at once to a record linked to the account and say that the others wait the 7 days. |
| 10 | Listings of the other service (**replaced by row 24** since WP-103) | "Does not store" them | The same | No table keeps their text, phone or photos, but: a card is cached 60 s, a translation 24 hours (`backend/config/legacy.php`), a sent digest's body 30 days, and `listing_refs` keeps the channel, post number and a keyed author hash until 90 days after the listing is gone | — |
| 11 | True point of an owner listing | Not mentioned; the location paragraph says coordinates are not stored | "The point you choose for a listing is part of that listing" | Kept, with a shifted public one | Asks for it. **Corrected:** both texts keep "not stored" for the present position only, say that the point of an own listing is kept and that others see a shifted one, and name the point among what is erased after 90 days. |
| 12 | Who sees the owner's number | "The people you open it to" | Names both modes and who sees it in each | As the landing says | **Corrected in the bot:** both modes and who gets the number in each. The landing was right. |
| 13 | The language-model log | Date, model, size, cost | Also the keyed fingerprint of the input | As the landing says | **Corrected in the bot:** the fingerprint of the input is named. The landing was right. |
| 14 | Record of a deletion, by language | **en** names the time, the way and PostHog's ids; **ru** says "service data of the deletion"; **uz** says "service data", and leaves out "no contacts" | All three name them | The longest version is right | One text in three languages. **Corrected:** ru and uz of the bot now say what en says. All three also name the 30 days of the owners' marks and of a message that could not be edited; the landing gained the second. |
| 15 | The provider's name | Text and voice may name two providers | Two names, `NEXT_PUBLIC_LLM_VENDOR` and `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`, fixed at build time | The bot reads the running configuration, the landing does not: a change of provider needs a rebuild of the landing | "Changed in the same step (`BRAND_LLM_VENDOR`)" misses the landing's two keys |
| 16 | IP addresses in server logs | Not mentioned, but for the ad click | Not mentioned | Every host logs them (1.9) | **Corrected:** both texts name the logs and 14 days. **Depends on the servers** (1.9). |
| 17 | Detail of a report | Not mentioned | Not mentioned | Kept 180 days (`listing_votes.detail`) | **Corrected:** both texts name the detail and the 180 days. The row was wrong: it is a choice of five, not a free text. |
| 18 | The "found a home?" answers, the owner waiting list, the refused-number hash | Not mentioned | A waiting list is mentioned (`safety`) | Kept (1.2, 1.4) | **Corrected:** the bot names all three; the landing gained the answers and the hash. |
| 19 | Telescope | Not mentioned | Not mentioned | Both servers recorded everything until 2026-12-24, kept 24 hours (`docs/infrastructure/deployment.md` "Dashboards"). Step B2 there then wrote `TELESCOPE_RECORD_ALL=false` on both and `TELESCOPE_ENABLED=false` on production; neither was read back and the effect was not checked. | Off on production |
| 20 | An owner's block and the day's requests after an erasure | Not mentioned | Not mentioned | Kept under the keyed hash: the block 30 days, the count until the end of the day (1.9) | **Added to both texts** with both periods, as a fingerprint made with a secret key; an earlier draft called it encrypted. The code that keeps both is in the repository. |
| 21 | A copy of one's data | Not mentioned | Not mentioned | No command; by hand (1.5) | **Added to both texts:** on request, through support, by hand; an answer within 10 days. |
| 22 | The operator and the place of the servers | Not mentioned | Not mentioned | 1.1 | The operator's name and the hosting statement. **Added to both texts.** |
| 23 | The fingerprint of an owner's number with other users' marks after his erasure | Not mentioned | Not mentioned | Kept (1.9) | **Added to both texts** as a paragraph of its own after the one on the owner cabinet, with a new approval (section 4, DEC-153). The code stored the fingerprint with every report, the approved words name the realtor marks and the blocks: the code was changed, since only an `agent` vote counts per author. In Uzbek the bot's text takes three messages instead of two while two language-model providers and the ads are on together. |
| 24 | Listings of Telegram channels | "Does not store" the listings, phones and photos; passes a request on to the service | The same (`listings`, `withdraw`) | Stored since WP-103; HOMI removes them itself since WP-105 (1.10) | **Corrected in both texts** (WP-107; the Russian one approved on 2026-12-27, DEC-159; uz and en wait for a reading): what is stored, who sees the phone, the periods, the way out for an author and a channel. The bot sends the policy in two messages, as before, and in three while the ads or the support bot are on. |

The columns "Bot" and "Landing" show the texts as they were on 2026-12-24, before the corrections. `PrivacyPromisesTest.php` keeps one `todo`: the PostHog hosts are in the EU, which needs the values of the servers.

### Row 1: the landing's sentence, publish together with the support bot

The landing is prerendered and has no switch for the support bot. While the bot is off, `team` speaks of the ordinary account. When the bot is switched on, these texts replace `team` in `frontend/packages/i18n/messages/privacy/{ru,uz,en}.json`, in the same step. They are drafts: the approval of 2026-12-24 covers `team`, not these.

- **ru:** По любым вопросам, в том числе о ваших данных, пишите в поддержку: команда {brand} отвечает через отдельного бота в Telegram в течение 10 дней. Туда же пишите, если не согласны с тем, что ваше объявление сняли, держат на проверке или не приняли. Telegram доставляет ваше сообщение, бот поддержки пересылает его операторам в их собственные аккаунты Telegram, а ответ приходит вам в тот же чат. Текст и файлы мы у себя не храним, они остаются в чатах Telegram. Храним само обращение: ваш Telegram ID, связь с аккаунтом {brand}, язык, номер объявления, статус и время. Закрытое обращение стираем через 30 дней после последнего сообщения, открытое — через 180 дней, заблокированное — через 12 месяцев, а номера пересланных сообщений — через 90 дней. Если вас заблокировали в поддержке, ваш Telegram ID храним ещё до 12 месяцев после удаления ваших данных или вашего последнего сообщения туда.
- **uz:** Har qanday savol, jumladan maʼlumotlaringiz haqidagi savollar boʻyicha qoʻllab-quvvatlashga yozing: {brand} jamoasi Telegramdagi alohida bot orqali 10 kun ichida javob beradi. Eʼloningiz olib tashlangani, tekshiruvda turgani yoki qabul qilinmaganiga rozi boʻlmasangiz ham shu yerga yozing. Xabaringizni Telegram yetkazadi, yordam boti uni operatorlarning oʻz Telegram akkauntlariga uzatadi, javob sizga shu chatning oʻzida keladi. Matn va fayllarni oʻzimizda saqlamaymiz, ular Telegram chatlarida qoladi. Murojaatning oʻzini saqlaymiz: Telegram ID, {brand} akkauntingiz bilan bogʻliqlik, til, eʼlon raqami, holat va vaqt. Yopilgan murojaatni oxirgi xabardan 30 kun, ochiq murojaatni 180 kun, bloklanganini 12 oy oʻtib, uzatilgan xabarlar raqamlarini esa 90 kun oʻtib oʻchiramiz. Qoʻllab-quvvatlashda bloklangan boʻlsangiz, Telegram ID raqamingizni maʼlumotlaringiz oʻchirilganidan yoki u yerga oxirgi xabaringizdan keyin yana 12 oygacha saqlaymiz.
- **en:** For any question, including questions about your data, write to support: the {brand} team answers through a separate Telegram bot within 10 days. Write there too if you disagree that your listing was taken down, is held for review or was not accepted. Telegram delivers your message, the support bot passes it to the operators’ own Telegram accounts, and the answer comes to you in the same chat. We do not store the text and files ourselves; they stay in the Telegram chats. We store the thread: your Telegram ID, the link to your {brand} account, the language, listing number, status and times. We erase a closed thread 30 days after the last message, an open one after 180 days, a blocked one after 12 months, and the numbers of the passed messages after 90 days. If support blocked you, we keep your Telegram ID for up to 12 months more after your data is deleted or your last message there.

## 3. Open questions

### For the product owner

1. Answered on 2026-12-24 (DEC-140): OOO HOMITECH, Uzbekistan, Tashkent; the servers are outside Uzbekistan. Still to compare: the name with the registration certificate.
2. Answered on 2026-12-24 (DEC-141, DEC-142): an ordinary Telegram account, `@homisupport`, within 10 days. Still open: how a person who asks for a copy of the data is matched to an account there, since HOMI stores no username (`docs/infrastructure/telegram-webhook.md`, "A copy of a person's data").
3. When is the support bot switched on? Not at launch (2026-12-24). The bot's text changes by itself; the landing's sentence of row 1 is published in the same step.
4. Answered on 2026-12-24 (DEC-145): the backups stay unencrypted.
5. May «×11» and «40%» stay on HOMI's page?
6. Answered on 2026-12-24 (a decision of the lead): the first radar is sent as `Lead`, not `Subscribe` (on `main` since #286). The texts name no event of Meta.
7. Answered on 2026-12-24 (DEC-148): the EU region, one project for staging and one for production. How long PostHog keeps the events is its own period (1.2). The bot promises the EU only when the host is an EU one, and the 180 days are HOMI's own log only.

### Legal questions without an answer

They were meant for a lawyer. On 2026-12-24 the developer decided that the head of the company approves the text and no lawyer does, so all but question 3 stay open risks: the approval of the texts answers none of them.

1. The legal basis for processing users' data, and for storing and showing phones and photos of people who posted in Telegram channels and never signed up with HOMI (Q-SEC-021). The servers are outside the country, so this data leaves it.
2. May personal data leave the country for PostHog, the language-model provider and Meta, and what must the user agree to first?
3. Is a line under a button enough consent for an owner's number in plain text (`own.phoneKept`, DEC-87)? Closed on 2026-12-24: the line is accepted as it is and needs no further approval (DEC-141, DEC-149).
4. May an IP address, a browser string and `fbclid` be kept and sent to Meta without an earlier consent?
5. May the text say "deleted after 7 days" while a backup holds the row up to 21 days more?
6. May a support block keep a Telegram id in clear text for 12 months after an erasure?
7. The texts name the server logs with IP addresses and 14 days, but not the browser string the same lines hold. Is that enough?
8. Answered by the code since WP-105: HOMI removes a channel's listing itself (1.10). Open: how support makes sure that the one who asks is the author or runs the channel.

## 4. Signature

| Role | Date | What was approved | Words |
|---|---|---|---|
| Head of OOO HOMITECH | 2026-12-24 | The Russian texts of the bot and of the landing as they stand in commit `92ab443d`, the 10 days for an answer included. The document read held the conditional paragraphs of both texts too (language model, voice, analytics, ads) and the bot's paragraph for a support bot | «Да, утверждаю, 10 дней подходит» |
| Head of OOO HOMITECH | 2026-12-25 | One more paragraph in both Russian texts, asked with its full wording and three options: «Если вы размещали объявление и другие пользователи отметили ваш номер как номер риелтора или заблокировали вас как автора, после удаления ваших данных у нас остаётся отпечаток номера с секретным ключом: рядом с их отметками, пока существуют их аккаунты, а у самой пометки «риелтор» — до трёх лет. С вашим аккаунтом он не связан». It is `privacy.text` (after the owner cabinet) in the bot and `numberMarks` on the landing | «1» (the option «Да, добавить этот текст») |
| Head of OOO HOMITECH | 2026-12-26 | Landing (`siteListing`): «Объявление, которое показывается в ленте, видно и на открытом сайте: фото, цена, комнаты, площадь, этаж, район, ориентир и сдвинутая точка на карте. Номера телефона и описания там нет. Снятое объявление уходит с сайта в течение часа, но поисковые системы могут хранить копию страницы дольше.»<br>Publish step (`own.siteNote`): «После публикации квартиру увидят и на открытом сайте HOMI: фото, цену, район и ориентир. Номера телефона там нет.»<br>The Russian and Uzbek texts were read; the English ones follow them. | «тексты ок» |
| Head of OOO HOMITECH | 2026-12-26 | Bot (`privacy.text`), the landing's sentence without the words about the shifted point, which the sentence before it already has; the Uzbek one is shortened the same way: «Объявление, которое показывается в ленте, видно и на открытом сайте: фото, цена, комнаты, площадь, этаж, район и ориентир. Номера телефона и описания там нет. Снятое объявление уходит с сайта в течение часа, но поисковые системы могут хранить копию страницы дольше.» | «текст ок» |
| Head of OOO HOMITECH | 2026-12-27 | The Russian paragraphs on the listings of Telegram channels, in the bot (two paragraphs of `privacy.text`) and on the landing (`listings`, `listingsKept`, `withdraw`, `withdrawn`), as [WP-107](../migration/wave-1/WP-107-privacy-channels.md) shows them | Approved with two edits, on the site's fields and on what stays for statistics (DEC-159) |
| Head of OOO HOMITECH | **open** | The Uzbek and English versions of the same paragraphs. Nobody has read them: Uzbek before the launch, English after it (DEC-149) | |

The records are DEC-141 in `docs/migration/decisions/2026-12-24-developer-answers.md` and DEC-153 in `docs/migration/decisions/2026-12-25-developer-answers.md`, and DEC-159 in `docs/migration/decisions/2026-12-27-privacy-channels.md`. No lawyer's signature is planned.

**A new approval is needed** for a change of what a Russian text says, in the bot or on the landing, and gets a row of its own above. In particular:

- the operator, the place of the servers, the support contact's kind or the 10 days;
- what is kept, for how long, what stays after a deletion, and who else receives data;
- the landing's `team` for the day the support bot is switched on (the drafts under section 2);
- the sentence on the relay of a request to another service (WP-87) and one on session recording, neither of which is in the texts today.

**None is needed** for a translation that comes to say what the Russian text says, a typo, or a value the texts take from the configuration: the support username, the addresses, the provider's name, and which of the approved sentences a switch shows. The day of `updated` in `PrivacyPage.tsx` moves with every change of the landing's text.
