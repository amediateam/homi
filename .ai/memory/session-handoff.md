---
updated: 2026-12-24, second session (WP-63 Meta ads built without tests and gates: #275 env keys, #276 code; WP-70 scoped, not started)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24, this session: «давай ускоримся, никаких тестов, никаких гейтов, только разработка по плану». Read as: no new test files, no local suites, PHPStan, lint or e2e, no review rounds. It was said for this session; ask before applying it to the next one.
- 2026-12-24, end: «на сегодня все! завтра продолжим новые задачи не делай запомни где остоновились и сохрани сессию».
- Merge permission is given per PR. None was given for #274, #275 or #276.

## State at handoff
- `main` = `f609c97d`. The main checkout is on `feat/wp-63-meta-ads`, clean; no other worktree.
- **#275** `chore/wp-63-env-keys` (`4f8c1f39`, base `main`): six blank `META_*` keys in `backend/.env.example` and `environments.md`. At the save: `ci` pass, `e2e` pending.
- **#276** `feat/wp-63-meta-ads` (base #275's branch; four code and docs commits to `5b599680`, then this memory): WP-63, queue row `REVIEW`. At the save: `ci` and `e2e` pending — **the first run of anything**, expect red. Merge order by rule 8: #275 without deleting its branch, retarget #276 to `main`, then delete.
- **#274** (the colleague's, KI-77): `ci` pass, `e2e` pending at the save. Its note says: merge once green, delete the branch, look at the `frontend` run on `main`. It rewrites this file too: after it merges, merge `main` into `feat/wp-63-meta-ads` and keep this version.
- Dependabot #5 stays open. `main` is not deployable until the hosts run PHP 8.6 (unchanged).
- **Next: WP-70** (hardening), not started, no branch. Without tests its code part is: (A) `App\Logging\{RedactSecrets,AddRedaction}` and `config/logging.php`; (B) `security:check`, `perf:burst`, `GET /api/internal/metrics` with a new `config/metrics.php` (`token`, `allowed_ips`) and the scheduler heartbeat; (C) `scripts/security/*.sh`, `scripts/perf/bundle-size.mjs`, the audit and scan steps of CI, the ESLint rule for `dangerouslySetInnerHTML`, `audit-exceptions.md`, `licences.md`; (D) `docs/security/{checklist,rate-limits,secrets,public-env,incident}.md`, `docs/testing/performance.md`, `docs/legal/privacy-facts.md`. Planned: four `executor` agents on disjoint files, at most three at once; the branch from #276's; `config/logging.php` and the keys `METRICS_TOKEN`, `METRICS_ALLOWED_IPS` in one small shared-files PR. Its nine test files, the matrices and the legal texts stay owed.
- WP-66 waits for Q-BOT-046; WP-71 is the launch. Next numbers: DEC-135, AM-139, KI-83, ADR-0024, WP-95.
- Verify: `gh pr checks 276`; `git log --oneline main..feat/wp-63-meta-ads`; in `backend`, `php artisan route:list --path=go`.

## Done this session
- `git pull --ff-only`: 88 commits, `main` at `f609c97d`; `composer install`, `pnpm install --frozen-lockfile` (exit 0). The stale worktree `.worktrees/wp61b` and three merged local branches removed (`git merge-base --is-ancestor` first).
- WP-63 built by a workflow: one agent read Meta's Conversions API documentation, three `executor` agents wrote disjoint parts over one PHP contract (`MetaAds`, `MetaEvent`, `MetaConversions`, `AdAttribution`). Details, corrections and five open points are in the specification's "Open points" and "Handoff".
- Run by the lead through the HTTP kernel in `tinker`: every row of the case table of `/go` → `302`, `no-store`, no cookie, a row only for a valid click with the switch on; the parser → kind `ad`, `raw` without the click part; `botStarted()` linked the row and queued one job, a second call none; `GET /reference` has `meta_ads`. `composer openapi:export` and `pnpm types:generate` ran (`openapi.json` +4 lines).
- **Not run:** the tests 1 – 8 of WP-63 (not written), the `security-reviewer` pass, Pest, PHPStan, Vitest, lint, typecheck, e2e, the job itself, the first-radar listener, the landing page with the section. Agents report `php -l` and `pint --test` clean (reported, not re-run).
- Local `homi_db`: `create_ad_clicks_table` applied after a dump (`~/Documents/homi-db-backups/homi_db-20261224-035839.dump`, exit 0, 39 MB; a restore was not tried).

## Waiting for the developer (do NOT start on your own)
1. The word to merge #275 and #276 (and #274), and whether a red CI of #276 is fixed first: its checks are the only gate WP-63 has had.
2. Whether «никаких тестов, никаких гейтов» holds for WP-70, most of which is tests and checks.
3. Product owner: Meta describes `Subscribe` as a paid subscription — confirm it for a free radar, or name another event.
4. The six `META_*` keys are not in the local `backend/.env` (an edit asks first); `make dev-check` may name them once #275 is in.
5. Production track, for WP-63: the migration `ad_clicks` before or with the deploy, nginx `/go/` on the landing's hosts without the query string in logs, the keys left blank.
6. Unchanged: the six points of the previous handoff (PHP 8.6 on the hosts, the owner-label words, `ListingCardKeyboard::agentShown`, the privacy page's verified-owner wording, the radar link from Telegram, the landing's hosts and Lighthouse).

## Gotchas learned this session
- The database server runs PostgreSQL 19.0: dump with `/opt/homebrew/opt/postgresql@19/bin/pg_dump`; the default `pg_dump` is 18.7 and refuses.
- `composer install` rewrote `backend/composer.lock` (`league/commonmark` 2.11.1 → 2.11.2); the lock was restored with `git checkout`, the vendor folder holds 2.11.2. The cause is unverified.
- With no bot name in the local config `/go` answers `503`: set `brand.bot_username` in the process to try it.
- `ErasureFixtures::fullUser()` now creates an ad click, so `MetaAds::disclosed()` is true in every test that uses it.
- Legacy's privacy page links only Meta's privacy policy; the ad settings have no link there. Read it with `svn cat -r 46`.
- A workflow's result file is not plain JSON: read the agents' reports from its `journal.jsonl`.

## Active subagent work at handoff
- None. No server of this session is left running.
