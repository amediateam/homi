# Security checklist (WP-70)

The 53 requirements of `docs/migration/wave-1/WP-70-hardening.md` ("Security checklist"), each with the check in this repository that proves it. Written on 2026-12-24 by reading the code and the tests, and brought up to date the same day when the owed tests were written and run, and on 2026-12-25 after the merges #283 to #302.

- **Status** is the specification's: A = applies as written, C = applies in a changed form, N = not applicable.
- **State** is one of:
  - `covered`: a test exists and covers the check;
  - `partly`: some of the check has a test; the row says what is missing;
  - `owed`: no test yet;
  - `production track`: it can be checked only on the servers;
  - `product owner`: it waits for the product owner, that is the head of HOMITECH, who also approves the legal texts; no lawyer is asked (DEC-141);
  - `n/a`: not applicable in Wave 1.
- Test paths are under `backend/tests/` unless they start with `frontend/`. The number after a path is the line of the case, or of its first line of data for a data set.
- One rule for mixed rows: if anything can be checked in the repository, the row is `partly` or `covered`, even when a check on the servers is missing too. `production track` is left for the rows with nothing to check here.
- `owed` also stands where only code or configuration exists, without a test.
- **"Closed by #<number>"**: that pull request is on `main` with its tests and a green CI. It is not deployed: both servers still run the release of November. A server file changes the State and the count below only once it is installed and checked there.

## Rows

| # | Requirement | Id | Status | Proof in the repository | State | Missing |
|---|---|---|---|---|---|---|
| 1 | One `initData` verifier | SEC-REQ-001 | C | `Unit/Identity/TelegramInitDataVerifierTest.php:94,109` (changed or added field), `:115` (missing hash), `:170` (another bot's token); `Feature/Api/V1/Auth/TelegramSignInTest.php:95` | `covered` | |
| 2 | `auth_date` window | SEC-REQ-002 | A | `Feature/Api/V1/Auth/TelegramSignInTest.php:114` (`401 auth_expired`); `Feature/Identity/TelegramInitDataVerifierBindingTest.php:39` (value from the environment) | `covered` | |
| 3 | Replay containment of `initData` | SEC-REQ-003 | C | `Feature/Api/V1/Auth/TelegramSignInTest.php:122,139,187`; `Feature/Api/V1/Auth/SignInRedactionTest.php:93` (log), `:229` (session); `frontend/app/e2e/launch.spec.ts:11` (address); `frontend/app/e2e/analytics.spec.ts:88` (PostHog); `frontend/app/e2e/security.spec.ts:93` (one pass through the app: no storage, no address, no request but the session exchange) | `covered` | The specification's "only sign-in" is out of date: `POST /no-access` and `POST /listings/{number}/contact-request` carry it too |
| 4 | Tokens through Sanctum | SEC-REQ-004 | C | `Feature/Identity/TokenIssuerTest.php:15` (abilities, one day), `:43` (the oldest goes at the sixth), `:77` (no media right), `:86` (expired); `Feature/Security/AuthStatusMatrixTest.php:122,132,143,167` | `covered` | |
| 5 | Status semantics | SEC-REQ-005 | C | `Feature/Http/ApiExceptionRenderingTest.php:46,54,62,178`; `Feature/Access/AccessMiddlewareTest.php:93,120`; `Feature/Api/V1/IdorMatrixTest.php` (`401` without a token and `403` for a blocked user on every bearer route); `Feature/Security/AuthStatusMatrixTest.php` (nine states of the token over the route groups) | `covered` | |
| 6 | Access gate everywhere | SEC-REQ-006 | A | `Feature/Http/ApiRoutesTest.php:124` (walks the routes); `Feature/Access/AccessMiddlewareTest.php:54,65`; `Feature/Bot/UpdateRouterTest.php:383` (bot, blocked user and pause) | `covered` | |
| 7 | Token never persisted in the client | SEC-REQ-007 | C | `frontend/app/tests/session/route.test.ts:54` (cookie attributes); `frontend/app/e2e/session.spec.ts:10,49`; `frontend/app/e2e/modes.spec.ts:19,28,42` (the guard finds a planted token) | `covered` | |
| 8 | Webhook authenticity | SEC-REQ-008 | A | `Feature/Bot/WebhookAuthenticityTest.php:43,51,70,107,119,158`; `Feature/Support/SupportWebhookTest.php:38,62` | `partly` | The probe of `hook.*` from outside (production track) |
| 9 | `update_id` idempotency | SEC-REQ-009 | A | `Feature/Bot/WebhookLedgerTest.php:59,76,153`; `Pgsql/WebhookLedgerRaceTest.php:17` | `covered` | |
| 10 | Fast acknowledgement, per-user bot limits | SEC-REQ-010 | A | `Feature/Bot/WebhookLedgerTest.php:42` (stores, answers, queues); `Feature/Bot/UpdateRouterTest.php:398,416,431,460`; `Feature/Telegram/BotMetricsTest.php:317` (the time is recorded) | `partly` | The acknowledgement time: the histogram `webhook_ack_seconds` is on `main` (#290), no value has been measured |
| 11 | Bot authorisation by `from.id` | SEC-REQ-011 | A | `Feature/Bot/BotForgeryTest.php:238` (every operation has a row), `:350` (foreign ids); `Feature/Bot/ModerationCallbackTest.php:53,72` | `covered` | |
| 12 | Custody of the bot token | SEC-REQ-012 | C | `docs/security/secrets.md` | `production track` | The production token is not on the server yet. The rotation steps are written only in part, see that file; the end of the sessions is on `main` (#290, `Feature/Security/EndSessionsCommandTest.php`) |
| 13 | Token and secrets never logged | SEC-REQ-013 | A | `Feature/Telegram/TelegramClientTest.php:219,266,324,366,391,489`; `Feature/Telegram/TelegramExceptionMappingTest.php`; `Feature/Sources/Legacy/LegacyClientTest.php`; `Feature/Bot/WebhookLedgerTest.php:214`; `Feature/Security/RedactionTest.php:123,139,154` (every log channel); `Feature/Security/LogLeakTest.php`; `Feature/Security/FailedJobLeakTest.php:78,99,122` (every queued class, at each of its queries) | `covered` | `emergency` and the log watcher of Telescope stand outside the redaction |
| 14 | Owner-scoped resolution | SEC-REQ-014 | A | `Feature/Api/V1/IdorMatrixTest.php` (59 bearer routes: 54 real rows, 5 media rows); `Feature/Api/V1/Owner/OwnerIdorMatrixTest.php:39,65,72,80`; `Feature/Api/V1/Owner/RequestIdorTest.php:38,48,61,76`; `Feature/Bot/BotForgeryTest.php:350` | `covered` | |
| 15 | Idempotent, race-safe writes | SEC-REQ-015 | A | `Pgsql/PersonalRaceTest.php`, `Pgsql/RadarConcurrencyTest.php`, `Pgsql/DeliveryRaceTest.php`, `Pgsql/ListingRowsRaceTest.php`, `Pgsql/SettingsRaceTest.php`; the step "Tests on PostgreSQL (pgsql group)" of `.github/workflows/backend.yml` | `covered` | |
| 16 | Media ownership | SEC-REQ-016 | A | `Feature/Media/MediaOwnershipTest.php:112,127,142,277`; `Feature/Media/PrivateMediaAccessTest.php`; the media rows of `IdorMatrixTest` | `covered` | |
| 17 | One filter normaliser | SEC-REQ-017 | A | `Feature/Search/SearchFiltersNormaliserTest.php`; `Arch/SearchFiltersBoundaryTest.php` (who may call `fromNormalised()`, by file and count; `new SearchFilters` nowhere) | `covered` | Stored values are read through `SearchFilters::fromNormalised()`, which the test allows in 13 listed files |
| 18 | Safe labels and display strings | SEC-REQ-018 | C | `Unit/Sources/Legacy/MapPointsTranslatorTest.php:40`; `Unit/Sources/Legacy/HostileTextTest.php` (hostile strings through the translators of the preview, the card, the reference data and the landing: a text stays as sent, an address or a list value is refused); `frontend/app/tests/map/leafletIcons.test.ts`; `frontend/app/e2e/map-leaflet.spec.ts` (labels with markup on the Leaflet map) | `partly` | The same strings shown in the feed, the listing and the GL map |
| 19 | Server-emitted addresses allow-listed | SEC-REQ-019 | A | `Unit/Listings/PhotoUrlRewriterTest.php:28` (photos: foreign host, `http:`); `Feature/Api/V1/Listings/ContactTest.php:177` (call link: `javascript:`, `http:`, foreign host); `Unit/Listings/LinkGuardTest.php:21` (post links: `http:`, `tel:`, `javascript:`, `data:`); `frontend/app/tests/telegram/links.test.ts:37` (the client refuses `javascript:` and hosts off its list) | `partly` | `LinkGuard` keeps an `https` link to any host by design (`LinkGuardTest.php:16`), so only the client's list stops a foreign host |
| 20 | Bot output encoding | SEC-REQ-020 | A | `Feature/Bot/BotInjectionTest.php:169,422`; `Feature/Telegram/HtmlTest.php:42,94`; `Arch/TelegramArchTest.php:43` | `covered` | |
| 21 | Web output as text | SEC-REQ-021 | A | The ESLint rule against `dangerouslySetInnerHTML` in `frontend/{app,landing,arm}/eslint.config.mjs`, for all code of the three apps, run by the lint step of `.github/workflows/frontend.yml`; the stricter rule for the maps in the same file of the app | `covered` | Four files are excepted, each for a constant string: `frontend/app/app/[locale]/layout.tsx`, `frontend/landing/app/[locale]/layout.tsx`, `JsonLd.tsx`, `LangHint.tsx` |
| 22 | Telemetry input limits | SEC-REQ-022 | A | `Feature/Analytics/EventsTest.php:99` (unknown name), `:131` (9 KB → `413`), `:139` (61st event), `:169`; `Feature/Analytics/ActionLoggerCatalogueTest.php` | `covered` | |
| 23 | Photo ingestion rules | SEC-REQ-023 | N | HOMI fetches no photos in Wave 1. `infra/production/minio-host/nginx/cdn.homi.conf` proxies to one fixed host. The proxies `/lm` and `/ls` are not in `infra/`. | `n/a` | |
| 24 | Signed legacy media route | SEC-REQ-024 | N | | `n/a` | |
| 25 | Erasure-compatible photo storage | SEC-REQ-025 | C | Nothing to read: the proxies `/lm` and `/ls` are not in `infra/` | `production track` | The cache lifetime of both, at most 24 hours |
| 26 | Call page and tokens | SEC-REQ-026 | C | `Feature/Listings/CallLinkServiceTest.php:50,70,96,115`; `Feature/Listings/CallPageTest.php:71,150,192`; `Feature/Analytics/ContactDisclosureLogTest.php:45`; `frontend/app/e2e/listing-contact.spec.ts:143`; `Feature/Security/LogLeakTest.php:215`; `scripts/security/scan-logs.sh` finds a call token | `partly` | The access log of `/call/*`: the vhosts of `main` (#298) write none, not installed. Proof on the server: step B9 of "First deploy of Wave 1" counts no line with `/call/`, and `scan-logs.sh` finds nothing |
| 27 | Limiters | SEC-REQ-027 | A | `Feature/Api/V1/RateLimitTest.php:51,98,109,125`; `Feature/Http/TrustedProxyTest.php:23,40`; the tests named in `docs/security/rate-limits.md`; `Feature/Security/RateLimitMatrixTest.php:151,280` (every limiter in use on `/api/v1` has a case) | `covered` | |
| 28 | Phone-disclosure quota | SEC-REQ-028 | C | `Feature/Listings/ContactDisclosureTest.php:67,94,106,213,253` | `covered` | The quota is **off** while `CONTACT_SOFT_LIMIT` and `CONTACT_HARD_LIMIT` are blank. The values are decided, 30 and 60 (DEC-138), and were written into the env of both servers on 2026-12-24; not read back |
| 29 | Outbound Telegram pacing | SEC-REQ-029 | A | `Feature/Delivery/TelegramPacerTest.php:33,48,64,95`; `Feature/Delivery/PaceTelegramSendsTest.php`; `Feature/Delivery/BroadcastTest.php:374` | `partly` | The run with 10 000 recipients: not found |
| 30 | CSP for the unchanged legacy Mini App | SEC-REQ-030 | N | | `n/a` | |
| 31 | CSP for the Mini App and the landing | SEC-REQ-031 | A | `frontend/app/e2e/csp.spec.ts:26,52`; `frontend/app/tests/security/csp.test.ts`; `frontend/landing/e2e/csp.spec.ts:19,41`; `frontend/landing/tests/security-headers.test.ts`; `frontend/app/e2e/security.spec.ts:93,163` (the whole pass without a violation; a foreign image and request refused); `frontend/landing/e2e/csp.spec.ts:54` | `covered` | The landing's policy allows `'unsafe-inline'` scripts (ADR-0023), so an inline script is **not** blocked there; a foreign one is |
| 32 | CORS with explicit origins | SEC-REQ-032 | A | `backend/config/cors.php` (origins from `CORS_ALLOWED_ORIGINS`); `Feature/Security/CorsTest.php:69,78,91,100,121` | `covered` | |
| 33 | Headers on every host | SEC-REQ-033 | A | The applications' own headers: `frontend/landing/tests/security-headers.test.ts`, `frontend/app/tests/security/csp.test.ts`; the nginx copies in `infra/{staging,production}/nginx/` | `partly` | A run of `scripts/security/check-headers.sh` on the hosts: it was tried on a local mock only. The conflicts of "Gaps", 2 are closed in the nginx files of `main` (#298), which are not installed: until then it is expected to fail on the servers |
| 34 | Secret inventory per environment | SEC-REQ-034 | A | `docs/security/secrets.md`; `php artisan security:check`; `Feature/Security/SecurityCheckCommandTest.php:16,25,107` (since #290 also the mail, storage and Reverb secrets, `:51-60`) | `partly` | A run on both servers |
| 35 | Secret scanning | SEC-REQ-035 | A | `scripts/security/scan-secrets.sh`: the commits of a pull request and every tracked file (`.github/workflows/tooling.yml`), the client bundles (`.github/workflows/frontend.yml`); `scripts/security/test_scans.py` (planted secrets fail the tree, commit, bundle and log scans) | `covered` | The hook for a developer's machine: `docs/security/pre-commit.md` |
| 36 | Minimisation per field | SEC-REQ-036 | C | `Feature/Bot/PrivacyPromisesTest.php:49,65` (no name, phone, username or contact column in an erasable table but the named exceptions); `Feature/Contract/DriverParityTest.php:208`; `Feature/Listings/Native/NativeCardTest.php:128`; `frontend/app/e2e/listing-contact.spec.ts:143`; `Feature/Security/SchemaMinimisationTest.php:41,48,60` (every table) | `covered` | `users.name` and `users.email` of the starter kit exist and stay empty |
| 37 | Raw updates encrypted and redacted | SEC-REQ-037 | A | `Feature/Bot/UpdateLedgerPrivacyTest.php:67,100,118,149`; `Unit/Telegram/UpdateRedactorTest.php:129,277`; `Feature/Bot/WebhookTelescopeTest.php:27` | `partly` | One staging row decrypted (production track) |
| 38 | Retention, scheduled and tested | SEC-REQ-038 | C | `Feature/Privacy/RetentionRegistryTest.php:14,18,36`; `Feature/Privacy/PurgeOperationalDataTest.php:26,37,141`; `Feature/Bot/UpdateLedgerPrivacyTest.php:168`; `Feature/Owner/RetentionTest.php:66,92`; `Feature/Requests/RequestTextsRetentionTest.php:36`; `Feature/Support/SupportPrivacyTest.php:122`; `Pgsql/ActionLogPartitionTest.php`; `Feature/Ads/AdClickPruneTest.php:29,42,52` | `partly` | A **scheduler on the servers**, see "Gaps", 1; the 14-day rotation of the web logs is installed on the web host since 2026-12-24, the media host's own was not read; backups live up to 21 days, not 14 |
| 39 | Deletion on request | SEC-REQ-039 | A | `Feature/Privacy/ErasureServiceTest.php:84` (scan of the whole database); `Feature/Privacy/ErasureRegistryTest.php:17`; `Feature/Privacy/ErasureReplayTest.php:36`; `Feature/Bot/PrivacyDeleteTest.php`; `Pgsql/ErasureRaceTest.php` | `partly` | A restore drill that replays one erasure (production track) |
| 40 | Rights of listing authors | SEC-REQ-040 | C | `Feature/Delivery/TakedownTest.php:42,51,63`; `Feature/Delivery/TakedownReachTest.php:66,238`; `Pgsql/Landing/LandingTakedownTest.php:8` | `partly` | The staging drill of one withdrawn listing (production track) |
| 41 | Handling of the legacy dump | SEC-REQ-041 | N | | `n/a` | |
| 42 | Masking before any LLM call | SEC-REQ-042 | A | `Unit/Parsing/PiiMaskerTest.php:36,85`; `Feature/Parsing/LlmGatewayTest.php:178,418` | `covered` | Voice goes out as recorded, by decision |
| 43 | Prompt-injection containment | SEC-REQ-043 | A | `Feature/Parsing/LlmGatewayTest.php:188,198,215,436`; `Arch/LlmBoundaryTest.php:70` | `covered` | |
| 44 | LLM quotas and audit | SEC-REQ-044 | A | `Feature/Parsing/LlmGatewayTest.php:266` (daily cap), `:305` (call row without text), `:458,497,513` | `covered` | A blank cap means 5 USD a day |
| 45 | No public suspicion labels | SEC-REQ-045 | A | `Feature/Owner/ModerationTest.php`, `Feature/Owner/PublishTest.php`, `Feature/Personal/VoteThresholdTest.php`, `Feature/Bot/Card/NativeCardVoteTest.php` | `covered` | The labels were read on 2026-12-24: none accuses a person. The API told an owner the automatic reason of a hold: closed by #285 (C6) |
| 46 | Operator access | SEC-REQ-046 | C | `Feature/Http/DashboardAccessTest.php:10,32,55`; `Feature/Delivery/BroadcastTest.php:135,154`; `Pgsql/Delivery/OperatorAuditTest.php`; `Pgsql/Owner/ModerationAuditTest.php`; `Feature/Http/DashboardAccessTest.php:74` (`/pulse`) | `partly` | The three paths from outside (production track) |
| 47 | Logging without personal data | SEC-REQ-047 | A | `Feature/Api/V1/Auth/SignInRedactionTest.php:93`; `Feature/Bot/UpdateRouterTest.php:646`; `Feature/Owner/PhoneLeakTest.php:125`; `Feature/Requests/RequestLeakTest.php:84`; `Feature/Notices/NoticeLeakTest.php:61`; `Feature/Bot/UserQueryNoTraceTest.php:65`; `Feature/Security/RedactionTest.php`, `LogLeakTest.php`, `FailedJobLeakTest.php` | `partly` | A run of `scripts/security/scan-logs.sh` on server logs (production track) |
| 48 | Monitoring and incident readiness | SEC-REQ-048 | A | `docs/infrastructure/monitoring.md`; `GET /api/internal/metrics`; `Feature/Telegram/BotMetricsTest.php:102,221` (no personal data in a metric); `docs/security/incident.md`; `Feature/Security/MetricsEndpointTest.php:65,125,185,218` | `partly` | Each alert fired once on staging. The new rules are on `main` (#298) and read the metrics of #290 too; they are not loaded, and nothing collects the metrics yet |
| 49 | Dependency audit in CI | SEC-REQ-049 | A | `composer audit` in `.github/workflows/backend.yml`; `pnpm audit` in `.github/workflows/frontend.yml`; `docs/security/audit-exceptions.md`, `docs/security/licences.md` | `covered` | The review of unused packages: `docs/security/unused-packages.md`; nothing is removed (DEC-150) |
| 50 | Legal readiness before real users | SEC-REQ-050 | A | `docs/legal/privacy-facts.md`, with the signature rows | `product owner` | The Russian texts were approved by the head of HOMITECH on 2026-12-24 and 2026-12-25 (DEC-141, DEC-153). Owed: the reading of the Uzbek text, and the publication, which waits for the deploy and the look at the media host's log rotation. The servers stand outside Uzbekistan and the launch goes ahead so (DEC-140) |
| 51 | The owner's number (DEC-72) | SEC-REQ-051 | A | `Feature/Owner/PhoneLeakTest.php:44,103,125`; `Feature/Owner/TelescopeRedactionTest.php:97,101`; `Feature/Bot/CabinetContactNoTraceTest.php:42`; `Feature/Notices/NoticeLeakTest.php:163`; `Feature/Owner/RetentionTest.php:66`; `Feature/Security/LogLeakTest.php:180,197,215`; `Feature/Security/FailedJobLeakTest.php:78` | `covered` | |
| 52 | Owner listing location and photos | SEC-REQ-052 | A | `Feature/Listings/Native/ShownPointLeakTest.php:109,113,126`; `Unit/Owner/ShownPointTest.php:19,46`; `Feature/Owner/PhotoTest.php:43` (no EXIF, no GPS) | `covered` | |
| 53 | Requests between seekers and owners | SEC-REQ-053 | A | `Feature/Requests/RequestErasureTest.php:41`; `Feature/Requests/RequestLeakTest.php:84,110,207`; `Feature/Notices/NoticeLeakTest.php:61`; `Feature/Notices/NoticeErasureTest.php:18` | `partly` | The relay payload: WP-87 is not built, and it is in the launch (DEC-139). The review of 2026-12-24 found the built part sound but for two low points (below, C4 and C5), closed by #285 |

## Count

| State | Rows |
|---|---|
| `covered` | 30 |
| `partly` | 16 |
| `owed` | 0 |
| `production track` | 2 |
| `product owner` | 1 |
| `n/a` | 4 |
| **Total** | **53** |

## Gaps to look at first

1. **No scheduler on the servers.** No `schedule:run` runs there. Every retention rule, the token prune, `telegram:health` and the hourly prune of ad clicks depend on it. Telescope is the exception: its own timer prunes after 24 hours, the application's rule says 48. The timers of both environments are installed since 2026-12-24 and not enabled (step B7 of "First deploy of Wave 1"); closed when `launch:check` row 8 passes on the server.
2. **nginx and the applications send different headers.** Closed in `infra/` on `main` (#298); the servers still have the vhosts from before it (step B1). What those send was read from the old files of `infra/`, not on the servers.
   - The old vhosts of the Mini App send `X-Frame-Options "SAMEORIGIN"`. The specification asks for none, and `frontend/app/proxy.ts:28` leaves it out because Telegram Web shows the app in a frame. What browsers do with both headers was not tested. `app.homi.conf` and `app.staging.homi.conf` of `main` send none.
   - The old vhost of the landing adds `X-Frame-Options "SAMEORIGIN"` and a second `Referrer-Policy` to a landing that sends its own `no-referrer`. `homi.conf` of `main` adds neither, so the application's own headers are the only ones.
   - Closed when `scripts/security/check-headers.sh <environment>` exits 0 on each server.
3. **Tokens in access logs.** The vhosts from before #298, which the servers still have (read in `infra/`, not on the servers), have no location and no log rule for `/call/` or `/go/`, and their log format is the default one, with path and query. A live call token and `fbclid` would be logged. `backend/routes/pages.php` expects nginx to leave the `/call/` token out; WP-63 asks the same for `/go/`. The vhosts of `main` (#298) write no log for either location and leave the query out of the other lines; not installed (step B1). Lines written before that stay until they are rotated.
4. **Telescope is on by default.** `backend/config/telescope.php` falls back to `true`, and so does `backend/.env.example`, which names `TELESCOPE_ENABLED` since #291. Both servers recorded everything until 2026-12-24 (`docs/infrastructure/deployment.md` "Dashboards"). Step B2 then wrote `TELESCOPE_RECORD_ALL=false` on both and `TELESCOPE_ENABLED=false` on production; neither was read back and the effect was not checked. Closed when `security:check` on production does not name it.
5. **A new bot token does not end sessions.** The Mini App's tokens are Sanctum rows that live 24 hours, whatever the bot token is (`docs/security/incident.md`). Closed by #290: `php artisan security:end-sessions --reason=<text>`, to be run once the new token is in place; `Feature/Security/EndSessionsCommandTest.php`. It has not been run on a server.
6. **A used-up contact day could start again: fixed on 2026-12-24 (KI-83).** DEC-117 closes the contact day of a person who erased the data and came back the same day. A number given through an accepted owner request dropped that mark. The mark now stays; `Feature/Listings/ContactDisclosureTest.php`, `Feature/Requests/DisclosureTest.php`.

## Tests of WP-70

All tests of `docs/migration/wave-1/WP-70-hardening.md` ("Tests") exist:

| Row | Test |
|---|---|
| Redaction, leaks | `Feature/Security/{RedactionTest,LogLeakTest,FailedJobLeakTest,TelescopeHiddenParametersTest}.php` |
| Tokens, limits, origins | `Feature/Security/{AuthStatusMatrixTest,RateLimitMatrixTest,CorsTest}.php`; the owner rows of `Feature/Api/V1/IdorMatrixTest.php` |
| Schema, filters | `Feature/Security/SchemaMinimisationTest.php`, `Arch/SearchFiltersBoundaryTest.php` |
| Operations | `Feature/Security/{MetricsEndpointTest,SecurityCheckCommandTest,PerfBurstCommandTest}.php`; the `/pulse` cases of `Feature/Http/DashboardAccessTest.php` |
| Browser | `frontend/app/e2e/security.spec.ts` in cookie and header mode; `frontend/landing/e2e/csp.spec.ts:54` |
| Scans | `scripts/security/test_scans.py` |

Known limits of these tests: the list of jobs that call the Bot API (`LeakJobFactory::BOT_JOBS`) is kept by hand; the payloads of Horizon in Redis are not scanned.

### WP-63 (Meta ads)

The eight tests of `docs/migration/wave-1/WP-63-meta-ads.md` ("Tests"):

| # | Test |
|---|---|
| 1 | `Feature/Ads/AdGoTest.php` |
| 2 | `Feature/Ads/AdStartTest.php` |
| 3 | `Feature/Ads/AdFirstRadarTest.php` |
| 4 | `Feature/Ads/SendMetaConversionTest.php` |
| 5 | `Feature/Ads/AdClickPruneTest.php`; the registry tests read every table |
| 6 | `Feature/Api/V1/ReferenceContractTest.php:82`: `meta_ads` follows the switch and both keys |
| 7 | `Feature/Ads/AdPrivacyTextTest.php` (the bot); `frontend/landing/tests/pages.test.tsx:118` (the landing) |
| 8 | `Feature/Ads/AdLeakTest.php` |

## Security review (2026-12-24)

The `security-reviewer` agent read the diffs of WP-63 and WP-70 (`16e4af43..ff61188b`, `bbc48e83..4a15fc53`): no critical and no high finding, four medium, nine low. The owner cabinet (rows 45 and 51 – 53) had its own review the same day, below.

| # | Severity | Finding | Result |
|---|---|---|---|
| 1 | medium | Message texts in the JSON of an exception's message reached the log: its quotes are escaped there | fixed: the pattern follows any depth of escaping |
| 2 | medium | The `slack` channel wrote exceptions unredacted (not in use) | fixed |
| 3 | medium | `ad_clicks` had no cap over all addresses, and one IPv6 network had unlimited buckets | fixed: 300 a minute together, IPv6 by its /64 |
| 4 | medium | `security:check` passed with `APP_DEBUG=true` on a server | fixed, and `CORS_ALLOWED_ORIGINS` must be explicit `https` origins |
| 5 | low | One account could send Meta many "first radar" events | fixed: one while HOMI holds a click of the user with the event |
| 6 | low | A click link passed on ties the first person's click to the account that starts the bot first, for 7 days | closed by #286: the link lives 1 day (`meta_ads.link_days`), the click itself is still kept 7 days; `Feature/Ads/AdStartTest.php:153,166`. Meta ads are off at the launch |
| 7 | low | A verb no route has answered `405` on the metrics address | fixed |
| 8 | low | `perf:burst` accepted plain `http` for staging | fixed |
| 9 | low | `scan-logs.sh` knew neither ad clicks nor call links | fixed |
| 10 | low | Encoded phones and Sanctum tokens, names and `fbc` passed the redaction | fixed |
| 11 | low | A run of `%2525…` of about 50 KB blanked a whole log line | fixed |
| 12 | low | The landing hides the ads section while the API does not answer | accepted: the ad link is answered by the same backend, so no click is recorded then; the page is read again after 60 seconds |
| 13 | low | A direct push to `main` was not scanned for secrets; the PostGIS image of CI is pinned by its tag | the scan runs on pushes to `main`; the image is open |

The tests found two more: a `HEAD` of the ad link was recorded as a click, and the exception of a failed `EditDigestWithdrawn` or `SendStarterList` kept a chat id in `failed_jobs`. Both are fixed.

## Security review of the owner cabinet (2026-12-24)

The `security-reviewer` agent read the code of WP-80, WP-84, WP-85, WP-86, WP-88 and WP-89 for rows 45 and 51 – 53. It found no way to another person's listing, draft, photo, request or number, and no leak of the true point. It ran no test and looked at no server, no object storage and no Telegram client. The lead checked C1, C2, C3 and C7 in the code before fixing them.

| # | Severity | Finding | Result |
|---|---|---|---|
| C1 | high | Three accounts could take an owner's listing out of the feed for good: the mark «сдано» of the votes outlived the operator's release. After a release from fraud votes, no later fraud votes could hold the listing again | fixed: a release settles the votes on the listing (`VoteService::settleListing()`), new voters can hold it again; `Feature/Owner/ReleaseSettlesVotesTest.php` |
| C1a | high | The same for the realtor mark, which covers every listing with the owner's number, the legacy ones too: the owner badge and the filter «только хозяева» stay lost, and the next publish is held again | fixed by the developer's decision DEC-135: a release takes the mark off the number, and the votes before it count no more; `Feature/Owner/ReleaseSettlesVotesTest.php` |
| C2 | medium | One storage error, or a hold while copies were written, left public photo copies online with no log and no retry | fixed: `DeleteOwnerPhotoFiles` tries again, `owner:sweep-photos` deletes daily what no listing names; `Feature/Owner/PhotoDeletionTest.php`, `Feature/Owner/PublicCopiesTest.php`. The sweep needs the Laravel scheduler on the servers |
| C3 | low | `access:block` leaves the listings of the blocked user public | closed by #285: the block holds the public listings and closes the phone windows; `access:unblock` releases none and names them; `Feature/Access/AccessCommandsTest.php:51,79`, `Pgsql/Owner/OwnerBlockRaceTest.php` |
| C4 | low | A link or an `@name` in a seeker's message reaches the owner in a message of HOMI's own bot | closed by #285: phones, links, e-mails and `@name`s are hidden from the owner, in the bot and in the Mini App; `Feature/Notices/RequestNoticesTest.php:62`, `Unit/Parsing/PiiMaskerTest.php:311`. A name written without `@` is not recognised |
| C5 | low | Erasing the account gives a seeker new requests on the same day and lifts an owner's block of him | closed by #285: after an erasure the owners' blocks are kept 30 days and the day's count of requests until midnight in Tashkent, under a keyed hash (additive migration `erased_seeker_limits`); `Feature/Requests/ErasedSeekerLimitsTest.php`, `Pgsql/Requests/ErasedLimitRaceTest.php`. The operator's block survives as before (DEC-125) |
| C6 | low | `GET /owner/listings` names `check_agent` or `votes_agent` as the reason of a hold; the Mini App does not show it | closed by #285: every hold has the one reason `on_hold` for the owner; `Feature/Owner/ModerationTest.php:288`, `Feature/Api/V1/Owner/OwnerPublishContractTest.php:31`. This changed the contract |
| C7 | low | A listing held at its first publish has a `404` card, but the request method answered `409` | fixed: `404` to everybody but its owner |

**Before `OWNER_CABINET_ENABLED` goes on on production:** both contact limits set (`CONTACT_SOFT_LIMIT`, `CONTACT_HARD_LIMIT`), the Laravel scheduler, and the approved text (DEC-87; the head of HOMITECH approves it, DEC-141). The limits, 30 and 60 (DEC-138), were written into the env of both servers on 2026-12-24, and the scheduler is installed there and not enabled; the sentence on the fingerprint of an owner's number is approved and in the texts (DEC-153); the Russian consent line of the phone step (`own.phoneKept`) was accepted with the owner cabinet's texts on 2026-12-24 (DEC-149, DEC-141); its Uzbek text is read before the launch. For staging with staff accounts (DEC-88) the review found nothing that stands in the way.
