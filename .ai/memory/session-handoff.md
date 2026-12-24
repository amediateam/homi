---
updated: 2026-12-24, fifth session (merge words for #278, #279, #280; the owner cabinet's review and its fixes; WP-71's command and documents)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Latest state, 2026-12-24 07:23 UTC (read first; it replaces the pull request table and the merge words below)
- **Merged today, each on green `ci` and `e2e`:** #278 `05705e04`, #279 `1532e855`, #280 `26a0fd79`, #281 `8dc1cb49`, #282 `cacd503c`. `main` was green at `26a0fd79`; its backend run at `cacd503c` was still going.
- **#283** `fix/contact-day-after-erasure` `5ba704e0` (KI-83), base `main`: `e2e` green; `ci` hung in "Lint, static analysis, tests" for 40 minutes (normal: 11). Cancel and force-cancel were sent, not restarted; the cause is unknown, its log was not available. #284 holds the same commit and its `ci` is green. Next: `gh run rerun 51528285053` once the run has stopped.
- **#284** `fix/release-clears-realtor-mark` `64ebd362` (KI-84, DEC-135), base #283: `ci` and `e2e` green. Merge it after #283: first `gh pr edit 284 --base main`, only then delete the branch of #283.
- The developer's words: «сливай #283 после зелёного CI, метку «риелтор» снимать», «сливай #284 после зелёного CI»; then «остонови все» (this session stopped before these two) and «коллега продолжит». This note went to `main` directly on «commit push main», said for the note only.
- After #284: next numbers DEC-136, AM-139, KI-85, ADR-0024, WP-95; KI-83 and KI-84 are closed, so points 1 and 2 of "Waiting for the developer" change with it. Then rewrite this file as a whole.
- What to build next: nothing in the queue is free to start without an outside answer (WP-66: Q-BOT-046; WP-87: the operator; WP-71's launch: the blockers of `docs/launch/checklist.md`, section 1). Ask the developer.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24: «никаких тестов, никаких гейтов, только разработка по плану» covered WP-63 and the first build of WP-70 only. Later that day: «да, пиши недостающие тесты и обнови cross-spawn», so tests are written and run again. Ask before skipping them for another package.
- Merge permission is given per PR. 2026-12-24: «сливай #277 и PR WP-70 после зелёного CI» = #277 (merged) and #278; «сливай #279 и #280 после зелёного CI».
- 2026-12-24: «пока ждём CI, продолжай разработку по плану» = #281 and #282, on top of the stack; later «сливай #281 и #282 после зелёного CI».
- 2026-12-24, the last word of the day: «На сегодня заканчиваем, коллега продолжит»; after it «да, исправь KI-83 отдельным PR» and «сливай #283 после зелёного CI, метку «риелтор» снимать» (DEC-135).

## State at handoff
- Merged on 2026-12-24: #275 `16e4af43`, #274 `c01e5816`, #276 `bbc48e83` (WP-63), #277 `7d90db73` (log redaction).
- **Nothing of the stack is merged yet.** Seen at 06:30 UTC, all five mergeable:
  | PR | Branch, head | Base | Checks | Merge word |
  |---|---|---|---|---|
  | #278 | `feat/wp-70-hardening` `5c1d8c89` | `main` | `ci` green, `e2e` running since 06:09 | given, after green CI |
  | #279 | `chore/wp-70-cross-spawn` `3540f1a7` | #278 | all green | given, after green CI |
  | #280 | `feat/wp-70-tests` `b0b4e469` | #279 | `ci` green, `e2e` running | given, after green CI |
  | #281 | `fix/owner-cabinet-review` `ca2b6d63` | #280 | just started | given, after green CI |
  | #282 | `feat/wp-71-launch` | #281 | just started | given, after green CI |
  | #283 | `fix/contact-day-after-erasure` (KI-83) | #282 | just started | given, after green CI |
  | the PR of DEC-135 | `fix/release-clears-realtor-mark` (this memory rides in it) | #283 | see the PR | none |
- How they merge: in this order with a merge commit; retarget the next one to `main` (`gh pr edit <n> --base main`) before the base branch is deleted, or GitHub closes it. An `e2e` run takes 35 to 45 minutes.
- No other worktree. Dependabot #5 stays open. `main` is not deployable until the hosts run PHP 8.6 (unchanged).
- WP-71: the command and the documents are built; the launch waits for the seven blockers of `docs/launch/checklist.md`, section 1. WP-66 waits for Q-BOT-046, WP-87 for the operator.
- Next numbers: DEC-136, AM-139, KI-85, ADR-0024, WP-95.
- Verify: `gh pr list`; `cd backend && php artisan test --compact --parallel --processes=5`; `scripts/security/scan-secrets.sh tree`.

## Done this session
- WP-70: the owed tests, the review of WP-63 and WP-70 and its fixes (#280), cross-spawn (#279). Results: `docs/security/checklist.md`.
- The security review of the owner cabinet (rows 45, 51 – 53) by `security-reviewer`: one high finding in two parts, one medium, five low. Fixed in `fix/owner-cabinet-review`: a release settles the votes on the listing, photo deletions are tried again and swept (`owner:sweep-photos`), `404` for a listing never published, `access:block` names public listings.
- WP-71: `php artisan launch:check` and `docs/launch/`.
- KI-83: a contact day closed after an erasure stays closed; two tests that fail without the fix.
- DEC-135 (KI-84): `owner:release` takes the realtor mark off the owner's number.
- Run by the lead with all of it: the backend suite 11 106 tests, 10 943 passed, 163 skipped (the Pgsql group); the Pgsql group 131 passed; votes, moderation, requests and launch on PostgreSQL 177 passed; PHPStan 0 errors; `openapi:check` exit 0. The new tests of the release and of the hold during a write fail without the fixes.
- `launch:check` on the local stack: 5 ok, 6 `FAIL` for local reasons (stubs, radars off, no bot, Horizon stopped).
- **Not run:** the whole Playwright suite locally (CI runs it); anything on staging or production; the three drills.

## Waiting for the developer (do NOT start on your own)
1. The merge word for the PR of DEC-135 (`fix/release-clears-realtor-mark`).
2. The values of `CONTACT_SOFT_LIMIT` and `CONTACT_HARD_LIMIT` (DEC-19), before the owner cabinet goes on on production.
3. Product owner: how long after a click it may be linked to an account (today 7 days; an hour or a day would do); the event name `Subscribe` for a free radar; the open questions of `docs/legal/privacy-facts.md`; the contacts in `docs/security/incident.md`. The low findings C3 – C6 of the cabinet's review. For WP-71: the three announcement texts, the day with the operator, the approver of the five flags of DEC-58. The lawyer: the questions in the same file, 2 and 4 before Meta ads are on.
4. Production track, for WP-70: a Laravel scheduler on the servers (no retention rule runs without it, the 7 days of the ad clicks included), the access logs of `/call/` and `/go/`, `X-Frame-Options` of the Mini App, the scrape with `METRICS_*`, `security:check` on both servers (it now also asks for `APP_DEBUG=false` and explicit `https` origins). For WP-63: the migration `ad_clicks`, nginx `/go/`, the keys left blank.
5. The keys `META_*` and `METRICS_*` are not in the local `backend/.env` (an edit asks first).
6. Unchanged: PHP 8.6 on the hosts, the owner-label words, `ListingCardKeyboard::agentShown`, the privacy page's verified-owner wording, the radar link from Telegram, the landing's hosts and Lighthouse.

## Gotchas learned this session
- CI runs the Feature suites on PostgreSQL (`backend.yml` sets `DB_CONNECTION`), local runs use SQLite: a test that names the `sqlite` connection is green here and red there. To run a file on PostgreSQL set `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=homi_test DB_USERNAME=$USER DB_PASSWORD=` in the command; the host in the local `.env` is another machine.
- An exception in `failed_jobs` keeps the arguments of its trace: mark a chat id `#[\SensitiveParameter]`, `PersonalWrites::run()` alone is not enough.
- A new synthetic secret in a test fails the secret scan of the pull request: build it at run time, or add a reviewed row to `scripts/security/secret-allowlist.txt`. The scan reads every commit of the pull request.
- Playwright: after a tap low in the feed the tab bar is folded away; scroll to the top before using it.
- `backend/vendor` holds `league/commonmark` 2.11.2 and the lock file 2.11.1; the cause is unverified. Never stage `composer.lock`.
- Tests that use `Storage::fake` share one folder: never run several plain `php artisan test` processes over them at once; `--parallel` isolates them.

## Active subagent work at handoff
- None. No server of this session is left running.
