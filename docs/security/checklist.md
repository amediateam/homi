# Security checklist (WP-70)

The 53 requirements of `docs/migration/wave-1/WP-70-hardening.md` ("Security checklist"), each with the check in this repository that proves it. Written on 2026-12-24 by reading the code and the tests. **No test was run for this file**: "test" below means that the test exists and covers the named case, not that it passes.

- **Status** is the specification's: A = applies as written, C = applies in a changed form, N = not applicable.
- **State** is one of:
  - `covered`: a test exists and covers the check;
  - `partly`: some of the check has a test; the row says what is missing;
  - `owed`: no test yet;
  - `production track`: it can be checked only on the servers;
  - `product owner`: it waits for a decision of the product owner or the lawyer;
  - `n/a`: not applicable in Wave 1.
- Test paths are under `backend/tests/` unless they start with `frontend/`. The number after a path is the line of the case, or of its first line of data for a data set.
- One rule for mixed rows: if anything can be checked in the repository, the row is `partly` or `covered`, even when a check on the servers is missing too. `production track` is left for the rows with nothing to check here.
- `owed` also stands where only code or configuration exists, without a test.
- The new code of WP-70 (`App\Logging\RedactSecrets`, `security:check`, `GET /api/internal/metrics`, `scripts/security/`) was being written in the same checkout. It is named here and counts as untested.

## Rows

| # | Requirement | Id | Status | Proof in the repository | State | Missing |
|---|---|---|---|---|---|---|
| 1 | One `initData` verifier | SEC-REQ-001 | C | `Unit/Identity/TelegramInitDataVerifierTest.php:94,109` (changed or added field), `:115` (missing hash), `:170` (another bot's token); `Feature/Api/V1/Auth/TelegramSignInTest.php:95` | `covered` | |
| 2 | `auth_date` window | SEC-REQ-002 | A | `Feature/Api/V1/Auth/TelegramSignInTest.php:114` (`401 auth_expired`); `Feature/Identity/TelegramInitDataVerifierBindingTest.php:39` (value from the environment) | `covered` | |
| 3 | Replay containment of `initData` | SEC-REQ-003 | C | `Feature/Api/V1/Auth/TelegramSignInTest.php:122,139,187`; `Feature/Api/V1/Auth/SignInRedactionTest.php:93` (log), `:229` (session); `frontend/app/e2e/launch.spec.ts:11` (address); `frontend/app/e2e/analytics.spec.ts:88` (PostHog) | `partly` | A browser check that `initData` is in no storage and in no other request (`security.spec.ts`). The specification's "only sign-in" is out of date: `POST /no-access` and `POST /listings/{number}/contact-request` carry it too, by design. |
| 4 | Tokens through Sanctum | SEC-REQ-004 | C | `Feature/Identity/TokenIssuerTest.php:15` (abilities, one day), `:43` (the oldest goes at the sixth), `:77` (no media right), `:86` (expired) | `partly` | A revoked token → `401`, and a collector's token refused on user routes (`AuthStatusMatrixTest`) |
| 5 | Status semantics | SEC-REQ-005 | C | `Feature/Http/ApiExceptionRenderingTest.php:46,54,62,178`; `Feature/Access/AccessMiddlewareTest.php:93,120`; `Feature/Api/V1/IdorMatrixTest.php` (`401` without a token and `403` for a blocked user on every bearer route) | `partly` | One matrix over the route groups with a malformed, expired, revoked and wrong-ability token (`AuthStatusMatrixTest`) |
| 6 | Access gate everywhere | SEC-REQ-006 | A | `Feature/Http/ApiRoutesTest.php:124` (walks the routes); `Feature/Access/AccessMiddlewareTest.php:54,65`; `Feature/Bot/UpdateRouterTest.php:383` (bot, blocked user and pause) | `covered` | |
| 7 | Token never persisted in the client | SEC-REQ-007 | C | `frontend/app/tests/session/route.test.ts:54` (cookie attributes); `frontend/app/e2e/session.spec.ts:10,49`; `frontend/app/e2e/modes.spec.ts:19,28,42` (the guard finds a planted token) | `covered` | |
| 8 | Webhook authenticity | SEC-REQ-008 | A | `Feature/Bot/WebhookAuthenticityTest.php:43,51,70,107,119,158`; `Feature/Support/SupportWebhookTest.php:38,62` | `partly` | The probe of `hook.*` from outside (production track) |
| 9 | `update_id` idempotency | SEC-REQ-009 | A | `Feature/Bot/WebhookLedgerTest.php:59,76,153`; `Pgsql/WebhookLedgerRaceTest.php:17` | `covered` | |
| 10 | Fast acknowledgement, per-user bot limits | SEC-REQ-010 | A | `Feature/Bot/WebhookLedgerTest.php:42` (stores, answers, queues); `Feature/Bot/UpdateRouterTest.php:398,416,431,460` | `partly` | The acknowledgement time: nothing measures it (`docs/testing/performance.md`) |
| 11 | Bot authorisation by `from.id` | SEC-REQ-011 | A | `Feature/Bot/BotForgeryTest.php:238` (every operation has a row), `:350` (foreign ids); `Feature/Bot/ModerationCallbackTest.php:53,72` | `covered` | |
| 12 | Custody of the bot token | SEC-REQ-012 | C | `docs/security/secrets.md` | `production track` | The rotation steps are written only in part; see that file |
| 13 | Token and secrets never logged | SEC-REQ-013 | A | `Feature/Telegram/TelegramClientTest.php:219,266,324,366,391,489`; `Feature/Telegram/TelegramExceptionMappingTest.php`; `Feature/Sources/Legacy/LegacyClientTest.php`; `Feature/Bot/WebhookLedgerTest.php:214` | `partly` | `LogLeakTest`, `FailedJobLeakTest`; a test through every log channel for `App\Logging\RedactSecrets` |
| 14 | Owner-scoped resolution | SEC-REQ-014 | A | `Feature/Api/V1/IdorMatrixTest.php` (59 bearer routes: 35 real rows, 5 media rows, 19 placeholders); `Feature/Api/V1/Owner/OwnerIdorMatrixTest.php:39,65,72,80`; `Feature/Api/V1/Owner/RequestIdorTest.php:38,48,61,76`; `Feature/Bot/BotForgeryTest.php:350` | `partly` | The 19 placeholders still say "answered by stubs" and name WP-53, WP-84, WP-85, all built. The owner routes with an id have their own tests; contact request, place, demand, waiting list, create and card sample have no real row. |
| 15 | Idempotent, race-safe writes | SEC-REQ-015 | A | `Pgsql/PersonalRaceTest.php`, `Pgsql/RadarConcurrencyTest.php`, `Pgsql/DeliveryRaceTest.php`, `Pgsql/ListingRowsRaceTest.php`, `Pgsql/SettingsRaceTest.php`; the step "Tests on PostgreSQL (pgsql group)" of `.github/workflows/backend.yml` | `covered` | |
| 16 | Media ownership | SEC-REQ-016 | A | `Feature/Media/MediaOwnershipTest.php:112,127,142,277`; `Feature/Media/PrivateMediaAccessTest.php`; the media rows of `IdorMatrixTest` | `covered` | |
| 17 | One filter normaliser | SEC-REQ-017 | A | Only the normaliser's own behaviour: `Feature/Search/SearchFiltersNormaliserTest.php` | `owed` | `SearchFiltersBoundaryTest`. The rule as written would fail: radar, bot and legacy code call `SearchFilters::fromNormalised()` to read stored values (for example `backend/app/Models/Radar.php`). The test must allow that. |
| 18 | Safe labels and display strings | SEC-REQ-018 | C | `Unit/Sources/Legacy/MapPointsTranslatorTest.php:40`; `frontend/app/tests/map/leafletIcons.test.ts`; `frontend/app/e2e/map-leaflet.spec.ts:813` (labels with markup on the Leaflet map) | `partly` | The injection corpus through every translator, shown in the feed, the listing and the GL map |
| 19 | Server-emitted addresses allow-listed | SEC-REQ-019 | A | `Unit/Listings/PhotoUrlRewriterTest.php:28` (photos: foreign host, `http:`); `Feature/Api/V1/Listings/ContactTest.php:177` (call link: `javascript:`, `http:`, foreign host); `Unit/Listings/LinkGuardTest.php:21` (post links: `http:`, `tel:`); `frontend/app/tests/telegram/links.test.ts:37` (the client refuses `javascript:` and hosts off its list) | `partly` | `LinkGuard` keeps an `https` link to any host by design (`LinkGuardTest.php:16`), so only the client's list stops a foreign host; no `javascript:` case for post links |
| 20 | Bot output encoding | SEC-REQ-020 | A | `Feature/Bot/BotInjectionTest.php:156,408`; `Feature/Telegram/HtmlTest.php:42,94`; `Arch/TelegramArchTest.php:43` | `covered` | |
| 21 | Web output as text | SEC-REQ-021 | A | The ESLint rule against `dangerouslySetInnerHTML` in `frontend/{app,landing,arm}/eslint.config.mjs`, for all code of the three apps, run by the lint step of `.github/workflows/frontend.yml`; the stricter rule for the maps in the same file of the app | `covered` | Four files are excepted, each for a constant string: `frontend/app/app/[locale]/layout.tsx`, `frontend/landing/app/[locale]/layout.tsx`, `JsonLd.tsx`, `LangHint.tsx` |
| 22 | Telemetry input limits | SEC-REQ-022 | A | `Feature/Analytics/EventsTest.php:99` (unknown name), `:131` (9 KB → `413`), `:139` (61st event), `:169`; `Feature/Analytics/ActionLoggerCatalogueTest.php` | `covered` | |
| 23 | Photo ingestion rules | SEC-REQ-023 | N | HOMI fetches no photos in Wave 1. `infra/production/minio-host/nginx/cdn.homi.conf` proxies to one fixed host. The proxies `/lm` and `/ls` are not in `infra/`. | `n/a` | |
| 24 | Signed legacy media route | SEC-REQ-024 | N | | `n/a` | |
| 25 | Erasure-compatible photo storage | SEC-REQ-025 | C | Nothing to read: the proxies `/lm` and `/ls` are not in `infra/` | `production track` | The cache lifetime of both, at most 24 hours |
| 26 | Call page and tokens | SEC-REQ-026 | C | `Feature/Listings/CallLinkServiceTest.php:50,70,96,115`; `Feature/Listings/CallPageTest.php:71,150,192`; `Feature/Analytics/ContactDisclosureLogTest.php:45`; `frontend/app/e2e/listing-contact.spec.ts:143` | `partly` | The log scan after a contact (`LogLeakTest`); the access log of `/call/*` (production track) |
| 27 | Limiters | SEC-REQ-027 | A | `Feature/Api/V1/RateLimitTest.php:51,98,109,125`; `Feature/Http/TrustedProxyTest.php:23,40`; the tests named in `docs/security/rate-limits.md` | `partly` | `RateLimitMatrixTest`: that file lists the limiters without a test |
| 28 | Phone-disclosure quota | SEC-REQ-028 | C | `Feature/Listings/ContactDisclosureTest.php:67,94,106,213,253` | `covered` | The quota is **off** while `CONTACT_SOFT_LIMIT` and `CONTACT_HARD_LIMIT` are blank; the values are DEC-19, product owner |
| 29 | Outbound Telegram pacing | SEC-REQ-029 | A | `Feature/Delivery/TelegramPacerTest.php:33,48,64,95`; `Feature/Delivery/PaceTelegramSendsTest.php`; `Feature/Delivery/BroadcastTest.php:374` | `partly` | The run with 10 000 recipients: not found |
| 30 | CSP for the unchanged legacy Mini App | SEC-REQ-030 | N | | `n/a` | |
| 31 | CSP for the Mini App and the landing | SEC-REQ-031 | A | `frontend/app/e2e/csp.spec.ts:26,52`; `frontend/app/tests/security/csp.test.ts`; `frontend/landing/e2e/csp.spec.ts:19,41`; `frontend/landing/tests/security-headers.test.ts` | `partly` | The full scenario without a violation; a foreign image refused; an injected script on the landing. Its policy allows `'unsafe-inline'` scripts (ADR-0023), so an inline script is **not** blocked there. |
| 32 | CORS with explicit origins | SEC-REQ-032 | A | Only the configuration: `backend/config/cors.php` (origins from `CORS_ALLOWED_ORIGINS`) | `owed` | `CorsTest` |
| 33 | Headers on every host | SEC-REQ-033 | A | The applications' own headers: `frontend/landing/tests/security-headers.test.ts`, `frontend/app/tests/security/csp.test.ts`; the nginx copies in `infra/{staging,production}/nginx/` | `partly` | A run of `scripts/security/check-headers.sh` on the hosts: it was tried on a local mock only, and it is expected to fail on today's nginx files. Known conflicts: see "Gaps", 2. |
| 34 | Secret inventory per environment | SEC-REQ-034 | A | `docs/security/secrets.md`; `php artisan security:check` (new) | `partly` | `SecurityCheckCommandTest`; a run on both servers |
| 35 | Secret scanning | SEC-REQ-035 | A | `scripts/security/scan-secrets.sh`: the commits of a pull request and every tracked file (`.github/workflows/tooling.yml`), the client bundles (`.github/workflows/frontend.yml`) | `partly` | The pre-commit note; the scanner has no test of its own |
| 36 | Minimisation per field | SEC-REQ-036 | C | `Feature/Bot/PrivacyPromisesTest.php:49,65` (no name, phone, username or contact column in an erasable table but the named exceptions); `Feature/Contract/DriverParityTest.php:208`; `Feature/Listings/Native/NativeCardTest.php:127`; `frontend/app/e2e/listing-contact.spec.ts:143` | `partly` | A scan of every table (`SchemaMinimisationTest`): today only the erasable ones. `users.name` and `users.email` of the starter kit exist and stay empty. |
| 37 | Raw updates encrypted and redacted | SEC-REQ-037 | A | `Feature/Bot/UpdateLedgerPrivacyTest.php:67,100,118,149`; `Unit/Telegram/UpdateRedactorTest.php:129,277`; `Feature/Bot/WebhookTelescopeTest.php:27` | `partly` | One staging row decrypted (production track) |
| 38 | Retention, scheduled and tested | SEC-REQ-038 | C | `Feature/Privacy/RetentionRegistryTest.php:14,18,36`; `Feature/Privacy/PurgeOperationalDataTest.php:25,36,124`; `Feature/Bot/UpdateLedgerPrivacyTest.php:168`; `Feature/Owner/RetentionTest.php:66,92`; `Feature/Requests/RequestTextsRetentionTest.php:36`; `Feature/Support/SupportPrivacyTest.php:122`; `Pgsql/ActionLogPartitionTest.php` | `partly` | `AdClickPruneTest`; a **scheduler on the servers**, see "Gaps", 1; backups live up to 21 days, not 14 |
| 39 | Deletion on request | SEC-REQ-039 | A | `Feature/Privacy/ErasureServiceTest.php:84` (scan of the whole database); `Feature/Privacy/ErasureRegistryTest.php:17`; `Feature/Privacy/ErasureReplayTest.php:36`; `Feature/Bot/PrivacyDeleteTest.php`; `Pgsql/ErasureRaceTest.php` | `partly` | A restore drill that replays one erasure (production track) |
| 40 | Rights of listing authors | SEC-REQ-040 | C | `Feature/Delivery/TakedownTest.php:42,51,63`; `Feature/Delivery/TakedownReachTest.php:66,238`; `Pgsql/Landing/LandingTakedownTest.php:8` | `partly` | The staging drill of one withdrawn listing (production track) |
| 41 | Handling of the legacy dump | SEC-REQ-041 | N | | `n/a` | |
| 42 | Masking before any LLM call | SEC-REQ-042 | A | `Unit/Parsing/PiiMaskerTest.php:36,85`; `Feature/Parsing/LlmGatewayTest.php:178,418` | `covered` | Voice goes out as recorded, by decision |
| 43 | Prompt-injection containment | SEC-REQ-043 | A | `Feature/Parsing/LlmGatewayTest.php:188,198,215,436`; `Arch/LlmBoundaryTest.php:70` | `covered` | |
| 44 | LLM quotas and audit | SEC-REQ-044 | A | `Feature/Parsing/LlmGatewayTest.php:266` (daily cap), `:305` (call row without text), `:458,497,513` | `covered` | A blank cap means 5 USD a day |
| 45 | No public suspicion labels | SEC-REQ-045 | A | `Feature/Owner/ModerationTest.php`, `Feature/Owner/PublishTest.php`, `Feature/Personal/VoteThresholdTest.php`, `Feature/Bot/Card/NativeCardVoteTest.php` | `partly` | The review of every label about another person: a reading job, not done |
| 46 | Operator access | SEC-REQ-046 | C | `Feature/Http/DashboardAccessTest.php:10,32,55`; `Feature/Delivery/BroadcastTest.php:135,154`; `Pgsql/Delivery/OperatorAuditTest.php`; `Pgsql/Owner/ModerationAuditTest.php` | `partly` | The `/pulse` case; the three paths from outside (production track) |
| 47 | Logging without personal data | SEC-REQ-047 | A | `Feature/Api/V1/Auth/SignInRedactionTest.php:93`; `Feature/Bot/UpdateRouterTest.php:646`; `Feature/Owner/PhoneLeakTest.php:125`; `Feature/Requests/RequestLeakTest.php:84`; `Feature/Notices/NoticeLeakTest.php:61`; `Feature/Bot/UserQueryNoTraceTest.php:65` | `partly` | A test of `RedactSecrets`; `LogLeakTest`, `FailedJobLeakTest`; a run of `scripts/security/scan-logs.sh` (new) on server logs |
| 48 | Monitoring and incident readiness | SEC-REQ-048 | A | `docs/infrastructure/monitoring.md`; `GET /api/internal/metrics` (new); `Feature/Telegram/BotMetricsTest.php:102,221` (no personal data in a metric); `docs/security/incident.md` | `partly` | `MetricsEndpointTest`; each alert fired once on staging |
| 49 | Dependency audit in CI | SEC-REQ-049 | A | `composer audit` in `.github/workflows/backend.yml`; `pnpm audit --prod` in `.github/workflows/frontend.yml`; `docs/security/audit-exceptions.md`, `docs/security/licences.md` | `partly` | The audit with development tools does not block yet (`cross-spawn` under `eslint`, "Open findings" of the exceptions file); the review of unused packages |
| 50 | Legal readiness before real users | SEC-REQ-050 | A | `docs/legal/privacy-facts.md`, a draft | `product owner` | The signature, the lawyer's answers, the corrected texts |
| 51 | The owner's number (DEC-72) | SEC-REQ-051 | A | `Feature/Owner/PhoneLeakTest.php:44,103,125`; `Feature/Owner/TelescopeRedactionTest.php:97,101`; `Feature/Bot/CabinetContactNoTraceTest.php:42`; `Feature/Notices/NoticeLeakTest.php:163`; `Feature/Owner/RetentionTest.php:66` | `partly` | The log scan over a publish and a `given` answer (`LogLeakTest`) and over `failed_jobs` (`FailedJobLeakTest`) |
| 52 | Owner listing location and photos | SEC-REQ-052 | A | `Feature/Listings/Native/ShownPointLeakTest.php:109,113,126`; `Unit/Owner/ShownPointTest.php:19,46`; `Feature/Owner/PhotoTest.php:43` (no EXIF, no GPS) | `covered` | |
| 53 | Requests between seekers and owners | SEC-REQ-053 | A | `Feature/Requests/RequestErasureTest.php:41`; `Feature/Requests/RequestLeakTest.php:84,110,207`; `Feature/Notices/NoticeLeakTest.php:61`; `Feature/Notices/NoticeErasureTest.php:18` | `partly` | The relay payload: WP-87 is not built |

## Count

| State | Rows |
|---|---|
| `covered` | 16 |
| `partly` | 28 |
| `owed` | 2 |
| `production track` | 2 |
| `product owner` | 1 |
| `n/a` | 4 |
| **Total** | **53** |

## Gaps to look at first

1. **No scheduler on the servers.** `docs/infrastructure/deployment.md` and `docs/infrastructure/monitoring.md` say that no `schedule:run` runs there. Every retention rule, the token prune, `telegram:health` and the hourly prune of ad clicks depend on it. Telescope is the exception: its own timer prunes after 24 hours, the application's rule says 48.
2. **nginx and the applications send different headers.** This is read from `infra/`; the servers may differ.
   - `infra/production/nginx/app.homi.conf:34` and `infra/staging/nginx/app.staging.homi.conf:34` send `X-Frame-Options "SAMEORIGIN"`. The specification asks for none, and `frontend/app/proxy.ts:28` leaves it out because Telegram Web shows the app in a frame. What browsers do with both headers was not tested.
   - `infra/production/nginx/homi.conf:45-46` adds `X-Frame-Options "SAMEORIGIN"` and a second `Referrer-Policy` to a landing that sends its own `no-referrer`.
3. **Tokens in access logs.** No file in `infra/` has a location or a log rule for `/call/` or `/go/`, and the log format is the default one, with path and query. A live call token and `fbclid` would be logged. `backend/routes/pages.php` expects nginx to leave the `/call/` token out; WP-63 asks the same for `/go/`.
4. **Telescope is on by default.** `TELESCOPE_ENABLED` is not in `backend/.env.example`, and `backend/config/telescope.php` falls back to `true`. Both servers record everything while in development (`docs/infrastructure/deployment.md` "Dashboards").
5. **A new bot token does not end sessions.** The Mini App's tokens are Sanctum rows that live 24 hours, whatever the bot token is (`docs/security/incident.md`).
6. **A used-up contact day can start again.** DEC-117 closes the contact day of a person who erased the data and came back the same day (`exhaustToday()`, mark `e`). `ContactDisclosure::settle()` writes the day back without that mark (`backend/app/Services/Listings/ContactDisclosure.php:149`). On such a day one path reaches that line: the number of an owner listing whose request the owner accepted (`backend/app/Services/Listings/ContactService.php:99-104`). After it the person has the whole soft limit again. Read from the code, not reproduced. It matters only while the quota is on.

## Owed tests

The files under `Feature/Security/`, `SearchFiltersBoundaryTest` and `security.spec.ts` do not exist; for the others the right column says what is there. "Near it" names what covers a part under another name.

| Test | Near it today |
|---|---|
| `Feature/Security/AuthStatusMatrixTest` | `ApiExceptionRenderingTest`, `AccessMiddlewareTest`, `IdorMatrixTest` |
| `Feature/Security/RateLimitMatrixTest` | `Feature/Api/V1/RateLimitTest.php` and the tests of `docs/security/rate-limits.md` |
| `Feature/Security/CorsTest` | nothing |
| `Feature/Security/LogLeakTest` | `SignInRedactionTest`, `PhoneLeakTest`, `RequestLeakTest`, `NoticeLeakTest`, `UserQueryNoTraceTest`: each its own flow |
| `Feature/Security/FailedJobLeakTest` | `NoticeLeakTest:61` for the notices |
| `Feature/Security/TelescopeHiddenParametersTest` | `SignInRedactionTest:189,196`, `Owner/TelescopeRedactionTest:97`, `RequestLeakTest:243`, `WebhookTelescopeTest`, `BotTelescopeTest`, `LegacyTelescopeTest`, `PostHogTelescopeTest`: most of it exists |
| `Feature/Security/SchemaMinimisationTest` | `Feature/Bot/PrivacyPromisesTest.php:65` for the erasable tables |
| `Feature/Security/MetricsEndpointTest` | nothing; `Feature/Telegram/BotMetricsTest.php:102,221` covers the labels |
| `Feature/Security/SecurityCheckCommandTest` | nothing |
| `Arch/SearchFiltersBoundaryTest` | nothing |
| `frontend/app/e2e/security.spec.ts` | `session.spec.ts`, `modes.spec.ts`, `csp.spec.ts`, `analytics.spec.ts` |
| `frontend/landing/e2e/csp.spec.ts`, additions | the file exists; an injected script and a foreign image are missing |
| The `/pulse` case of `Feature/Http/DashboardAccessTest.php` | the file exists |
| The missing rows of `Feature/Api/V1/IdorMatrixTest.php` | the file exists, with 19 placeholders |
| A test through every log channel for `RedactSecrets` | nothing |

### WP-63 (Meta ads)

`docs/migration/wave-1/WP-63-meta-ads.md` ("Tests") leaves its eight tests and the pass of the `security-reviewer` agent to WP-70. All are owed before `META_ADS_ENABLED` is on anywhere.

| # | Test | Today |
|---|---|---|
| 1 | `AdGoTest` | none |
| 2 | `AdStartTest` | none |
| 3 | `AdFirstRadarTest` | none |
| 4 | `SendMetaConversionTest` | none |
| 5 | The registry tests and `AdClickPruneTest` | the registry tests read every table, and `ErasureServiceTest.php:95` counts one erased click (inside the case of line 84); `AdClickPruneTest` is missing |
| 6 | `ReferenceContractTest`: `meta_ads` follows the switch | only the type of the field, in `backend/tests/Support/ContractShapes.php` |
| 7 | The ads section on the landing and in the bot | `frontend/landing/tests/pages.test.tsx` renders the page with `metaAds={false}` only |
| 8 | Log redaction: no `fbclid`, address or token in a log line, no Telescope entry for `/go/` | none |
| | Security review of the diff | not done |
