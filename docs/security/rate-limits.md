# Rate limits (WP-70)

Every limiter of HOMI, read from the code on 2026-12-24. The code is the source: change a value there, then here. Paths are repo-relative; line numbers are of that date. "Test" says that a case exists that crosses the limit.

**Key.** "User" is `user:<internal id>`, never a Telegram id (`actorKey()` of `backend/app/Providers/AppServiceProvider.php`). A collector counts as its own class and id, a guest by the IP address.

**Address.** The Mini App calls the API from its server, so an address limiter sees the visitor only when `TRUSTED_PROXIES` names the Next servers (`backend/config/trustedproxy.php`). Blank or `*` trusts nobody, and then all visitors of the Mini App share one bucket for the sign-in. Test: `backend/tests/Feature/Http/TrustedProxyTest.php:23,40,69`.

**Answer.** "`429`" is the envelope with `code: rate_limited` and `Retry-After`.

## 1. API routes

Values are in `backend/config/rate_limits.php`; the limiters are in `backend/app/Providers/AppServiceProvider.php`, whose line is given. Tests without a path are cases of `backend/tests/Feature/Api/V1/RateLimitTest.php`.

| Name | Key | Value | Answer | Routes | Package | Line | Test |
|---|---|---|---|---|---|---|---|
| `v1-auth` | address | 10 a minute | `429` | `POST /auth/telegram` | WP-40 | 216 | yes |
| `v1-no-access` | address | 20 a minute | `429` | `POST /no-access` | WP-90 | 218 | yes |
| `v1-public` | address | 60 a minute, one bucket for all four | `429` | `GET /reference`, `/cities`, `/landing/live`, `/landing/pins` | WP-40, WP-60 | 219 | yes |
| `v1-me` | user | 30 a minute | `429` | `GET /me` | WP-40 | 220 | yes |
| `v1-reads` | user | 300 a minute | `429` | feed, count, new, flow, map, personal lists, settings, radars, owner reads, translation | WP-40 | 221 | yes |
| `v1-listing` | user | 120 a minute | `429` | `GET /listings/{number}` | WP-40 | 222 | yes |
| `v1-contact` | user | 30 an hour | `429` | `POST /listings/{number}/contact` | WP-43 | 223 | yes |
| `v1-share` | user | 20 an hour | `429` | `POST /listings/{number}/share` | WP-43 | 226 | yes |
| `v1-lists` | user | 60 a minute | `429` | writes of favourites, hidden, blocked authors, history and surveys; contact request; withdrawal of a report | WP-44, WP-85 | 227 | yes |
| `v1-reports` | user | 30 a day, shared with the bot (`backend/app/Services/Personal/ReportQuota.php:33`) | `429` | `POST /listings/{number}/reports` | WP-44 | 228 | yes; bot: `Feature/Bot/Card/CardActionGuardsTest.php:86` |
| `v1-radars` | user | 30 a minute, shared with the bot (`backend/app/Services/Radar/RadarWriteLimit.php:35`) | `429` | radar writes, `PATCH /settings` | WP-45 | 230 | yes; bot: `Feature/Bot/RadarPauseResumeModeTest.php:169` |
| `v1-card-sample` | user | 1 in 30 seconds and 10 a day; none with native stubs | `429` | `POST /settings/card-sample` | WP-57 | 232 | yes: `Feature/Security/RateLimitMatrixTest.php`, `Feature/Api/V1/CardSampleTest.php` |
| `v1-media` | user or collector | 120 a minute | `429` | `GET /media/{media}` | WP-00, WP-40 | 236 | yes; `Feature/Media/MediaOwnershipTest.php:501` |
| `v1-events` | user | 60 a minute | `204`, dropped | `POST /events` | WP-47 | 239 | yes |
| `uploads` | user or collector | 30 a minute, in code | `429` | media writes, owner photo upload | WP-00, WP-84 | 243 | yes: `Feature/Security/RateLimitMatrixTest.php` |
| `owner-writes` | user | 60 a minute, in code | `429` | every owner write, answers, waiting list | WP-80 | 247 | yes: the same |
| `owner-publish` | user **and route** | 10 an hour each, in code | `429` | publish; phone request | WP-80 | 248 | yes: the same, `Feature/Api/V1/Owner/OwnerReviewContractTest.php:100` |
| `owner-place` | user | 60 a minute, in code | `429` | `GET /owner/place` | WP-80 | 249 | yes: the same |
| `owner-demand` | user | 30 a minute, in code | `429` | `GET /owner/demand` | WP-80 | 250 | yes: the same |
| `intake` | collector | 600 a minute, in code | `429` | none: defined, but no route uses it | ADR-0009 | 253 | yes: the same, on a test-only route |

`backend/tests/Feature/Http/ApiRoutesTest.php:78` checks that each `/api/v1` route carries its limiter, `:100` that a bearer route counts per user, and `backend/tests/Feature/Privacy/ErasureServiceTest.php:272` that every named limiter is per user or per address.

## 2. Counted inside the API's code

| Name | Key | Value | Answer | Package | Place | Test |
|---|---|---|---|---|---|---|
| Exchanges of one launch value | fingerprint of the value | 20 within its window (`TELEGRAM_INITDATA_MAX_AGE`, 3 600 s) | `429` | WP-40 | `backend/app/Services/Identity/TelegramSignIn.php:103-106` | `Feature/Api/V1/Auth/TelegramSignInTest.php:122` |
| Sign-ins of one user | user | 5 a minute | `429` | WP-40 | the same file, `:113` | `TelegramSignInTest.php:155` |
| No-access reports of one user | user | 10 a minute | `204`, dropped | WP-90 | `backend/app/Http/Controllers/Api/V1/NoAccessController.php:60` | `Feature/Api/V1/NoAccessTest.php:173` |
| Opened cards | user, distinct listings, shared with the bot | 100 in 24 hours (`RATE_LIMIT_LISTING_OPENS_PER_DAY`) | `429` with `reason: daily` | WP-40, WP-53 | `backend/app/Services/Listings/ListingOpens.php:38` | `RateLimitTest.php:244-336`; `Feature/Bot/Card/CardOpensCapTest.php:62` |
| Phone-disclosure quota | user, distinct listings a Tashkent day, shared with the bot | `CONTACT_SOFT_LIMIT`; **off while blank** (DEC-19) | `404 contact_unavailable` | WP-43 | `backend/app/Services/Listings/ContactDisclosure.php` | `Feature/Listings/ContactDisclosureTest.php:67` |
| The same, alert | user | `CONTACT_HARD_LIMIT`; off while blank | flags the account, logs a warning, refuses nothing | WP-43 | the same file | `ContactDisclosureTest.php:67,143` |
| Translation misses | user | 30 an hour; a cached translation is free | `429` | WP-43 | `backend/app/Services/Listings/TranslationService.php:137` | `Feature/Listings/TranslationServiceTest.php:107` |
| Contact requests, in a row | user | a pause after 3 in 10 minutes (`REQUEST_PAUSE_MINUTES`) | `429` with `reason: requests_fast` | WP-85 | `backend/app/Services/Requests/RequestLimiter.php:67` | `Feature/Requests/RequestLimiterTest.php:66` |
| Contact requests, day | user | 10 a Tashkent day (`REQUEST_LIMIT_DAY`) | `429` with `reason: requests_day` | WP-85 | `:74` | `RequestLimiterTest.php:88` |
| Contact requests, week | user | 30 in 7 × 24 hours (`REQUEST_LIMIT_WEEK`) | `429` with `reason: requests_week` | WP-85 | `:80` | `RequestLimiterTest.php:116` |
| Requests to one listing | owner listing | 30 a Tashkent day | `409 request_closed` | WP-85 | `backend/app/Services/Requests/ContactRequestService.php:182` | `Feature/Requests/CreateRequestTest.php:121` |

The disclosure quota and the request limits fail closed: without a cache the contact is refused, and a request answers `503 source_unavailable`. The request counts come from the table, so a cache flush does not reset them.

## 3. Pages outside `/api/v1`

| Name | Key | Value | Answer | Package | Place | Test |
|---|---|---|---|---|---|---|
| `call-page`, `/call/{token}` | address | 30 a minute | the page's own `429` | WP-43 | `AppServiceProvider.php:257` | `Feature/Listings/CallPageTest.php:164,271` |
| `ads-go`, `/go/{code}` | address (IPv6: its /64 network), and all together | 120 a minute, 300 together | still `302` to the bot; no click is stored | WP-63 | `backend/app/Http/Controllers/Pages/AdGoController.php:68` | `Feature/Ads/AdGoTest.php` |
| `telegram-webhook` | bot id and address; support has its own prefix | 3 000 a minute (`telegram.webhook.rate_limit`) | `429` | WP-50, WP-59 | `AppServiceProvider.php:264` | `Feature/Bot/WebhookAuthenticityTest.php:144`; `Feature/Support/SupportWebhookTest.php:133` |
| Metrics endpoint | — | no limiter; a token and an address list instead | `404` | WP-70 | `backend/app/Http/Controllers/Internal/MetricsController.php` | `Feature/Security/MetricsEndpointTest.php` |
| Media host, nginx `zone=static` | as the host defines the zone, not in this repository | burst 200 for `/originals/` and `/derived/`, 100 for the rest | nginx's own | production track | `infra/production/minio-host/nginx/cdn.homi.conf:38,83`; staging `:40,87` | — |

## 4. The bots

Values are in `backend/config/bot.php` (`limits`), the support value in `backend/config/telegram.php`. An update over a limit is dropped: the first drop of a window gets a "slow down" notice, later ones silence.

| Name | Key | Value | Package | Place | Test (`backend/tests/Feature/`) |
|---|---|---|---|---|---|
| Commands, buttons, contacts | user | 30 a minute | WP-51 | `backend/app/Telegram/Updates/UpdateLimits.php:62` | `Bot/UpdateRouterTest.php:398,416` |
| Plain text | user | 30 an hour | WP-51, WP-55 | the same | `Bot/UpdateRouterTest.php:460`; `Bot/FreeTextQueryTest.php:167` |
| Voice | user | 10 an hour | WP-51, WP-55 | the same | `Bot/VoiceQueryTest.php:174` |
| Every update | user | silence from the 100th in a minute | WP-51 | `UpdateLimits.php:51` | `Bot/UpdateRouterTest.php:431` |
| Queries to the language model | user | 40 a day, text and voice together | WP-55 | `backend/app/Telegram/Handlers/UserQueryAnswer.php:97` | `Bot/VoiceQueryTest.php:318` |
| Replies to unreadable messages | user | 1 a minute | WP-52 | `backend/app/Telegram/Handlers/NonTextMessageHandler.php:43` | `Bot/OutOfScopeMessagesTest.php:99` |
| Listing hand-offs of `/start` | user | 5 a minute, 50 a day | WP-52 | `backend/app/Telegram/Handlers/ListingHandoff.php:51-52` | `Bot/ListingHandoffTest.php:143,160` |
| Buttons of unknown senders | HMAC of the chat id | the values of commands: 30, silence from 100 | WP-56 | `backend/app/Telegram/Updates/UpdateRouter.php:597` | `Bot/UpdateRouterTest.php:858` |
| Leaving groups | the whole bot; one chat | 20 a minute; once in 10 minutes | WP-52 | `backend/app/Telegram/Handlers/GroupChatHandler.php:77` | `Bot/OutOfScopeMessagesTest.php:267` |
| Messages to support | support thread | 20 an hour, then one notice | WP-59 | `backend/app/Telegram/Support/SupportUserFlow.php:75` | `Support/SupportUserFlowTest.php:154` |

## 5. Outbound and spend

| Name | Key | Value | Over the limit | Package | Place | Test (`backend/tests/Feature/`) |
|---|---|---|---|---|---|---|
| Calls to legacy | all of HOMI | 5 a second (`LEGACY_RATE_PER_SECOND`); background work gets 40 % of it, at least one | a user call waits up to 500 ms, then `503`; background work gives way at once | WP-41 | `backend/app/Services/Sources/Legacy/LegacyLimiter.php:75-99` | `Sources/Legacy/LegacyLimiterTest.php:47,63,71` |
| Legacy breaker | all of HOMI | opens after 5 failures in a row within 30 s | `503` while open | WP-41 | `backend/config/legacy.php` (`breaker`) | `Sources/Legacy/LegacyBreakerTest.php:68,153` |
| Radar polls | all of HOMI | 60 filter sets a run, one run a minute (`RADAR_POLL_BUDGET_PER_MINUTE`) | the rest waits for the next run | WP-46 | `backend/app/Console/Commands/Radar/PollRadars.php:56` | `Delivery/RadarCommandsTest.php:171` |
| Sends to Telegram | bot | 25 a second (`TELEGRAM_SEND_RATE_GLOBAL`, 1 to 28) | the job is put off | WP-57 | `backend/app/Services/Delivery/TelegramPacer.php` | `Delivery/TelegramPacerTest.php:33` |
| Sends to one person | bot and user; support bot: chat | 1 a second | the job is put off | WP-57 | the same | `Delivery/TelegramPacerTest.php:48` |
| Broadcasts | bot | at most 10 a second, and always 15 fewer than the global rate, at least 1 | the job is put off | WP-57 | `TelegramPacer.php:49` | `Delivery/BroadcastTest.php:374,393` |
| Telegram breaker | bot | 20 failures open it for 60 s; a `429` stops all chats for its `retry_after` | the job is put off | WP-57 | `backend/config/telegram.php` (`pacing`) | `Delivery/TelegramPacerTest.php:64,95` |
| Withdrawals by the recheck | all of HOMI | 200 a run, 1 000 a Tashkent day | the run stops; the rest waits | WP-57 | `backend/config/delivery.php:37-38` | `Delivery/RecheckDeliveredTest.php:110,144` |
| Language-model spend | all of HOMI | 5 USD a UTC day (`AI_DAILY_SPEND_LIMIT`), reserved before a call; a warning at half of it and at 80 %, an error at all of it | every call is refused until the next UTC day | WP-55 | `backend/app/Services/Parsing/LlmGateway.php:291` | `Parsing/LlmGatewayTest.php:267,459,514` |

Replies of the bots to a press or a message do not pass the pacer.

## 6. Rows of the specification

| Row of WP-70 | Found | Difference |
|---|---|---|
| Landing methods: 120 a minute per address | `v1-public`: 60 a minute, shared with `/reference` and `/cities` | **The value differs.** The code was followed. The landing's own server also reads through this bucket. |
| Outbound to Telegram: "bot and chat" | per bot and **user** (`backend/app/Services/Delivery/TelegramPacer.php:128`) | The key differs. A private chat has one user, so the effect is the same. Sends that do not go through the pacer, such as the bot's replies, are not counted |
| LLM text and voice: 30 and 10 an hour, daily cap | yes, and 40 queries a day | The specification does not name the 40. Its alert is at 80 % of the cap; the code logs at 50 %, 80 % and 100 % (`backend/app/Services/Parsing/LlmGateway.php:352`) |
| Phone request 10 an hour, publish 10 an hour | `owner-publish`, counted per route | — |
| Contact requests, "native and relayed together" | native only | The relay (WP-87) is not built |
| Relay callback `POST /api/internal/legacy/relay`, 60 a minute | **not built**: no route, no limiter | WP-87 waits for the operator |

## 7. Every limiter has a case

`backend/tests/Feature/Security/RateLimitMatrixTest.php` crosses the limiters that `RateLimitTest` does not, and its coverage case walks the routes of `/api/v1`: a named limiter with a case in neither file fails it. It does not walk the pages, the webhook, the bots and the outbound limits; those have the tests named above.
