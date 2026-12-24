---
updated: 2026-12-24, fourth session (WP-70: #277 merged, #278 and #279 open, tests and review fixes in `feat/wp-70-tests`)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24: «никаких тестов, никаких гейтов, только разработка по плану» covered WP-63 and the first build of WP-70 only. Later that day: «да, пиши недостающие тесты и обнови cross-spawn», so tests are written and run again. Ask before skipping them for another package.
- Merge permission is given per PR. 2026-12-24: «сливай #277 и PR WP-70 после зелёного CI» = #277 (merged) and #278.

## State at handoff
- Merged on 2026-12-24: #275 `16e4af43`, #274 `c01e5816`, #276 `bbc48e83` (WP-63), #277 `7d90db73` (log redaction).
- The stack, merged in this order, each retargeted to `main` before its base branch is deleted: **#278** `feat/wp-70-hardening` (merge word given: on green `ci` and `e2e`) → **#279** `chore/wp-70-cross-spawn` (no merge word yet) → **the PR of `feat/wp-70-tests`** (this memory rides in it; no merge word yet).
- No other worktree. Dependabot #5 stays open. `main` is not deployable until the hosts run PHP 8.6 (unchanged).
- WP-71 (launch) waits for the server checks, the legal texts and the review of the owner cabinet; WP-66 waits for Q-BOT-046.
- Next numbers: DEC-135, AM-139, KI-84, ADR-0024, WP-95.
- Verify: `gh pr list`; `cd backend && php artisan test --compact --parallel --processes=5`; `scripts/security/scan-secrets.sh tree`.

## Done this session
- The owed tests of WP-63 and WP-70 (three `executor` agents; the browser specs and `scripts/security/test_scans.py` by the lead) and the review of both packages by `security-reviewer`: no critical or high finding. Findings and results: `docs/security/checklist.md` ("Security review").
- Run by the lead after the fixes: the backend suite 11 048 tests, 10 885 passed, 163 skipped (the Pgsql group); PHPStan 0 errors; on PostgreSQL the security, ads, HTTP and delivery tests 1 236 passed and the Pgsql group 131 passed; `security.spec.ts` 4 of 4 and the landing's `csp.spec.ts`; `test_scans.py` 12 of 12; both secret scans PASS.
- **Not run:** the whole Playwright suite locally (CI runs it); any script against staging or production; any measurement.

## Waiting for the developer (do NOT start on your own)
1. The merge word for #279 and for the PR of `feat/wp-70-tests`.
2. KI-83, a one-line fix of the contact quota with its test, in its own PR.
3. Product owner: how long after a click it may be linked to an account (today 7 days; an hour or a day would do); the event name `Subscribe` for a free radar; the open questions of `docs/legal/privacy-facts.md`; the contacts in `docs/security/incident.md`. The lawyer: the questions in the same file, 2 and 4 before Meta ads are on.
4. Production track, for WP-70: a Laravel scheduler on the servers (no retention rule runs without it, the 7 days of the ad clicks included), the access logs of `/call/` and `/go/`, `X-Frame-Options` of the Mini App, the scrape with `METRICS_*`, `security:check` on both servers (it now also asks for `APP_DEBUG=false` and explicit `https` origins). For WP-63: the migration `ad_clicks`, nginx `/go/`, the keys left blank.
5. The keys `META_*` and `METRICS_*` are not in the local `backend/.env` (an edit asks first).
6. Unchanged: PHP 8.6 on the hosts, the owner-label words, `ListingCardKeyboard::agentShown`, the privacy page's verified-owner wording, the radar link from Telegram, the landing's hosts and Lighthouse.

## Gotchas learned this session
- CI runs the Feature suites on PostgreSQL (`backend.yml` sets `DB_CONNECTION`), local runs use SQLite: a test that names the `sqlite` connection is green here and red there. To run a file on PostgreSQL set `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=homi_test DB_USERNAME=$USER DB_PASSWORD=` in the command; the host in the local `.env` is another machine.
- An exception in `failed_jobs` keeps the arguments of its trace: mark a chat id `#[\SensitiveParameter]`, `PersonalWrites::run()` alone is not enough.
- A new synthetic secret in a test fails the secret scan of the pull request: build it at run time, or add a reviewed row to `scripts/security/secret-allowlist.txt`. The scan reads every commit of the pull request.
- Playwright: after a tap low in the feed the tab bar is folded away; scroll to the top before using it.
- `backend/vendor` holds `league/commonmark` 2.11.2 and the lock file 2.11.1; the cause is unverified. Never stage `composer.lock`.

## Active subagent work at handoff
- None. No server of this session is left running.
