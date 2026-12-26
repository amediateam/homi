# Launch checklist (WP-71)

What must be proven on **production** before Wave 1 is declared launched: the lines of [WP-71](../migration/wave-1/WP-71-launch.md#acceptance-checklist), grouped by who can prove them. "Launch" is a declaration, not a deploy (DEC-45). The decision goes into [the go record](go-record.md).

How to use it:

- **Evidence** stays empty until there is a proof: a link, the date, who. No secret, no phone, no Telegram id in it.
- **State** is what the repository showed on 2026-12-25, after the merges #283 to #302. It is not the state of the servers. Where a document records a server, that document is named.
- **"On `main`"** means merged with a green CI. It says nothing about a deploy or a server: both servers still run the release of November. What was done on them by hand in the night of 2026-12-24 is in the [production notes](../ai/reports/production-notes.md), section 18.
- **"On `<branch>`"** means: written on that branch, not merged.
- Until the launch the development track does the server work, production included (DEC-146). "Production track" below names the kind of work, not who is free to do it.
- Artisan runs on the server as described in [the rollback procedure](rollback.md#1-before-you-start).
- A line that fails goes back to the package that owns it.

## 1. What blocks the launch today

| # | Blocker | Closed when | Recorded in | Lines |
|---|---|---|---|---|
| 1 | `main` needs PHP 8.6. The application host has 8.6.1, CLI and FPM (read on 2026-12-24). HOMI's four vhosts still use the PHP 8.5 socket. The PHP 8.6 pools and the new vhosts are on `main` (#298), not installed. `main` must not be deployed before that | `/up` of the API host answers `200` through the new pool, then the deploy ends with `ok` lines only: steps A3, B1 and B6 of "First deploy of Wave 1" | [deployment](../infrastructure/deployment.md) | all on servers |
| 2 | No Laravel scheduler runs on the servers. Its timers `homi-schedule` and `homi-staging-schedule` are installed since 2026-12-24 and **not enabled**: that is step B7, after the deploy | `launch:check` row 8; the timer is `active` and its journal shows runs a minute apart (step B7) | [monitoring](../infrastructure/monitoring.md), [security checklist](../security/checklist.md#gaps-to-look-at-first) | 1, 10, 12 |
| 3 | The service key of legacy is pending. The request and its owner-cabinet addendum were sent; there is no answer, and one is promised for 2026-12-25. The switch to `legacy` (WP-48 part B) is not done, and the default of all twelve features is `stub`. The new defaults are prepared on `feat/wp-48-server-defaults`, which is merged only after the soak on production | `legacy:ping` answers on production, the soak of WP-48 is recorded, `launch:check` rows 1 to 3 | [decisions of 2026-12-24](../migration/decisions/2026-12-24-developer-answers.md), [queue](../migration/wave-1/README.md), `backend/config/sources.php` | 1, 2, 3, 8, 10, 11, 20 |
| 4 | The privacy texts are approved and not published. The head of HOMITECH approves them, not a lawyer (DEC-141). The Russian texts of the bot and of the landing, as `fix/wp-70-privacy-texts` held them at `92ab443d`, were read and approved on 2026-12-24, with an answer to a person within 10 days. The owner's consent line (`own.phoneKept`, DEC-87) was accepted with the owner cabinet's texts (DEC-149). The signature rows are filled, the texts are on `main` (#287) and carry no "pending legal review" mark. Owed: the reading of the Uzbek text (DEC-149), and what the texts promise must be true first: the code of #285 deployed, web logs rotated after 14 days on every host. The rotation of the web host is installed since 2026-12-24; the media host's own was not read | the three privacy pages on `homi.uz` show the approved text; the media host's own rotation was read (14 days at most) | [privacy facts](../legal/privacy-facts.md#4-signature), [decisions of 2026-12-24](../migration/decisions/2026-12-24-developer-answers.md) | 11, 12 |
| 5 | The review of the owner cabinet left conditions for production: both contact limits, the scheduler (blocker 2) and the approved text (blocker 4), whose missing sentence on the fingerprint of an owner's number was approved and added on 2026-12-25 (DEC-153). The limits are decided, `CONTACT_SOFT_LIMIT=30` and `CONTACT_HARD_LIMIT=60` (DEC-138), and were written into the env of both servers on 2026-12-24 (step B2); the code that reads them is not deployed | with the cabinet on, `security:check` names neither key. It proves that a number is there, not which one: somebody reads both back | [security checklist](../security/checklist.md#security-review-of-the-owner-cabinet-2026-12-24) | 12, item 9 of section 6 |
| 6 | **Closed on 2026-12-24:** PostGIS is installed in both databases, after a backup of each. The deploy itself would stop without it: the migrations of WP-84 create geography columns whatever the cabinet's switch says ([`25` §5, gate 4](../migration/25-wave-1-plan.md)) | `select postgis_version()` answers in `homi_db` (step B5) | [deployment](../infrastructure/deployment.md), "PostgreSQL extensions" | all on servers; item 9 of section 6 |
| 7 | WP-66 (the `rich` card style) is on `main` (#288) and switched off (`BOT_RICH_CARDS`); the Mini App hides the choice while it is off. The pass on real devices is owed, and the launch does not need it. WP-87 waits for the operator, and the launch does need that (DEC-139): line 20 | the device pass of WP-66 is recorded; line 20 | [queue](../migration/wave-1/README.md) | 19, 20 |
| 8 | Telescope must be off on production before real users. Both servers recorded every request until 2026-12-24; step B2 then wrote `TELESCOPE_RECORD_ALL=false` on both and `TELESCOPE_ENABLED=false` on production. Neither was read back, and the effect was not checked | `security:check` on production, after the deploy, does not name `TELESCOPE_ENABLED` | [deployment](../infrastructure/deployment.md), [security checklist](../security/checklist.md#gaps-to-look-at-first) | 12 |
| 9 | The landing's build stops on staging and production without `frontend/landing/public/img/qr-<bot>.svg` (`lib/landing/qrAsset.ts`): both files are on `main` (#295), and no server has built it yet. `https://app.<domain>/` answers a redirect to a locale, not `200`: `homi-deploy` and the blackbox probe are corrected on `main` (#298); the probe on the server is changed right after each deploy (step C3) | the deploy builds the landing and ends with `https://app.<domain>/ → 307`; the probe on the server asks for `/ru`; the QR code of the page, scanned with a phone, opens the bot of that environment | [WP-61](../migration/wave-1/WP-61-landing-pages.md), `infra/production/bin/homi-deploy` | all on servers |
| 10 | The tokens of both bots, production `@homiuzbot` and staging `@shaharbot` (DEC-144), are not in the servers' `.env` yet; the deploy (step B6) waits for them | `telegram:health` exits 0 on each server, and `/start` is answered by the bot of that environment | [decisions of 2026-12-24](../migration/decisions/2026-12-24-developer-answers.md) | 1, 5, 8 |
| 11 | The two public keys of HOMI's PostHog account (EU, one project for staging and one for production, DEC-148) are owed | an event of a test account shows in the project of that environment, and its address carries origin and path only | [WP-32](../migration/wave-1/WP-32-analytics-errors.md) | 12; the client modes of line 8 |
| 12 | The numeric Telegram id of the one person on duty (support, moderation, watch; DEC-143) is owed. Without it nobody receives the operator notices of the cabinet and nobody sees the details of `/ping` | `OWNER_MODERATOR_IDS` and `TELEGRAM_ADMIN_USER_IDS` are set: `/ping` shows its details to that account, and publishing a test listing brings the message with «Снять» | [decisions of 2026-12-24](../migration/decisions/2026-12-24-developer-answers.md) | 12, item 9 of section 6 |
| 13 | HOMI's own map file is not hosted. The search map draws the tiles of openstreetmap.org until then, and `25` §3.8 allows that only before the launch. `MAP_TILES_URL` (#291) and the way to build and host the file (#299) are on `main` | `GET /api/v1/reference` answers `map.tiles_url`; the map of the Mini App draws with it and asks no `tile.openstreetmap.org`. The file's host, the CDN, must stand in `CSP_TILE_HOSTS` of the Mini App (step B3) | [`25` §3.8](../migration/25-wave-1-plan.md), [cdn](../infrastructure/cdn.md) | 8 |
| 14 | The logo exists and its file is not handed over. The landing and the bot's profile show placeholders until the artwork is made from it | the images of the landing and the picture of the bot, looked at on production | [WP-61](../migration/wave-1/WP-61-landing-pages.md) | 5, 11 |
| 15 | The support account `@homisupport` (DEC-142) shows nowhere yet: `TELEGRAM_SUPPORT_USERNAME` of the backend and `NEXT_PUBLIC_SUPPORT_USERNAME` of the landing were written on both servers on 2026-12-24 (steps B2, B3) and take effect with the deploy | the support links of the bot, the Mini App and the landing's footer each open `https://t.me/homisupport` | [decisions of 2026-12-24](../migration/decisions/2026-12-24-developer-answers.md) | 11, 12 |

Without the service key the launch is not declared and no announcement is sent (DEC-42, RK-28).

**No date is set.** The launch is declared when this checklist is green (DEC-152). Off on the day of the launch, by decision: Meta ads, the support bot of WP-59, the `rich` card, the language model and voice.

## 2. This repository

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 13 | `make ci-backend` and `make ci-frontend` are green on `main`. The audit describes the pinned legacy release. No release-intake row is older than a week | the CI runs of the deployed commit; [baseline](../migration/wave-1/baseline.md#intake-log); the queue | the pin is `index-cC-e-lty`, read on 2026-12-25; the landing pin is `d82e3a08283c`. CI was green on `main` on 2026-12-24 (UTC): backend and tooling at `17f35020`, frontend at `f12fab04`, its last run. The deployed commit has to be checked again | |
| 14 | No behaviour flag is on, or each one that is on has a named approval | the bot: `launch:check` row 11. The Mini App and the landing: read `frontend/app/lib/flags.ts` and `frontend/landing/lib/flags.ts` at the deployed commit | bot: all off. Landing: all off. **Mini App: five are on by default** (DEC-58), listed in [the go record](go-record.md#3-flags-that-are-on). The approver is the head of HOMITECH; the approval is owed | |
| 14a | The GitHub repository is private again. It is public today, against [ADR-0010](../architecture/decisions/0010-git-workflow-conventions.md): anybody reads the code, the server addresses and the security reports | `gh repo view --json visibility` answers `PRIVATE` | **public** on 2026-12-25. The developer left it open for now and closes it later («пусть открытий будет потом закроем»). No secret was found in the published history by its shape; copies made before the change stay | |
| 18 | **After the declaration:** the watch log has an entry for each of the 14 days, and the closing review is written | [watch log](watch-log.md) | empty | |
| 19 | **Closes with line 18, not before the declaration** (WP-71 itself is `DONE` only after the 14 days): the queue shows every package `DONE`. The session handoff and `HANDOFF.md` say that Wave 1 is finished and what starts Wave 2 | [queue](../migration/wave-1/README.md), [HANDOFF.md](../../HANDOFF.md) | no package is `DONE`; most wait for a deploy | |

## 3. Production track

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 1 | `launch:check` passes on production; its output is attached | `php artisan launch:check`; approved flags with `--approved=devNNN` | cannot pass: blockers 2 and 3; the owner cabinet with its boundaries (row 12); `ACCESS_MODE` (row 13); blocker 15 (row 14) | |
| 2 | The twelve features answer from `legacy`, with empty rules and no `stub`; each method shows the expected driver | `php artisan sources:list`; section 7 | defaults are `stub`. Empty rules need the pull request with the new defaults (`feat/wp-48-server-defaults`), after the soak | |
| 5 | The bot's profile is synced, and the manual items of BotFather are done | `php artisan telegram:profile diff` exits 0 and prints the manual list; [the items](../infrastructure/telegram-webhook.md#bot-profile). Inline mode and groups are switched off by `telegram:profile sync`, not by hand | not recorded as done | |
| 11 | `https://homi.uz` is live in three languages with the privacy page; its buttons open the production bot | open `/`, `/uz/`, `/en/` and the privacy page of each; follow each button | the pages are built (WP-61); the privacy text is approved in Russian and not published (blocker 4) | |
| 12 | The checks of WP-70 pass: security checklist, leak scan of the production logs, alerts armed, restore drill, legal texts approved by the head of HOMITECH (DEC-141) | [security checklist](../security/checklist.md); `php artisan security:check`; `scripts/security/scan-logs.sh <dir>`; `scripts/security/check-headers.sh`; [monitoring](../infrastructure/monitoring.md); [restore](../infrastructure/backup-recovery.md#restore); [signature](../legal/privacy-facts.md#4-signature) | security checklist: 30 covered, 16 partly, 2 production track, 1 product owner, 4 not applicable. One restore drill is recorded, on 2026-11-13, before `privacy:replay-erasures` existed. No scan of server logs is recorded. The new alert rules are on `main` (#298), not loaded (step C2), and nothing collects the application's metrics yet (step C1) | |
| 15 | The three switch drills were rehearsed on staging, with their times | [rollback, section 6](rollback.md#6-drills) | the table is empty | |
| 20 | A request of a seeker on a legacy listing reaches the operator through the relay (WP-87), and the answer comes back to the seeker. In the launch since DEC-139 | the acceptance list of [WP-87](../migration/wave-1/WP-87-request-relay.md#acceptance-checklist): one request on staging with the operator's test account, then one on production, each confirmed by the operator; `LEGACY_RELAY_ENABLED` is on | **not built**: it waits for the operator's answers to points 14 to 21 of [the request](../migration/decisions/2026-11-14-operator-request.md) | |

## 4. Product owner

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 16 | The go record is written and signed by the head of HOMITECH (product owner and developer of the development track, DEC-141) and the developer of the production track | [go record](go-record.md#9-signatures) | empty form | |
| 17 | The announcement is approved, proofread and posted by the operator; or the go record says why it waits and who follows it up | [announcement](announcement.md#1-state) | Russian approved on 2026-12-24 (DEC-149). Uzbek waits for its reading, English is read after the launch. The day is open; the launch does not wait for the post | |

The approval of the legal texts belongs to line 12, the flags to line 14. The product owner here is the head of HOMITECH (DEC-141).

## 5. Inside Telegram

With test accounts only. One person walks the screens (DEC-143). The records are [the pass of the Mini App](../testing/wave-1-telegram-pass.md) and [the pass of the bot](../testing/bot-pass.md). Both were empty on 2026-12-24.

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 3 | The "demo data" marker of the Mini App and the landing, and the notice of the bot's welcome (`bot.welcome.demo_notice`), show nowhere on production | open the Mini App, the landing and `/start` | the marker shows while a method answers from a stub | |
| 4 | `bot.interim_commands` is empty; every command of the menu answers with its real scenario | `launch:check` row 5; each command of the menu in the bot | the key is gone, which passes. The commands were not tried | |
| 6 | The welcome was read in ru, uz and en. It names HOMI and nothing of the old product | `/start` in each language | no old name in the texts of `backend/lang/*/bot.php`; not read on production | |
| 7 | All 64 screens and every bot scenario have a signed checklist (WP-71 still says 48; `25` §14 said 63 until SCR-064 of `index-iUBzVnPW.js`) | `node app/scripts/e2e-coverage.mjs` in `frontend/` for the automatic part; the two pass records for the signatures | nothing signed | |
| 8 | The Mini App was opened from the production bot on iOS, Android, Desktop and Web, with the cookie and in header mode, on legacy data | the table "Runs" of the Mini App's pass | no run | |
| 9 | Radars are on: the Mini App offers them, and `/new` opens the wizard | `launch:check` row 4; both by hand | the radar switches were written as `false` on both servers on 2026-12-24 (step B2). They go on under the conditions of step B12, with the real feed | |
| 10 | An instant card, a digest and a release after quiet hours were each seen on production | date and radar of each | not seen | |

## 6. Definition of done of the wave

[`25` §14](../migration/25-wave-1-plan.md#14-definition-of-done-for-wave-1) has **nine** items. The developers alone cannot waive any of them.

| # | Item | Proof | Lines | Evidence (link, date, who) |
|---|---|---|---|---|
| 1 | Every work package is done | the queue; each pull request with its checklist | 19 | |
| 2 | No method answers from a stub on production | `launch:check` rows 1 to 3; section 7 | 1, 2, 3 | |
| 3 | All 64 screens and all bot scenarios have a signed checklist | the two pass records | 7 | |
| 4 | The Mini App works on iOS, Android, Desktop and Web, in cookie mode and header mode | the pass of WP-33, repeated on production data | 8 | |
| 5 | An instant card, a digest and a quiet-hours release were seen on production; `RADAR_CREATION_ENABLED` is on | date and radar; `launch:check` row 4 | 9, 10 | |
| 6 | The landing is live on `homi.uz`, and its privacy page answers `Q-SEC-021` | the page in three languages; the approval of the head of HOMITECH (DEC-141) | 11, 12 | |
| 7 | The security checks pass; no `initData`, token or phone in logs or analytics | the security checklist; the scan of the logs | 12 | |
| 8 | Both CI gates are green on `main`; the audit describes the pinned release | the CI runs; the baseline | 13 | |
| 9 | The owner cabinet works on production with `OWNER_CABINET_ENABLED` on: a listing of a real owner was seen in the feed, and a request was answered through the bot | the gates of [WP-89](../migration/wave-1/WP-89-bot-requests-switch-on.md#switching-the-cabinet-on-dec-81); the owner's part of [the go record](go-record.md#the-owner-cabinet) | none: the specification of WP-71 has no line for it; `launch:check` row 12 covers the switches and the boundaries. In the launch since DEC-139 | |

## 7. Expected driver of every method on production

Call each method once with a test account and write down `meta.source`.

- Writes change real data: contact, reports and deletions follow the rules of [the bot's pass](../testing/bot-pass.md#how-to-run-and-sign-off).
- The number of a HOMI owner listing answers `native` for the card, the contact and the translation. **To prove `legacy`, take a legacy listing.** DEC-151 allows opening a real author's number on production for this proof, at any time: write down only that a number came, never the number, and call nobody.
- Lists that mix both kinds keep `legacy`.
- A method that answers `204` has no body and no `meta.source`. The status is the proof.

### With a source feature

| Method | Feature | Expected | Seen | Date, who |
|---|---|---|---|---|
| `GET /reference` | `source.reference` | `legacy` | | |
| `GET /cities` | `source.cities` | `legacy` | | |
| `GET /listings` | `source.listings.feed` | `legacy` | | |
| `GET /listings/count` | `source.listings.count` | `legacy` | | |
| `GET /listings/new` | `source.listings.new` | `legacy` | | |
| `GET /listings/flow` | `source.listings.flow` | `legacy` | | |
| `GET /listings/map` | `source.listings.map` | `legacy` | | |
| `GET /listings/{number}` | `source.listings.card` | `legacy` | | |
| `POST /listings/{number}/contact` | `source.listings.contact` | `legacy` | | |
| `POST /listings/{number}/translation` | `source.listings.translation` | `legacy` | | |
| `GET /landing/live` | `source.landing.live` | `legacy` | | |
| `GET /landing/pins` | `source.landing.pins` | `legacy` | | |

### HOMI's own methods

| Method | Expected | Seen | Date, who |
|---|---|---|---|
| `POST /auth/telegram`, `GET /me` | `native` | | |
| `GET` and `PATCH /settings`, `POST /settings/card-sample` | `native` | | |
| `POST /listings/{number}/share` | `native` | | |
| `GET /favorites`, `PUT` and `DELETE /favorites/{number}` | `native` | | |
| `GET /history`; `DELETE /history` | `native`; `204` | | |
| `GET /hidden`; `DELETE /hidden`, `DELETE /hidden/authors/{id}` | `native`; `204` | | |
| `PUT` and `DELETE /hidden/listings/{number}` | `204` | | |
| `PUT` and `DELETE /listings/{number}/blocked-author` | `native`; `204` | | |
| `POST` and `DELETE /listings/{number}/reports` | `native`; `204` | | |
| `POST /surveys/found`, `POST /surveys/found/where` | `204` | | |
| `GET` and `POST /radars`, `PUT`, `PATCH` and `DELETE /radars/{id}`, `POST /radars/{id}/relax` | `native` | | |
| `POST /events`, `POST /no-access` | `204` | | |
| `POST /listings/{number}/contact-request` (a HOMI owner listing) | `native` | | |
| `GET` and `POST /owner/listings`, `GET` and `PATCH /owner/listings/{id}`; `DELETE /owner/listings/{id}` | `native`; `204` | | |
| `POST /owner/listings/{id}/photos`, `PUT …/photos/order`, `DELETE …/photos/{photo}` | `native` | | |
| `PUT /owner/listings/{id}/contact-mode`, `POST …/phone-request`, `POST …/publish`, `PUT …/status` | `native` | | |
| `GET /owner/listings/{id}/requests`, `POST /owner/requests/{id}/answer` | `native` | | |
| `GET /owner/place`, `GET /owner/demand`; `PUT /owner/waitlist` | `native`; `204` | | |

The media methods (`/media*`) answer `native`, their `DELETE` answers `204`.

## 8. The rows of `launch:check`

| Row | Name |
|---|---|
| 1 | source flags |
| 2 | driver binding |
| 3 | legacy API; asked only while a reference or listing feature names `legacy` or has a rule that cannot be read (WP-100) |
| 4 | radar switches |
| 5 | bot interim list |
| 6 | bot profile |
| 7 | webhook |
| 8 | scheduler and queues |
| 9 | secrets |
| 10 | safety switches |
| 11 | bot behaviour flags |
| 12 | owner cabinet: `OWNER_CABINET_ENABLED` and `OWNER_LISTINGS_PUBLIC` are on, the country and every city of the reference have a boundary |
| 13 | access gate: `ACCESS_MODE` is `open`, `ACCESS_PAUSED` is off, the seats are not 0 |
| 14 | support contact: `TELEGRAM_SUPPORT_USERNAME` is set. It also prints whether HOMI's own map file is named, as a state: a missing one does not fail the row, although blocker 13 stays |

What each one asks is described in `backend/app/Console/Commands/Launch/LaunchCheck.php`. It covers no line of section 5 alone, and it does not read the flags of the two frontends.
