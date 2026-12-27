# Wave 1 — work queue

Plan: [`../25-wave-1-plan.md`](../25-wave-1-plan.md). Strategy and decisions:
[`../24-three-wave-strategy.md`](../24-three-wave-strategy.md). Conventions: [`../README.md`](../README.md).

This file is the **single ordered queue** of Wave 1. Two full-stack developers, each with agents, work it in relay:
whoever holds the relay takes the first package that is not `DONE` and continues exactly where the other stopped
(DEC-45). There is no split by stack and no second queue; since 2026-11-26 a second development session works the
same queue at the same time (DEC-109, rule 1).

## State of the specifications (2026-11-14)

All 45 specifications are written (about 18 400 lines). They were drafted by subagents from the audit and the
earlier task files, and then verified in a second pass. WP-59 (support bot, DEC-56) was added afterwards by the main
session, and the decisions DEC-50 … DEC-55 of the second answer round were carried into the specifications they
touch; neither went through the verification pass.

Five catch-up specifications, WP-34 … WP-38, were added on 2026-11-19 by the intake of legacy release
`index-CIa0Ldj2.js`. Each closes rows of the table "Built code behind the pin" of [`baseline.md`](baseline.md): the
places where merged code is behind the pinned legacy release. They are smaller than rule 3 asks (about 250 to 630
changed lines each), because each is cut to be reviewed alone; they did not go through the verification pass. A
sixth, WP-39 (motion and small UX, about 2 100 lines), was added on 2026-11-20 by the intake of `index-YX9bFVws.js`
(DEC-93). A seventh, WP-90 (the no-access report, the tab refresh and the pull, the owner form's price check, the feed
radar card, the reload after a stale chunk and the PostHog filter; about 800 lines), was added on 2026-12-03 by the
intake of the four releases `index-D95lzbQ1.js` … `index-BWBs2Kjq.js`, and goes right after it (DEC-120). An eighth,
WP-65 (the noisy radar's step «Уточним радар», its three entry points, the new-radar footer and two journal events;
about 900 lines), was added on 2026-12-10 by the intake of `index-BUU2_cHg.js`; it goes right after that intake
(DEC-129), and it did not go through the verification pass.
A ninth, WP-91, covers live GL recovery in search, the spot maps and the owner picker, and the early Android
Telegram callback (about 450–700 changed lines). It follows the intake of `index-Bu4n8zm5.js` after WP-65.
A tenth, WP-93, covers the share strip of the listing screen with its events, the launch source `share_bot` and the
bot's greeting launch (about 700–1000 changed lines). It follows the intake of `index-iUBzVnPW.js` after WP-92.
An eleventh, WP-94, covers the owner labels with the one-paragraph sheet, the deposit note, the review state of a new
owner listing and the news launch (about 1000 changed lines). It follows the intake of `index-BQ21TiYL.js` after WP-93.
A twelfth, WP-95, covers the refusal of a new owner listing, the received video and the question in the bot about a
change of status (about 450 changed lines). It follows the intake of `index-cC-e-lty.js` after WP-94.
A thirteenth, WP-113, covers the request for photos of the check (about 1,000 changed lines). It follows the intake of
`index-DCrcEeq-.js`, the one release taken in after DEC-154 (DEC-160).

Ten specifications of the owner cabinet, WP-80 … WP-89, were added on 2026-11-20 by the owner-cabinet plan (DEC-69 …
DEC-88), about 24 000 changed lines; they did not go through the verification pass. Their numbers follow no stage: a
package number is a name, and its row in the tables below is its place.

WP-63 (Meta ads: the `/go/` link, click records and the Conversions API; about 900 lines) was added on 2026-12-03 by
the landing intake of `1f7feec3b575` … `d82e3a08283c` (DEC-122, DEC-123); it did not go through the verification
pass. WP-64 (the tenant filter for daily rent; about 350 lines) was added on 2026-12-06 by DEC-128, asked during
WP-54; it did not go through the verification pass either.

**Verification pass (2026-11-14).** Every specification was read in full against four things: the repository as it
is today (files, classes, signatures, routes, config and env keys, tables, CI, generator commands), the other
specifications (every name one package uses from another), `25` with the developer's answers, and whether each step
can be executed as written. About 220 corrections were made. Typical ones: a property name that PHP refuses, a
validation pattern that rejected the new format, exception classes the framework converts before the renderer sees
them, a test helper designed twice, a method or config key used under a name its owner does not define, a test
that cannot observe what it asserts. WP-00 … WP-03 were checked by the main session; the other 40 by three agents,
whose claims the main session sampled against the code (26 sampled, 26 confirmed).

Checked by script on all 45 files: the template (field table and ten sections, in order); `collect_ids.py --check`
exits 0; the v1 methods named against the table of `25` §4.2; every repository path named — it exists or a package
creates it.

**What the pass did not cover.** Nothing was executed: no step of any package was run. Not compared line by line:
interface texts, bot texts, constants and thresholds against the audit (`03`, `04`, `05`, `09`, `16`) — the
coverage totals are the authors' own (45 of 45 screens, 69 of 69 client rules, 47 of 47 client defects, 84 of 84
bot handlers, 76 of 76 buttons, 88 of 88 texts). Not confirmable before WP-03 installs them: the behaviour of
next-intl, shadcn/ui and Radix, the map libraries, PostHog, Vitest and Playwright; such statements are worded
"verify in the installed documentation". Telegram Bot API facts are worded "verify against the Bot API
documentation". Three Next.js points are marked the same way in WP-20 (interception inside a route group, slot
catch-alls beside `[locale]/[...rest]`, `notFound()` in the root layout).

So a specification is a checked starting point, not a proof. When it disagrees with `25`, with the audit or with
the code, those win, and the specification is corrected in the same PR (rule 6 below).

## How to work the queue

1. **Take the first package that is not `DONE`.** Do not skip ahead. A package marked `WAITING` names what it waits
   for; work then continues with the next package only if that package does not list the waiting one under
   "Depends on". A package in `REVIEW` is finished and waits only for its merge: the next one is taken on a branch
   from its branch, so it has what it depends on (rule 8). Since 2026-11-26 a second development session works in
   parallel (DEC-109): it takes the package `.ai/memory/session-handoff.md` assigns to it (WP-62 first), and this rule
   holds for the first session (WP-46 next); the second session's prompt is [`docs/handoff/second-developer-prompt.md`](../../handoff/second-developer-prompt.md).
2. **Read** `25` once, then the package's specification, then only the audit sections the specification cites.
3. **One package = one branch = one PR**, about 1 500–3 000 changed lines without generated files, reviewed by the
   other developer before merge (DEC-45); while the queue runs under rule 8, an independent review of the diff stands
   in for that reading, and the other developer reads the merged PR. Branch name: `feat/wp-<number>-<slug>`.
4. **If you stop before the package is done,** push the branch, fill "Handoff" at the end of the specification
   (what is finished, what is half-done, the next concrete step, any decision you took), set the status to
   `IN_PROGRESS (<branch>)`, and run the `save-session` skill. The other developer continues on the same branch.
5. **When the package is done:** tick its acceptance checklist in the PR, merge after review, deploy to staging and
   production with the production track, check inside Telegram where the package says so, set the status to `DONE`
   here, and update the session handoff. A status that changes after the PR's last code commit is written in the
   next PR (rule 8), not pushed on its own.
6. **If something in a specification is wrong or missing,** fix the specification in the same PR and say so in the
   PR description. Do not work around it silently.
7. *Not in force since 2026-12-25 (DEC-154): no release of the old product is taken in. One exception, on the developer's word: `index-DCrcEeq-.js` (DEC-160).* **A new legacy release** (`$KVADRO_ROOT/demo/app/docs/CHANGELOG.md`, and for the landing
   `$KVADRO_ROOT/demo/landing/docs/CHANGELOG.md`) becomes a row at the top of the remaining queue: update the audit,
   the affected specifications, the stub fixtures and the legacy translator (`25` §8). The app and the landing have
   separate pins (`baseline.md`); check both changelogs.
8. **Keep the pipeline moving.** On the developer's word of 2026-11-21 the queue is worked without waiting for an
   approval and stops only for a real question (asked one at a time, with options). The measurements behind it: in
   the 24 hours to 2026-11-21 the agent worked a quarter of the session time, 39 % went to waiting for the developer
   and 18 % to waiting for CI (`python3 scripts/audit/session_audit.py --gh`).
   - When a package's PR is pushed, take the next package at once, on a branch from that PR's branch, and open its PR
     against that branch. PRs are merged in queue order. A red earlier PR, or a change the developer asks for in it,
     comes first.
   - Merge a stacked PR without deleting its branch (`gh pr merge N --merge`), retarget the next PR to `main`
     (`gh pr edit M --base main`), and only then delete the merged branch. Deleting a branch closes every PR whose
     base it is; GitHub does not retarget them (#99 was closed so on 2026-11-21 and reopened).
   - A PR is merged when its checks are green and its independent review is clean. `gh pr merge` stays behind the
     permission prompt of `.claude/settings.json`; nothing goes around it.
   - Nothing is pushed after a green run only to record it: CI run ids go into the PR description, and the session
     memory rides in the last code commit or in the next PR.
   - A new or changed end-to-end spec runs locally before the push (`scripts/dev/e2e-local.sh <spec>`: the CI job's
     API on a developer machine, no nginx and no database of `backend/.env`); the whole suite stays in CI.
   - The independent review starts together with the CI run, not before the push.

Statuses: `TODO`, `IN_PROGRESS (<branch>)`, `REVIEW (<PR>)` — the PR is open and waits for its checks, its review or
its merge —, `WAITING (<what for>)`, `DONE`. A package number is a name;
its row is its place in the queue.

## Stage 0 — Start

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-00](WP-00-media-ownership-fix.md) | Media ownership fix | — | WAITING (PR #27 merged; production track: the two counts, approval of the migration on production, deploy, a foreign id answers `404` on staging) |
| [WP-01](WP-01-adrs-and-shared-files.md) | ADRs and shared-file updates | — | WAITING (all eight PRs merged; the first developer accepts ADR-0016 … ADR-0019 and answers the PR-size and deploy questions of #30) |
| [WP-02](WP-02-operator-request-and-baseline.md) | Operator request and legacy baseline pin | — | WAITING (PR #37 merged; the request to the operator and its owner-cabinet addendum were sent, as the developer said on 2026-12-24; no answer yet, one is promised for 2026-12-25) |
| [WP-03](WP-03-dependencies-and-test-tooling.md) | Dependencies and test tooling | WP-00, WP-01 | WAITING (merged in #39; deploy with the production track) |

## Stage A — Contract

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-10](WP-10-api-framework.md) | API v1 framework: source drivers, flags, stubs, OpenAPI, generated types | WP-03 | WAITING (merged in #42; production track: migration approval, deploy, `/docs/api` in nginx basic auth, `sources:list` on staging) |
| [WP-11](WP-11-contract-session-reference.md) | Contract: session, me, settings, reference, cities, events | WP-10 | WAITING (merged in #45; production track: `TELEGRAM_SUPPORT_USERNAME`, deploy, staging check of `GET /reference` without a token and of sign-in → `GET /me`) |
| [WP-12](WP-12-contract-listings.md) | Contract: listings, map, card, contact, translation, share | WP-11 | WAITING (merged in #48; production track: deploy, `sources:publish-stub-media` on staging and production, one fixture photo from the CDN host) |
| [WP-13](WP-13-contract-personal-radars.md) | Contract: personal lists, reports, surveys, radars, landing | WP-12 | WAITING (merged in #50; production track: deploy, staging check of `GET /radars` → `[]` and `POST /radars` → `403 radars_disabled`) |

## Stage B — Mini App on stubs

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-20](WP-20-app-foundation.md) | App foundation: routes, localisation, tokens, themes, brand, base components | WP-13 | WAITING (merged in #52; production track: deploy, then staging and production serve the placeholder app) |
| [WP-21](WP-21-telegram-and-session.md) | Telegram layer and session | WP-20 | WAITING (merged in #55, shared files #54; production track: the request in the Handoff, then steps 11–12 — staging in report-only mode, the checks inside Telegram, production) |
| [WP-22](WP-22-data-layer.md) | Data layer, formatters and the filter model | WP-21 | WAITING (merged in #61; production track: deploy, with the `API_URL` of WP-21) |
| [WP-23](WP-23-gates-and-shell.md) | Gates and shell | WP-22 | WAITING (merged in #68; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-24](WP-24-feed.md) | Feed and listing card | WP-23 | WAITING (merged in #71 on 2026-11-17; production track: the photo check of the header, then the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-25](WP-25-filters.md) | Filters, quick filter, sort, city | WP-24 | WAITING (merged in #79 on 2026-11-17; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-26](WP-26-listing.md) | Listing screen | WP-24 | WAITING (merged in #81 on 2026-11-17; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-27](WP-27-map-gl.md) | Map: MapLibre GL engine | WP-25 | WAITING (merged in #83 on 2026-11-19; production track: `CSP_TILE_HOSTS` in the app's environment of staging and production before the deploy, then the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-28](WP-28-map-leaflet-lasso.md) | Map: Leaflet engine, lasso, spot map | WP-27 | WAITING (merged in #84 on 2026-11-19; production track: WP-27's `CSP_TILE_HOSTS` before the deploy, then the regular deploy; then the manual checks inside Telegram on staging, one of them on a low-end Android device in lite mode) |
| [WP-29](WP-29-saved.md) | Favourites and history | WP-26 | WAITING (merged in #85 on 2026-11-19; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-30](WP-30-radars.md) | Radars | WP-25, WP-26 | WAITING (merged in #86 on 2026-11-19; production track: the regular deploy, `RADAR_CREATION_ENABLED` left unset (DEC-51); then the "soon" state checked inside Telegram on staging; the other checklist lines run there in WP-57) |
| [Intake `index-BnFvC-Ft`](baseline.md#intake-log) | Legacy release intake (rule 7): the card style of the bot's listing cards — audit, specifications, the contract on stubs (`card_style`, `POST /settings/card-sample`), fixtures, the `legacy` catalogue | — | WAITING (merged in #88 on 2026-11-19; production track: the regular deploy — stubs only, no new environment key, no migration) |
| [Intake `index-CBlEKxdL`](baseline.md#intake-log) | Legacy release intake (rule 7): the owner cabinet «Сдать квартиру», the contact request to an owner and the owner chip as legacy has them — audit, the specifications of the changes outside the cabinet, the `legacy` catalogue; no contract change. The built code it leaves behind the pin is listed in [`baseline.md`](baseline.md#built-code-behind-the-pin) | intake `index-BnFvC-Ft` | WAITING (merged in #89 on 2026-11-19; production track: the regular deploy — texts only, no new environment key, no migration) |
| [Intake `index-CIa0Ldj2`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 18 Nov 2026, which changes built screens (the feed, the listing screen, reports, both maps, radars, filters) — audit, the developer's decisions DEC-58 … DEC-68, specifications, the contract on stubs (41 pairs), the `legacy` catalogue. It defines the catch-up packages WP-34 … WP-38, which bring the built code up to the pin ([`baseline.md`](baseline.md#built-code-behind-the-pin)) | intake `index-CBlEKxdL` | WAITING (merged in #90 on 2026-11-19; production track: the regular deploy — stubs and texts only, no new environment key, no migration) |
| Owner-cabinet plan | The developer's decisions DEC-69 … DEC-88 on the owner cabinet, the ten cabinet packages WP-80 … WP-89 with their specifications and rows, the specification edits of both sides, the audit's cabinet rows in `06`, `07`, `08`, `09`, `16`, and the operator addendum | intake `index-CIa0Ldj2` | DONE (merged in #91 on 2026-11-20; docs only, nothing for the production track) |
| [WP-34](WP-34-catch-up-feedback-flags-reports.md) | Catch-up: failure feedback, flags and reports | intake `index-CIa0Ldj2`, WP-30 | WAITING (merged in #92 on 2026-11-20; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-35](WP-35-catch-up-card-filters-price.md) | Catch-up: card, facts, filters and price input | WP-34 | WAITING (merged in #93 on 2026-11-20; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [WP-36](WP-36-catch-up-listing-gates-shell.md) | Catch-up: listing states, gates and the Telegram shell | WP-35 | WAITING (merged in #94 on 2026-11-20; production track: the regular deploy; then the manual checks inside Telegram on staging) |
| [Intake `index-YX9bFVws`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 20 Nov 2026 — motion and small UX on built screens, two entry points into the owner cabinet, the survey's «Поздравляем!» step and the owners' landing link — audit, the developer's decisions DEC-89 … DEC-94, specifications, the `legacy` catalogue; no stub or contract change. It defines the catch-up package WP-39 ([`baseline.md`](baseline.md#built-code-behind-the-pin), rows 44 – 54) | intake `index-CIa0Ldj2`, WP-36 | DONE (merged in #95 on 2026-11-20; docs and the `legacy` catalogue only, nothing for the production track) |
| [WP-37](WP-37-catch-up-map.md) | Catch-up: map | intake `index-CIa0Ldj2`, WP-28 | WAITING (merged in #102 on 2026-11-21; production track: the regular deploy, then the acceptance checklist inside Telegram on staging) |
| [Intake of the legacy landing](baseline.md#the-landing-pin) | Legacy landing release intake (rule 7): the four landing releases since the audit's `c63da0e3476a` (`67b3942a8340`, `65998117d6ec`, `b1b9a919ecc4`, `d9bbbc696337`; the queue row first named only the last two) — `03b` and the registers, the developer's decisions DEC-95 … DEC-97 (the showcase into the Mini App, the language of `/`, the owners' page), WP-60, WP-61, the new WP-62, the landing pin; the contract on stubs (`showcase` of `GET /landing/live`, a nullable pin `floor`; the developer's answer 3 of 2026-11-20) | intake `index-YX9bFVws` | WAITING (merged in #96 on 2026-11-20; production track: the regular deploy — landing stubs only, no environment key, no migration) |
| [WP-38](WP-38-catch-up-feed-continuity.md) | Catch-up: feed continuity | WP-36 | WAITING (merged in #97 on 2026-11-21; production track: the regular deploy, then inside Telegram on staging a real return after six hours and the Q-APP-030 measurement of the four tabs and the map) |
| [WP-39](WP-39-catch-up-motion.md) | Catch-up: motion and small UX | intake `index-YX9bFVws`, WP-38 | WAITING (merged in #100 on 2026-11-21; production track: the regular deploy, then the acceptance checklist inside Telegram on staging) |
| [WP-31](WP-31-settings.md) | Settings and nudges | WP-23, intake `index-BnFvC-Ft`, WP-34, WP-36, WP-38, WP-39 | WAITING (merged in #101 on 2026-11-21; production track: the regular deploy, then the acceptance checklist inside Telegram on staging) |
| [WP-32](WP-32-analytics-errors.md) | Analytics and error reporting | WP-23 | WAITING (merged in #103 on 2026-11-21; production track: the regular deploy, `NEXT_PUBLIC_POSTHOG_KEY` stays unset until the developer sets it) |
| [WP-80](WP-80-contract-owner-cabinet.md) | Contract: owner cabinet, contact requests, owner fields of the card | Owner-cabinet plan, WP-13 | WAITING (merged in #104 on 2026-11-21; production track: the regular deploy with `OWNER_CABINET_ENABLED` unset on staging and production, DEC-81) |
| [WP-81](WP-81-owner-form.md) | Owner form: place picker, questionnaire, photos, phone, contact mode, publish | WP-80, WP-28, WP-36, WP-39 | WAITING (merged in #107 on 2026-11-21; production track: the regular deploy with `CSP_PRIVATE_MEDIA_HOSTS` set and `OWNER_CABINET_ENABLED` unset, DEC-81) |
| [WP-82](WP-82-owner-lists-signals.md) | Owner lists and signals: the settings group, «Мои объявления», «Отклики», the owner panel, the red dot | WP-81, WP-31, WP-26, WP-39 | WAITING (merged in #108 and #109 on 2026-11-22; production track: the regular deploy with `OWNER_CABINET_ENABLED` unset, DEC-81) |
| [WP-83](WP-83-seeker-contact-request.md) | Seeker side: request sheet, CTA states, verified-owner chip and sheet, owner sections | WP-80, WP-82, WP-26, WP-30, WP-36 | WAITING (merged in #110 on 2026-11-22; production track: the regular deploy with `OWNER_CABINET_ENABLED` unset, DEC-81; the relay of legacy requests is WP-87 and the bot's side WP-89) |
| [WP-33](WP-33-frontend-acceptance.md) | Frontend acceptance on stubs | WP-24 … WP-32, WP-34 … WP-39, WP-80 … WP-83, WP-91, WP-93 and WP-94 (remaining acceptance) | WAITING (parts 1 to 4 are merged: part 1 — the suite's projects, session-mode checks, scenarios and the bundle check — #111; part 2 — the passes over all addresses and the screen annotations — #112; part 3 — the eight journeys — #113. Part 4 — the performance specs and budgets, step 13 — merged in #121 on 2026-11-23. Remaining, as the specification's "Handoff" says: the runner's limits of rows 7–9 with the manual run before the pass inside Telegram (DEC-103), steps 14–17 with the production track; DEC-100 … DEC-103) |

## Stage C — API

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-40](WP-40-identity.md) | Sign-in, users, settings, access gate, limits | WP-33 (its part 4 merged is enough: DEC-102) | WAITING (merged in #124 on 2026-11-26; production track: env keys of #125, three migrations, the timezone check, then the checks inside Telegram) |
| [WP-41](WP-41-legacy-driver.md) | Legacy driver core, reference data and cities | WP-40 | WAITING (merged in #128 on 2026-11-26, env keys #129; key pending: the production track sets the key on staging once the operator has issued it, then `legacy:ping`; no flag changes) |
| [WP-42](WP-42-listings-legacy.md) | Listings through legacy: feed, count, flow, map, card, overlay, photos | WP-41 | WAITING (merged in #131 on 2026-11-27, env keys #130; the production track runs the two migrations before the code serves, sets `AUTHOR_KEY_SECRET`, then the photo location and `LEGACY_MEDIA_PUBLIC_URL`; no flag changes; DEC-110) |
| [WP-43](WP-43-contact-translation-share.md) | Contact, translation, share | WP-42 | WAITING (merged in #133 on 2026-11-27, env keys #132; the production track adds the call page's nginx location before the deploy, sets `CALL_LINK_SIGNING_KEY` and the bot's token and username; the quota limits 30 and 60, decided by DEC-138 and not set; DEC-111) |
| [WP-44](WP-44-personal-lists.md) | Personal lists, reports, surveys | WP-40 | WAITING (merged in #134; the production track approves the eight additive migrations, which run with the deploy; the vote thresholds and voters are DEC-112's, proposals until the product owner confirms them) |
| [WP-45](WP-45-radars-service.md) | Radars: service, limits, relax, previews | WP-42, WP-44 | WAITING (merged in #136, env keys #135; DEC-113: at most 50 radars per user; the production track approves the two additive migrations and sets `RADAR_REQUIRE_CHAT=false`, `RADAR_STARTER_ENABLED=false`; `RADAR_CREATION_ENABLED` stays unset until WP-57) |
| [WP-46](WP-46-radar-matching.md) | Radar matching and delivery planning | WP-45 | WAITING (merged in #142, Horizon `supervisor-radar` #141, env keys #140; DEC-114: at most once, DEC-115: no seat, no message; the production track approves the four additive migrations and keeps `RADAR_MATCHING_ENABLED=false` until WP-57; the staging test needs a real legacy key, AM-136) |
| [WP-47](WP-47-action-log.md) | Action log, server-side analytics, retention, erasure | WP-44 | WAITING (merged in #149 on 2026-12-03, env keys #144; DEC-116, DEC-117; the production track: the four migrations, `ERASURE_SUBJECT_KEY` set before the code serves — while it is blank every first sign-in answers `503` —, the private ledger disk, the PostHog keys, `privacy:replay-erasures` in the restore procedure and the scheduler; the specification's Handoff) |
| [Intake `index-BWBs2Kjq`](baseline.md#intake-log) | Legacy release intake (rule 7): the four releases of 21 Nov – 1 Dec 2026 (`index-D95lzbQ1.js`, `index-K96obfF-.js`, `index-B8IA72mi.js`, `index-BWBs2Kjq.js`) — the no-access report and button order, the refresh by a tap on the active tab and the new pull, the owner form's price check, the feed radar card's phases, `409 duplicate` of a radar, the reload after a stale chunk, the PostHog filter — audit, the developer's decisions DEC-118 … DEC-120, specifications, the `legacy` catalogue; no stub or contract change in the intake itself (WP-90 adds HOMI's public `POST /no-access`, DEC-118). It defines the catch-up package WP-90 ([`baseline.md`](baseline.md#built-code-behind-the-pin), rows 56 – 64) | WP-47 | DONE (merged in #150 on 2026-12-03; docs and the `legacy` catalogue only, nothing for the production track) |
| [Intake of the legacy landing `d82e3a08283c`](baseline.md#the-landing-pin) | Legacy landing release intake (rule 7): the three landing releases of 24 Nov – 1 Dec 2026 (`1f7feec3b575`, `45883ce0211e`, `d82e3a08283c`) — the call to owners and the owners' page, Meta ads in the privacy text, the logo and the company profiles of the structured data — `03b` and the registers, the developer's decisions DEC-121 … DEC-124 (the owners' page, from a copy of legacy's or HOMI's own, and the call while the cabinet is on; Meta ads as the new WP-63 after WP-52 and WP-61, behind a switch; legacy's figures), WP-61, WP-63, the landing pin; no stub, contract or code change | intake `index-BWBs2Kjq` | DONE (merged in #151 on 2026-12-04; documents only, nothing for the production track until WP-61 and WP-63) |
| [WP-90](WP-90-catch-up-access-refresh-price.md) | Catch-up: the no-access report, the tab refresh and the pull, the price check, the radar card, stale chunks | intake `index-BWBs2Kjq` | WAITING (merged in #153 on 2026-12-04; the production track: the new public route `POST /api/v1/no-access` with the deploy — no migration, no API key —, the manual checks in Telegram; the specification's Handoff) |
| [WP-84](WP-84-owner-listings-native.md) | Owner listings: native service, boundaries, harvested medians | WP-40, WP-42, WP-44, WP-46, WP-47, WP-90 | WAITING (part A merged in #156 and part B in #158 on 2026-12-04, env keys #154 `SHOWN_POINT_SECRET` and #157 `OWNER_MODERATOR_IDS`; PostGIS is in both databases, `SHOWN_POINT_SECRET` and `ERASURE_SUBJECT_KEY` are written on both servers (2026-12-24); the production track: the twelve additive migrations, `geo:load-boundaries`, `OWNER_MODERATOR_IDS`, the scheduler entries, PostgreSQL parameter logging off; the specification's two Handoff sections; the boundary file, OpenStreetMap, is merged (#294) and no server's database has it, DEC-136) |
| [WP-85](WP-85-contact-requests.md) | Contact requests: native service and the owner's answers | WP-84, WP-43 | WAITING (merged in #161 on 2026-12-04, env keys #160, the DEC-125 follow-up in #162; the production track: the four additive migrations of the specification's Handoff, the four `REQUEST_*` keys blank) |
| [WP-86](WP-86-mixed-feed.md) | The mixed feed: owner listings in feed, count, new, flow, map and card | WP-84, WP-85, WP-42, WP-46 | WAITING (merged in #164 on 2026-12-05; the production track: the regular deploy, no migration, env key or flag change; `OWNER_LISTINGS_PUBLIC` fails closed; the open points of the specification's Handoff wait for the product owner) |
| [WP-96](WP-96-native-reference.md) | HOMI's own reference data and the daily rate | — | DONE (merged in #314 on 2026-12-25; the servers' copy of `homi-deploy` is the merged one since that day) |
| [WP-97](WP-97-all-regions-data.md) | Every region in the reference data | WP-96 | DONE (merged in #315 on 2026-12-26) |
| [WP-98](WP-98-all-regions-boundaries.md) | Boundaries of every region | WP-97 | DONE (merged in #316 on 2026-12-26) |
| [WP-99](WP-99-andijan-in-region.md) | The city of Andijan in a search of its region | WP-97 | DONE (merged in #317 on 2026-12-26) |
| [WP-100](WP-100-native-listings.md) | The `native` listing driver | WP-86, WP-96, WP-99 | DONE (merged in #318 on 2026-12-26) |
| [WP-101](WP-101-native-landing.md) | The landing on HOMI's own listings | WP-100, WP-61 | DONE (merged in #319 on 2026-12-26) |
| [WP-102](WP-102-intake-api.md) | The listing intake for collectors | WP-97, ADR-0009 | DONE (merged in #321 on 2026-12-27) |
| [WP-103](WP-103-channel-listings.md) | Channel listings: from the intake to the feed | WP-100, WP-102 | DONE (merged in #323 on 2026-12-27) |
| [WP-104](WP-104-photos-duplicates-medians.md) | Photo copies, duplicates and HOMI's own medians | WP-103 | DONE (merged in #324 on 2026-12-27) |
| [WP-105](WP-105-channel-safety.md) | Channel listings: removal, expiry and the fixes of the security review | WP-104 | DONE (merged in #325 on 2026-12-27) |
| WP-106 | The launch plan on HOMI's own listings ([plan](../../launch/plan.md), DEC-158) | WP-105 | REVIEW (#326) |
| [WP-107](WP-107-privacy-channels.md) | Privacy texts for the stored listings of channels, and the way out for an author or a channel | WP-105 | DONE (merged in #332 on 2026-12-27; the Uzbek and English texts wait for a reading) |
| [WP-108](WP-108-intake-signals.md) | Signals of the intake: metrics, alerts, the day's numbers | WP-105 | DONE (merged in #328 on 2026-12-27) |
| [WP-109](WP-109-sent-cards.md) | Cards already sent follow a channel listing that left | WP-105 | DONE (merged in #327 on 2026-12-27) |
| [WP-110](WP-110-landing-channels.md) | The landing over channel listings | WP-101, WP-105 | DONE (merged in #329 on 2026-12-27) |
| [WP-111](WP-111-native-defaults.md) | `native` as the server default, `launch:check` and the launch documents without the old product | WP-108, WP-110 | DONE (merged in #330 on 2026-12-27) |
| [WP-112](WP-112-removal-cards.md) | A removal of a phone or a channel edits the cards already sent | WP-109 | DONE (merged in #331 on 2026-12-27) |
| [WP-48](WP-48-stubs-off.md) | Stubs off: contract tests across drivers, flags to real sources | WP-41 … WP-47, WP-84 … WP-86 | WAITING (part A merged in #167; part B as written is dropped by DEC-154: no `legacy` default on a server; the `native` listing driver is WP-100, the landing's is WP-101; #311 closed, its branch deleted on 2026-12-26, the commits stay under `refs/pull/311/head`) |
| [WP-87](WP-87-request-relay.md) | Relay of requests on legacy `gate` listings | WP-85, WP-41, WP-50 | WAITING (will not be built as specified: DEC-154, nothing more is taken from the old product) |

## Stage D — Bot

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-50](WP-50-bot-webhook-client.md) | Webhook, update ledger, Bot API client | WP-40, WP-43 | WAITING (env keys #168, part A #169 and part B #170 merged; production track: migrations, keys, scheduler, `setWebhook`, staging check) |
| [WP-51](WP-51-bot-core.md) | Router, locale, texts, reply conventions, callbacks, state, assets | WP-50 | WAITING (env keys #171, part A #172 and part B #173 merged; production track: the regular deploy with WP-50, no migration; the brand and bot env values; optionally `TELEGRAM_STICKER_SET` and `telegram:assets:refresh`) |
| [WP-52](WP-52-bot-start-commands.md) | Start, commands, language, reachability | WP-51 | WAITING (env key #175, part A #176, part B #177; production track: two additive migrations, `TELEGRAM_ADMIN_USER_IDS`, real `TELEGRAM_MINIAPP_URL` and support contact, `my_chat_member` in `allowed_updates`, group joins off in BotFather; then the checklist inside Telegram) |
| [WP-53](WP-53-bot-cards.md) | Listing cards and card actions | WP-52, WP-42, WP-43, WP-44, WP-45 | WAITING (env key #178, part A #179 merged; part B in #180; production track) |
| [WP-54](WP-54-bot-radar-wizard.md) | Radar wizard | WP-53, WP-45 | WAITING (part A #182 merged, part B in #185; production track: the spec's "Needs" row) |
| [WP-64](WP-64-tenant-daily-rent.md) | The tenant filter for daily rent, in the API, the Mini App and the bot (DEC-128) | WP-12, WP-25, WP-54 part A | WAITING (#183 merged; production track: deploy, and the staging check of Handoff 1) |
| [Intake `index-BUU2_cHg`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 9 Dec 2026 — the step «Уточним радар» before a radar of 15 or more listings a day, from the new-radar sheet, the feed's radar card, the return banner and the follow nudge; the sheet's button with «≈N в день»; two journal events — audit, specifications, the `legacy` catalogue; the developer's decisions DEC-129 … DEC-134 (the six open points of WP-65, each as recommended), no stub, contract or code change in the intake itself. It defines the catch-up package WP-65 ([`baseline.md`](baseline.md#built-code-behind-the-pin), rows 65 – 69) | intake `index-BWBs2Kjq` | DONE (merged in #196 on 2026-12-10; docs and the `legacy` catalogue only, nothing for the production track) |
| [WP-65](WP-65-catch-up-noisy-radar.md) | Catch-up: the noisy radar's narrow step | intake `index-BUU2_cHg`, WP-30, WP-90 | WAITING (#200 merged; production track: deploy only, no migration or env key; nothing of it shows while radars are off, DEC-51) |
| [Intake `index-Bu4n8zm5`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 15 Dec 2026 adds live GL recovery to the search, spot and picker maps and a pre-SDK callback stub on Android. The audits, specifications and catalogue metadata move to r52. Legacy's first inline CSP hash changes, with the 56-method API contract intact. WP-91 closes rows 70–73 in the [baseline](baseline.md#built-code-behind-the-pin). | intake `index-BUU2_cHg` | DONE (merged in #246 on 2026-12-16; docs and the `legacy` catalogue stamp only, nothing for the production track) |
| [WP-91](WP-91-catch-up-gl-failure.md) | Catch-up: live GL failure and the early Telegram callback (Stage B) | intake `index-Bu4n8zm5`, WP-21, WP-28, WP-37, WP-81, WP-32 | WAITING (#247 merged; production track: the regular Mini App deploy only — no backend change, environment key or migration —, then the pass inside Telegram on Android and, if at hand, on a device where GL fails) |
| [WP-92](WP-92-map-lifecycle-races.md) | Map lifecycle races in search, listing spots and the owner picker (Stage B) | WP-91, WP-28, WP-81 | WAITING (#248 merged; production track: the regular Mini App deploy only — no backend change, environment key or migration) |
| [Intake `index-iUBzVnPW`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 17 Dec 2026 adds the strip «Поделиться объявлением» to the listing screen, three journal events and `src` on `listing_shared`, the launch source `share_bot` and the greeting mark of an owner launch. The audits, specifications and the `legacy` catalogue (three new texts) move to r53, with the 56-method API contract intact. WP-93 closes rows 74–77 in the [baseline](baseline.md#built-code-behind-the-pin). | intake `index-Bu4n8zm5` | DONE (#267) |
| [WP-93](WP-93-catch-up-share-prompt.md) | Catch-up: the share strip, `share_bot` and the greeting launch (Stage B) | intake `index-iUBzVnPW`, WP-26, WP-32, WP-47, WP-52, WP-81 | WAITING (#267; production track: the regular deploy of the backend and the Mini App — no environment key or migration —, then the pass inside Telegram: the strip after the heart and after a call, its share) |
| [Intake `index-BQ21TiYL`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 22 Dec 2026 says who placed a listing instead of «Проверенный хозяин», adds the deposit note to the CTA bar of a rental, the check of a new owner listing before its publication (`review`, `review_code`) and the news mark of an owner launch. The audits, specifications and the `legacy` catalogue move to r54, with the 56 methods intact. WP-94 closes rows 78–83 in the [baseline](baseline.md#built-code-behind-the-pin). | intake `index-iUBzVnPW` | DONE (#269) |
| [WP-94](WP-94-catch-up-owner-labels.md) | Catch-up: owner labels, the deposit note, the review of a new listing and the news launch (Stage B) | intake `index-BQ21TiYL`, WP-26, WP-80, WP-81, WP-82, WP-83, WP-93 | WAITING (#269; production track: the regular deploy of the backend and the Mini App — no environment key or migration —, then the pass inside Telegram; product owner: the Uzbek words of «Разместил хозяин», the Russian ones are accepted (DEC-149), and whether HOMI ever checks a listing before its publication) |
| [Intake `index-cC-e-lty`](baseline.md#intake-log) | Legacy release intake (rule 7): the release of 24 Dec 2026 shows how the check of a new owner listing ends — «Не опубликовано» (`refused`), «Кружок получили» (`review` without a code) — and says when the bot asks about a change of status (`fee`). The audits, specifications and the `legacy` catalogue (four new texts) move to r61, with the 56 methods intact. WP-95 closes rows 84–86 in the [baseline](baseline.md#built-code-behind-the-pin). | intake `index-BQ21TiYL` | DONE (#301) |
| [WP-95](WP-95-catch-up-owner-refusal.md) | Catch-up: the refusal of a new owner listing, the received video and the question in the bot (Stage B) | intake `index-cC-e-lty`, WP-80, WP-81, WP-82, WP-94 | WAITING (#301; production track: the regular deploy of the backend and the Mini App — no environment key or migration; HOMI's server never answers any of the three states, DEC-73) |
| [Intake `index-DCrcEeq-`](baseline.md#intake-log) | Legacy release intake, the one exception to DEC-154 (DEC-160): the release of 27 Dec 2026 lets the check of a new owner listing ask for more photos (`review_photos`). The audits, specifications and the `legacy` catalogue (two new texts) move to the working copy over r61, with the 56 methods intact. WP-113 closes rows 87 and 88 in the [baseline](baseline.md#built-code-behind-the-pin). | the developer's word of 2026-12-28 | REVIEW (#349, one pull request with WP-113) |
| [WP-113](WP-113-catch-up-review-photos.md) | Catch-up: the check of a new owner listing asks for more photos (Stage B) | intake `index-DCrcEeq-`, WP-80, WP-81, WP-82, WP-94, WP-95 | REVIEW (#349; production track after the merge: the regular deploy of the backend and the Mini App — no environment key or migration; HOMI's server never asks, DEC-73) |
| [WP-55](WP-55-bot-radar-screens.md) | Free text and voice, poll, radar list and card, edit | WP-54 | WAITING (part A #198 merged: the radar screens, the poll, edit, SEC-REQ-027; part B — LLM gateway, free text, voice — in its PR, with #203 and #204; production track: the `llm_calls` migration, a Horizon restart, the provider env and price when chosen — spec Handoff 13; voice stays off until the owner's decision, Handoff 14) |
| [WP-56](WP-56-bot-settings-owner-privacy.md) | Settings, owner verification, privacy, erasure | WP-52, WP-47 | WAITING (built in its PR, env key #208; production track: two migrations `service_news` and `owner_verifications`, `PHONE_HMAC_PEPPER` per environment, the backup retention of the text, `BRAND_LLM_VENDOR` with the provider, the PostHog EU hosts; the privacy text is approved in Russian by the head of HOMITECH (DEC-141), its publication is owed, WP-70) |
| [WP-88](WP-88-bot-owner-phone.md) | Bot: the owner's phone and the way back to the draft | WP-56, WP-84 | WAITING (built in its PR; production track: `PHONE_HMAC_PEPPER`, `AUTHOR_KEY_SECRET` where the cabinet is on, the Main Mini App address in @BotFather, `OWNER_CABINET_ALLOWED_IDS` and the staging switch for the checks inside Telegram; texts accepted in Russian, the Uzbek ones are still read, DEC-149) |
| [WP-57](WP-57-bot-sending.md) | Sending: pacing, outbox, quiet hours, digest, withdrawn cards, broadcasts; the radar launch link `?radar=<id>` (DEC-61) | WP-53, WP-46 | WAITING (part A merged in #215, part B in its PR; production track: part B's four additive migrations, the radar switch-on of part A, the staging broadcast and takedown checks; `rich` moved to WP-66) |
| [WP-89](WP-89-bot-requests-switch-on.md) | Bot: requests to owners, answers to seekers, the operators' notice, the switch-on | WP-57, WP-85, WP-88, WP-53, WP-86 | WAITING: parts A (#220), B1 (#224) and B2 merged (2026-12-13); production track: the additive migrations `bot_notices` and `bot_notices.is_photo` at deploy, `OWNER_MODERATOR_IDS` (the numeric id is owed, DEC-143), then the switch-on (DEC-81). In the launch (DEC-139); `owner:restore` and the block that holds listings are merged (#285) |
| [WP-66](WP-66-rich-card-style.md) | Rich card style of the bot's cards | WP-57, Q-BOT-046 | WAITING (merged with its tests in #288 on 2026-12-25, off by default: `BOT_RICH_CARDS`; owed: one real `sendRichMessage` answer, the pass on real devices of its specification, the client floor of Q-BOT-046; the Mini App hides the choice while it is off; the launch does not wait for it; production track: one additive migration) |
| [WP-58](WP-58-bot-profile-tests.md) | Bot profile as code, action log, conversation tests, pass inside Telegram | WP-52 … WP-57, WP-88, WP-89 | WAITING: parts A (#229) and B built; the pass inside Telegram after the deploy (L10) |
| [WP-59](WP-59-support-bot.md) | Support bot: a second bot that relays between a person and the operators' private chats | WP-58 | WAITING: part A merged (#232), part B (#233); production track: migration, bot, env, queue. Stays off at the launch: the account @homisupport answers (DEC-142) |

## Stage E — Landing

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-60](WP-60-landing-data.md) | Landing data | WP-41 | WAITING: legacy driver built (L1–L20, F1–F15, G1–G9); production track: env, `/ls/` proxy, staging switch; product owner: photo retention (L18); then the defaults PR |
| [WP-62](WP-62-launch-with-filter.md) | Mini App launch with a search filter (the landing showcase's links, DEC-95) | WP-25, WP-36 | WAITING (built and gated, P1–P19 and F1–F4; production track: the regular deploy of the Mini App and the backend, then the checklist inside Telegram) |
| [WP-61](WP-61-landing-pages.md) | Landing pages | WP-60, WP-20, WP-62, WP-80 | WAITING: parts A1, A2, B1, B2 and C built (#242, #245, #250, #255, #256); production track: the landing at `https://homi.uz` and `https://staging.homi.uz` (its env keys are written since 2026-12-24, the PostHog key is owed), the deploy, Lighthouse on staging and the checklist with screenshots (steps 16, 17); the bots' QR files are merged (#295); owed: their scan with a phone, the logo and its artwork, the Uzbek reading, the publication of the approved privacy texts (DEC-141, DEC-149) |
| [WP-63](WP-63-meta-ads.md) | Meta ads: the `/go/` link, click records and the Conversions API (DEC-122, DEC-123; off by `META_ADS_ENABLED`) | WP-52, WP-61, WP-47, WP-45, WP-56 | WAITING (#276, env keys #275; its tests and the security review came with WP-70; the event is `Lead` and a click is linked for 1 day (#286); off at the launch; production track: the migration `ad_clicks`, nginx `/go/` on the landing's hosts, the env keys left blank) |

## Stage F — Launch

| Package | Title | Depends on | Status |
| ------- | ----- | ---------- | ------ |
| [WP-70](WP-70-hardening.md) | Hardening: security, performance, monitoring, legal texts | WP-48, WP-58, WP-61, WP-63 | WAITING (code and documents #277, #278, the audit #279, tests and fixes #280, the owner cabinet's review and its fixes #281, #283, #284 (DEC-135) and #285, the closeout #286, #287, #290, #291 and #298, none of it deployed; production track: scrape, alerts, the Laravel scheduler (its units are installed, not enabled), headers, access logs, measurements, restore drill; the head of HOMITECH approved the Russian privacy texts, no lawyer (DEC-141)) |
| [WP-71](WP-71-launch.md) | Launch and watch | WP-70 | WAITING (`launch:check` and the documents of `docs/launch/`, merged in #282 and #297; the launch itself waits for the blockers of its checklist, section 1; everything of the plan is in it, WP-87 and the owner cabinet too (DEC-139); no date (DEC-152)) |

## Specification template

Every `WP-NN-<slug>.md` has these sections, in this order:

```markdown
# WP-NN — <title>

| Field | Value |
| ----- | ----- |
| Stage | 0 / A / B / C / D / E / F |
| Status | TODO |
| Depends on | WP-… |
| Size | expected changed lines, and S / M / L |
| Behaviour reference | audit sections and the earlier task files that describe the behaviour |
| Needs from the production track | server-side actions, or "nothing" |

## Goal
What exists when the package is done, in two or three sentences.

## Scope
In: … Out: … (with the package that covers what is out).

## Decisions that bind this package
The DEC rows and the sections of 25 that apply, each with its consequence here.

## Design
Interfaces, routes, tables, components — concrete names. Request and response shapes for API packages.

## Files
New and changed files in this repository.

## Steps
Numbered, in order, each small enough to finish and commit.

## Behaviour to reproduce
States, texts, rules, limits and defects to fix, with their audit IDs.

## Tests
The concrete cases per layer of 25 §9.

## Acceptance checklist
Checkable statements; the functional checklist for user-visible packages.

## Handoff
Empty until someone stops midway or finishes: what is done, what is half-done, the next concrete step.
```

Rules for writing specifications: English; no machine paths, secrets or personal data; an audit identifier
(`SCR-…`, `API-…`, `KV-…`) never starts a table row, a heading or a bold list item, because the identifier check
would read it as a second definition (`scripts/migration/collect_ids.py`).
