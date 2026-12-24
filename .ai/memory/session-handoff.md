---
updated: 2026-12-24, third session (WP-63 merged as #276; WP-70's code, CI steps and documents built without tests: #277 shared files, then the PR of `feat/wp-70-hardening`)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24: «давай ускоримся, никаких тестов, никаких гейтов, только разработка по плану». Read as: no new test files, no local suites, PHPStan, lint or e2e, no review rounds. Applied to WP-63 and, the same day, to WP-70 («1-2 добей сегодня»). Ask before applying it to the next package.
- Merge permission is given per PR. 2026-12-24: «сливай #277 и PR WP-70 после зелёного CI».

## State at handoff
- Merged on 2026-12-24 after green `ci` and `e2e`: #275 `16e4af43`, #274 `c01e5816`, **#276** `bbc48e83` (WP-63). Their branches are deleted.
- **#277** `chore/wp-70-shared` (log redaction, `config/logging.php`, the keys `METRICS_*`): `ci` green, `e2e` running when this was written.
- **The PR of `feat/wp-70-hardening`** (this memory rides in it) contains #277 and is merged after it. The developer's word covers both: merge on green `ci` and `e2e`, delete the branch, look at the runs on `main`. If this file is read on `main`, that has happened.
- No other worktree. Dependabot #5 stays open. `main` is not deployable until the hosts run PHP 8.6 (unchanged).
- **WP-70 is not finished** (`IN_PROGRESS` in the queue): its tests, those of WP-63 and both security reviews are owed. The list is in `docs/security/checklist.md` ("Owed tests"). WP-71 (launch) waits for it; WP-66 waits for Q-BOT-046.
- Next numbers: DEC-135, AM-139, KI-84, ADR-0024, WP-95.
- Verify: `gh pr list`; `cd backend && php artisan security:check`; `scripts/security/scan-secrets.sh tree`.

## Done this session
- #276 merged. WP-70 built: the lead wrote the log redaction; three `executor` agents wrote the commands and the metrics endpoint, the scripts and the CI steps, and the documents. The lead read the diffs.
- Run by the lead: the redaction through the `stack` channel with 12 synthetic values, none left in the line; the previous application key in `tinker` → `[redacted]`; Pint on the changed PHP files.
- Reported by the agents, not re-run: `security:check` locally exit 0, with missing settings on `staging` / `production` exit 1; the endpoint 200 / 404 / 503; `perf:burst` over 18 methods; the scanners on planted fakes; `composer audit` and `pnpm audit --prod` clean.
- **Not run:** Pest, PHPStan, Vitest, lint, typecheck and e2e locally (CI only); any script against staging or production; any measurement.

## Waiting for the developer (do NOT start on your own)
1. Whether the owed tests and the security reviews of WP-63 and WP-70 are written next. Without them WP-71 stays blocked.
2. `cross-spawn` 7.1.1 in `frontend/pnpm-lock.yaml` (a dependency change): it clears one critical and two high advisories of the development tools.
3. KI-83, a one-line fix of the contact quota with its test, in its own PR.
4. Product owner: the event name `Subscribe` for a free radar; the open questions of `docs/legal/privacy-facts.md`; the contacts in `docs/security/incident.md`. The lawyer: the questions in the same file.
5. Production track, for WP-70: a Laravel scheduler on the servers (no retention rule runs without it, the 7 days of the ad clicks included), the access logs of `/call/` and `/go/`, `X-Frame-Options` of the Mini App, the scrape with `METRICS_*`, `security:check` on both servers. For WP-63: the migration `ad_clicks`, nginx `/go/`, the keys left blank.
6. The keys `META_*` and `METRICS_*` are not in the local `backend/.env` (an edit asks first).
7. Unchanged: PHP 8.6 on the hosts, the owner-label words, `ListingCardKeyboard::agentShown`, the privacy page's verified-owner wording, the radar link from Telegram, the landing's hosts and Lighthouse.

## Gotchas learned this session
- A new synthetic secret in a test fails the secret scan of the pull request: add a reviewed row to `scripts/security/secret-allowlist.txt`. A new `NEXT_PUBLIC_` name needs a row in `docs/security/public-env.md`.
- The scan reads every commit of the pull request: a secret removed by a later commit is still found and has to be rotated.
- `perf:burst` with its default of 200 requests exceeds the API's own limits and shows `429`: use fewer `--requests`.
- The database server runs PostgreSQL 19.0: dump with `/opt/homebrew/opt/postgresql@19/bin/pg_dump`.
- `backend/vendor` holds `league/commonmark` 2.11.2 and the lock file 2.11.1; the cause is unverified. Never stage `composer.lock`.

## Active subagent work at handoff
- None. No server of this session is left running.
