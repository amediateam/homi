# Launch checklist (WP-71)

What must be proven on **production** before Wave 1 is declared launched: the lines of [WP-71](../migration/wave-1/WP-71-launch.md#acceptance-checklist), grouped by who can prove them. "Launch" is a declaration, not a deploy (DEC-45). The decision goes into [the go record](go-record.md).

How to use it:

- **Evidence** stays empty until there is a proof: a link, the date, who. No secret, no phone, no Telegram id in it.
- **State** is what the repository showed on 2026-12-24. It is not the state of the servers. Where a document records a server, that document is named.
- Artisan runs on the server as described in [the rollback procedure](rollback.md#1-before-you-start).
- A line that fails goes back to the package that owns it.

## 1. What blocks the launch today

| # | Blocker | Recorded in | Lines |
|---|---|---|---|
| 1 | `main` needs PHP 8.6; the application host is recorded with 8.5. `main` must not be deployed before that | [deployment](../infrastructure/deployment.md#layout) | all on servers |
| 2 | No Laravel scheduler runs on the servers | [monitoring](../infrastructure/monitoring.md), [security checklist](../security/checklist.md#gaps-to-look-at-first) | 1, 10, 12 |
| 3 | The service key of legacy is pending; part B of WP-48 (the switch to `legacy`) is not done; the default of all twelve features is `stub` | [queue](../migration/wave-1/README.md), `backend/config/sources.php` | 1, 2, 3, 8, 10, 11 |
| 4 | The privacy texts are not signed; questions to the product owner and the lawyer are open | [privacy facts](../legal/privacy-facts.md#4-signature) | 11, 12 |
| 5 | The review of the owner cabinet left conditions for production: the decision on the realtor mark (KI-84), KI-83 with both contact limits set, the scheduler, the lawyer's text | [security checklist](../security/checklist.md#security-review-of-the-owner-cabinet-2026-12-24) | 12, item 9 of section 6 |
| 6 | PostGIS is recorded as missing in `homi_db`; the owner cabinet needs it | [deployment](../infrastructure/deployment.md) | item 9 of section 6 |
| 7 | WP-66 is not started, WP-87 waits for the operator | [queue](../migration/wave-1/README.md) | 19 |

Without the service key the launch is not declared and no announcement is sent (DEC-42, RK-28).

## 2. This repository

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 13 | `make ci-backend` and `make ci-frontend` are green on `main`. The audit describes the pinned legacy release. No release-intake row is older than a week | the CI runs of the deployed commit; [baseline](../migration/wave-1/baseline.md#intake-log); the queue | the pin is `index-BQ21TiYL`, read on 2026-12-24; the landing pin is `d82e3a08283c`. CI was not checked here | |
| 14 | No behaviour flag is on, or each one that is on has a named approval | the bot: `launch:check` row 11. The Mini App and the landing: read `frontend/app/lib/flags.ts` and `frontend/landing/lib/flags.ts` at the deployed commit | bot: all off. Landing: all off. **Mini App: five are on by default** (DEC-58), listed in [the go record](go-record.md#3-flags-that-are-on), no approver yet | |
| 18 | The watch log has an entry for each of the 14 days, and the closing review is written | [watch log](watch-log.md) | empty | |
| 19 | The queue shows every package `DONE`. The session handoff and `HANDOFF.md` say that Wave 1 is finished and what starts Wave 2 | [queue](../migration/wave-1/README.md), [HANDOFF.md](../../HANDOFF.md) | no package is `DONE`; most wait for a deploy | |

## 3. Production track

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 1 | `launch:check` passes on production; its output is attached | `php artisan launch:check`; approved flags with `--approved=devNNN` | cannot pass: blockers 2 and 3 | |
| 2 | The twelve features answer from `legacy`, with empty rules and no `stub`; each method shows the expected driver | `php artisan sources:list`; section 7 | defaults are `stub`. Empty rules need the pull request with the new defaults (WP-48 part B) | |
| 5 | The bot's profile is synced, and the manual items of BotFather are done | `php artisan telegram:profile diff` exits 0 and prints the manual list; [the items](../infrastructure/telegram-webhook.md#bot-profile). Inline mode and groups are switched off by `telegram:profile sync`, not by hand | not recorded as done | |
| 11 | `https://homi.uz` is live in three languages with the privacy page; its buttons open the production bot | open `/`, `/uz/`, `/en/` and the privacy page of each; follow each button | the pages are built (WP-61); the privacy text is a draft | |
| 12 | The checks of WP-70 pass: security checklist, leak scan of the production logs, alerts armed, restore drill, signed legal texts | [security checklist](../security/checklist.md); `php artisan security:check`; `scripts/security/scan-logs.sh <dir>`; `scripts/security/check-headers.sh`; [monitoring](../infrastructure/monitoring.md); [restore](../infrastructure/backup-recovery.md#restore); [signature](../legal/privacy-facts.md#4-signature) | security checklist: 27 covered, 19 partly, 2 production track, 1 product owner, 4 not applicable. One restore drill is recorded, on 2026-11-13, before `privacy:replay-erasures` existed. No scan of server logs is recorded | |
| 15 | The three switch drills were rehearsed on staging, with their times | [rollback, section 6](rollback.md#6-drills) | the table is empty | |

## 4. Product owner

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 16 | The go record is written and signed by the product owner and both developers | [go record](go-record.md#9-signatures) | empty form | |
| 17 | The announcement is approved in three languages, proofread and posted by the operator; or the go record says why it waits and who follows it up | [announcement](announcement.md#1-state) | three drafts; the operator's day is open (`Q-SYS-009`) | |

The signature under the legal texts belongs to line 12, the flags to line 14.

## 5. Inside Telegram

With test accounts only. The records are [the pass of the Mini App](../testing/wave-1-telegram-pass.md) and [the pass of the bot](../testing/bot-pass.md). Both were empty on 2026-12-24.

| # | Line | Proof | State | Evidence (link, date, who) |
|---|---|---|---|---|
| 3 | The "demo data" marker of the Mini App and the landing, and the notice of the bot's welcome (`bot.welcome.demo_notice`), show nowhere on production | open the Mini App, the landing and `/start` | the marker shows while a method answers from a stub | |
| 4 | `bot.interim_commands` is empty; every command of the menu answers with its real scenario | `launch:check` row 5; each command of the menu in the bot | the key is gone, which passes. The commands were not tried | |
| 6 | The welcome was read in ru, uz and en. It names HOMI and nothing of the old product | `/start` in each language | no old name in the texts of `backend/lang/*/bot.php`; not read on production | |
| 7 | All 63 screens and every bot scenario have a signed checklist (WP-71 still says 48; `25` §14 says 63) | `node app/scripts/e2e-coverage.mjs` in `frontend/` for the automatic part; the two pass records for the signatures | nothing signed | |
| 8 | The Mini App was opened from the production bot on iOS, Android, Desktop and Web, with the cookie and in header mode, on legacy data | the table "Runs" of the Mini App's pass | no run | |
| 9 | Radars are on: the Mini App offers them, and `/new` opens the wizard | `launch:check` row 4; both by hand | the server switches are not shown here | |
| 10 | An instant card, a digest and a release after quiet hours were each seen on production | date and radar of each | not seen | |

## 6. Definition of done of the wave

[`25` §14](../migration/25-wave-1-plan.md#14-definition-of-done-for-wave-1) has **nine** items. The developers alone cannot waive any of them.

| # | Item | Proof | Lines | Evidence (link, date, who) |
|---|---|---|---|---|
| 1 | Every work package is done | the queue; each pull request with its checklist | 19 | |
| 2 | No method answers from a stub on production | `launch:check` rows 1 to 3; section 7 | 1, 2, 3 | |
| 3 | All 63 screens and all bot scenarios have a signed checklist | the two pass records | 7 | |
| 4 | The Mini App works on iOS, Android, Desktop and Web, in cookie mode and header mode | the pass of WP-33, repeated on production data | 8 | |
| 5 | An instant card, a digest and a quiet-hours release were seen on production; `RADAR_CREATION_ENABLED` is on | date and radar; `launch:check` row 4 | 9, 10 | |
| 6 | The landing is live on `homi.uz`, and its privacy page answers `Q-SEC-021` | the page in three languages; the lawyer's answer | 11, 12 | |
| 7 | The security checks pass; no `initData`, token or phone in logs or analytics | the security checklist; the scan of the logs | 12 | |
| 8 | Both CI gates are green on `main`; the audit describes the pinned release | the CI runs; the baseline | 13 | |
| 9 | The owner cabinet works on production with `OWNER_CABINET_ENABLED` on: a listing of a real owner was seen in the feed, and a request was answered through the bot | the gates of [WP-89](../migration/wave-1/WP-89-bot-requests-switch-on.md#switching-the-cabinet-on-dec-81); the owner's part of [the go record](go-record.md#the-owner-cabinet) | none: the specification of WP-71 has no line for it | |

## 7. Expected driver of every method on production

Call each method once with a test account and write down `meta.source`.

- Writes change real data: contact, reports and deletions follow the rules of [the bot's pass](../testing/bot-pass.md#how-to-run-and-sign-off).
- The number of a HOMI owner listing answers `native` for the card, the contact and the translation. **To prove `legacy`, take a legacy listing.** The bot's pass allows the contact on production only for a test owner's listing: agree the legacy listing with the product owner first.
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
| 3 | legacy API |
| 4 | radar switches |
| 5 | bot interim list |
| 6 | bot profile |
| 7 | webhook |
| 8 | scheduler and queues |
| 9 | secrets |
| 10 | safety switches |
| 11 | bot behaviour flags |

What each one asks is described in `backend/app/Console/Commands/Launch/LaunchCheck.php`. It covers no line of section 5 alone, and it does not read the flags of the two frontends.
