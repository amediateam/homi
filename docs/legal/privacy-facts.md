# Privacy facts (draft)

**Status: draft of 2026-12-24, not signed.** The product owner signs this file; until then no text may cite it as approved. It is the one source of facts for two texts, which are changed together in ru, uz and en (WP-70, "Legal texts"):

- the bot's `/privacy`: `privacy.*` of `backend/lang/{ru,uz,en}/bot.php`, put together by `backend/app/Telegram/Rendering/PrivacyText.php`;
- the landing's page: `frontend/packages/i18n/messages/privacy/{ru,uz,en}.json`, shown by `frontend/landing/components/landing/PrivacyPage.tsx`.

Both texts are marked "pending legal review". This file did not change them. Each fact below was read in the code on 2026-12-24; no test was run. "Bot" and "landing" in the tables mean the two texts above.

## 1. Facts

### 1.1 Who and where

| Fact | What the repository holds | State |
|---|---|---|
| The operator of HOMI (legal person, address) | Nothing. Neither text names one. | Product owner (DEC-13) |
| The contact for privacy questions | The support account: `TELEGRAM_SUPPORT_USERNAME`, `NEXT_PUBLIC_SUPPORT_USERNAME`. Without it the landing says the contact is unavailable. | Product owner confirms |
| Where the servers are | The addresses are in `docs/infrastructure/environments.md` and `docs/infrastructure/deployment.md`; the country is not written there. Neither text names it. | Product owner |
| The legal basis | Nothing (Q-SEC-021). | Lawyer |

### 1.2 Data of a user

| Data | Where it is kept | How long |
|---|---|---|
| Telegram id, language, three profile flags (Premium, has a username, has a photo), whether the bot can write, first start parameter, last visit, a random analytics id | `users` (`backend/database/migrations/2026_11_26_100040_add_telegram_identity_to_users_table.php`) | While the account exists |
| Settings: language, currency, theme, city, quiet hours, digest hours, card style, service news | `user_settings` | While the account exists |
| Radars, favourites, hidden listings, blocked authors, opened listings with the times and the count of openings, answers to the "found a home?" survey | `radars`, `favorites`, `hidden_listings`, `blocked_authors`, `listing_views`, `found_answers` | While the account exists |
| Votes and reports on listings, with an optional free text (`detail`) | `listing_votes` | The text 180 days, the vote while the account exists |
| Received cards | `radar_deliveries`, `bot_listing_messages` | The chat and message ids 30 days, the row while the account exists |
| The body of a sent digest | `bot_digest_snapshots` | 30 days |
| Where the user came from: the tag of the link, the site's visit number | `user_attributions` | While the account exists |
| The action log: what was pressed and when, no message text | `user_action_log` | 180 days, then the whole month goes at once: a row can live about 7 months (`backend/config/partitions.php`) |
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
| 90 days after a listing left the feed for good, the number, texts, points and photos are erased. Price, city, district, rooms and area stay. | `backend/config/retention.php` (`owner_listings`), command `owner:purge` |
| A draft or refused listing is deleted after 180 days without a change. | the same |
| A request keeps the seeker's Telegram first name, message and move-in date. All three are erased 90 days after it closed or was answered. A request nobody closes or answers expires after 48 hours by default. | `backend/config/retention.php` (`contact_requests`), `REQUEST_EXPIRE_HOURS` |
| The bot's copies of a request in the owner's chat are edited, not deleted. A chat that blocked the bot cannot be edited and keeps the text. | `docs/infrastructure/telegram-webhook.md` |
| A keyed hash of a number the operators refused is kept three years after its last hit. | `backend/config/retention.php` (`owner_phone_denials`) |
| The relay of a request to another service (DEC-71) is **not built**: WP-87 waits for that service's operator. | `docs/migration/wave-1/README.md` |
| The consent line at the phone step says HOMI keeps the number and shows it only the way the owner chooses. | `own.phoneKept` of `frontend/packages/i18n/messages/homi/{ru,uz,en}.json`; the lawyer approves it (DEC-87) |

### 1.5 Support bot (WP-59), off until its token, secret and URL are set

| Fact | Source |
|---|---|
| A person writes to a separate support bot. It copies the message to the private Telegram chats of up to 10 operators and brings the answer back. | `backend/app/Telegram/Support/`, `docs/infrastructure/telegram-webhook.md` "Support bot" |
| HOMI does not store the content. It keeps the thread: Telegram chat id, link to the account, language, listing number, status, times. | `support_threads`, `support_relays`; `backend/tests/Feature/Support/SupportPrivacyTest.php:154` |
| Copies stay in the operators' Telegram chats after an erasure. An operator deletes them by hand, "best effort". | `docs/infrastructure/telegram-webhook.md` "Operations" |
| A closed thread goes after 30 days without messages, an open one after 180, a blocked one after 12 months; pointers to copies after 90 days. | `backend/config/retention.php` |
| After an erasure a **blocked** person's row stays with the Telegram chat id in clear text, the status and the block time. | `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php` |

### 1.6 Who else receives data

| Receiver | What it gets | When |
|---|---|---|
| Telegram | Everything the bots send and receive | Always |
| The language-model provider | The search text with phones, handles, links and e-mails masked. The team may change the provider (DEC-55); `BRAND_LLM_VENDOR` changes in the same step. | `llm:feature query-parsing on` and a configured provider |
| The speech-to-text provider | The voice as recorded, **not masked** | `llm:feature voice-queries on` and a configured provider |
| PostHog, HOMI's own project | The action log under a random id; taps and screens of the Mini App. Session recording is built but **off** (`client.replay` in `backend/config/analytics.php`). The region follows `POSTHOG_HOST`. | Once the keys and `ANALYTICS_FORWARD_TO_POSTHOG` (server) or `NEXT_PUBLIC_POSTHOG_KEY` (apps) are set |
| The listing service (DEC-42) | HOMI's reads. It supplies the listings, phones and photos of public channels. | While a method runs on `legacy` |
| Meta | 1.7 | `META_ADS_ENABLED` |
| The operators' Telegram accounts | Messages to support; notices about held owner listings | WP-59, WP-89 |

HOMI keeps a row per language-model call for 180 days: date, task, provider, model, tokens, cost, outcome and an HMAC of the masked input under `APP_KEY`. The row has no text and no link to a user (`llm_calls`, `backend/app/Services/Parsing/LlmGateway.php`).

### 1.7 Meta ads (WP-63), off by default

| Fact | Source |
|---|---|
| The ad link `/go/<code>` answers with a redirect to the bot: no page, no cookie. | `backend/app/Http/Controllers/Pages/AdGoController.php` |
| A valid click keeps `fbclid`, the IP address, the browser string, the campaign code and the time. When the person starts the bot, the row is **linked to the account**. | `ad_clicks` (`user_id`) |
| The row is deleted after 7 days by an hourly job, whatever the switch says, and at once on erasure. | `backend/config/retention.php`, `backend/routes/console.php` |
| Meta gets two events, the first start and the first radar: event name, time, a technical event id, and `fbclid` with the click time, IP address and browser string. No Telegram id, name, phone or search. | `backend/app/Services/Ads/MetaConversions.php` |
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
| What stays: the keyed hash of the Telegram id, the block marks, time, source, status, PostHog ids until PostHog confirms, and the count of owners' marks for 30 days. A support block also stays (1.5). | `erasure_requests` |
| The database backup is kept 14 days, and its older version 7 more: **up to 21 days**. | `docs/infrastructure/backup-recovery.md` "Where and how long" |
| The backups are **not encrypted** (the first developer's decision of 2026-11-13). | the same file |
| A deleted media file can be restored for 30 days. | `docs/infrastructure/cdn.md` "Versioning" |
| The public copies of an owner's photos stay in the edge cache up to an hour. Files under `/originals/` and `/derived/` stay up to 30 days; the owner cabinet publishes nothing there. | `infra/production/minio-host/nginx/cdn.homi.conf:50,95`; `backend/app/Services/Owner/PublicPhotoWriter.php` |
| nginx writes an access log with the IP address and the request line on every host. How long it is kept is not documented in this repository. | `infra/production/nginx/*.conf` |

**The periods need a scheduler.** Every period above is applied by a command of `backend/routes/console.php`. `docs/infrastructure/deployment.md` and `docs/infrastructure/monitoring.md` say that no `schedule:run` runs on the servers yet; only Telescope has its own timer. Until the production track adds it, HOMI keeps none of these periods, the 7 days of `ad_clicks` included.

## 2. Where the texts, the code and the specification differ

| # | Subject | Bot | Landing | Code or documents | Specification (WP-70) |
|---|---|---|---|---|---|
| 1 | Support | "An ordinary Telegram conversation; the bot neither reads nor processes it" | "We have no separate support bot" (`team`) | A support bot is built and relays every message to the operators' accounts (1.5). `PrivacyPromisesTest.php:210` pins the old wording, so the test changes with the text. | WP-59 asks WP-70 to name Telegram and the operators' accounts as processors |
| 2 | What stays after a deletion | Only the record with the keyed fingerprint | The same (`record`) | A person blocked in support also keeps the Telegram id in clear text, for up to 12 months | Asks for this sentence; neither text has it |
| 3 | Backups | "About three weeks" | "Up to 21 days" | 14 + 7 days | The retention rows say 14 days, the owner-cabinet row says 21. The texts are right. |
| 4 | Backup encryption | Not mentioned | Not mentioned | Not encrypted, by decision | Asks for encrypted backups |
| 5 | Session recording | "A recording of how you scroll and tap" goes to PostHog | The same (`botAnalytics`) | Built, switched off. The texts say more than happens. | — |
| 6 | Action log | "Kept for 180 days" | The same | Up to about 7 months, because a month is dropped whole | 180 days |
| 7 | Relay to another service | "A request … is passed to its operator" | The same (`relay`) | Not built (WP-87) | Lists it as a fact |
| 8 | Ad click | 7 days, then deleted | The same | The row also names the account once the bot is started; neither text says so. The copy in the backups lives up to 21 days more. | Lists only `fbclid`, IP and browser |
| 9 | "Delete the ad data at once" | The `/privacy` button | `/privacy` | Works only for a click linked to an account. A click whose person never started the bot waits the 7 days. | — |
| 10 | Listings of the other service | "Does not store" them | The same | No table keeps their text, phone or photos, but: a card is cached 60 s, a translation 24 hours (`backend/config/legacy.php`), a sent digest's body 30 days, and `listing_refs` keeps the channel, post number and a keyed author hash until 90 days after the listing is gone | — |
| 11 | True point of an owner listing | Not mentioned; the location paragraph says coordinates are not stored | "The point you choose for a listing is part of that listing" | Kept, with a shifted public one | Asks for it |
| 12 | Who sees the owner's number | "The people you open it to" | Names both modes and who sees it in each | As the landing says | — |
| 13 | The language-model log | Date, model, size, cost | Also the keyed fingerprint of the input | As the landing says | — |
| 14 | Record of a deletion, by language | **en** names the time, the way and PostHog's ids; **ru** says "service data of the deletion"; **uz** says "service data", and leaves out "no contacts" | All three name them | The longest version is right | One text in three languages |
| 15 | The provider's name | Text and voice may name two providers | Two names, `NEXT_PUBLIC_LLM_VENDOR` and `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`, fixed at build time | The bot reads the running configuration, the landing does not: a change of provider needs a rebuild of the landing | "Changed in the same step (`BRAND_LLM_VENDOR`)" misses the landing's two keys |
| 16 | IP addresses in server logs | Not mentioned, but for the ad click | Not mentioned | Every host logs them (1.9) | — |
| 17 | Free text of a report | Not mentioned | Not mentioned | Kept 180 days (`listing_votes.detail`) | — |
| 18 | The "found a home?" answers, the owner waiting list, the refused-number hash | Not mentioned | A waiting list is mentioned (`safety`) | Kept (1.2, 1.4) | — |
| 19 | Telescope | Not mentioned | Not mentioned | Both servers record everything while in development, 24 hours (`docs/infrastructure/deployment.md` "Dashboards"). The same page says to switch it off before real users. | Off on production |

`PrivacyPromisesTest.php` still has three `todo`s: line 101 (events carry ids only), 208 (the PostHog hosts are in the EU) and 254 (backups about three weeks).

## 3. Open questions

### For the product owner

1. Who operates HOMI, under which address, and in which country are the servers?
2. Which contact answers a privacy request, and within what time?
3. When is the support bot switched on? Rows 1 and 2 of section 2 must be rewritten before that.
4. Will session recording ever be on? If not, the sentence goes (row 5).
5. Is "180 days" acceptable for a log that can live about 7 months, or is the period changed?
6. Do the unencrypted backups stand once real users exist?
7. May «×11» and «40%» stay on HOMI's page?
8. Meta calls the event `Subscribe` the start of a **paid** subscription (WP-63, open point 1). Is it kept for a free radar?
9. Which PostHog region is used? The bot promises the EU only when the host is an EU one.

### For the lawyer

1. The legal basis for processing users' data, and for showing phones and photos taken from another service (Q-SEC-021).
2. May personal data leave the country for PostHog, the language-model provider and Meta, and what must the user agree to first?
3. Is a line under a button enough consent for an owner's number in plain text (`own.phoneKept`, DEC-87)?
4. May an IP address, a browser string and `fbclid` be kept and sent to Meta without an earlier consent?
5. May the text say "deleted after 7 days" while a backup holds the row up to 21 days more?
6. May a support block keep a Telegram id in clear text for 12 months after an erasure?
7. Must the texts name the server logs with IP addresses and their period?
8. How does the author of a listing from another service get it removed, when HOMI only forwards the request?

## 4. Signature

| Role | Name | Date |
|---|---|---|
| Product owner | not signed | |
| Lawyer | not signed | |
