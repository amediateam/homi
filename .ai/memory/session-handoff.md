---
updated: 2026-12-04 (WP-90 merged as #153 `2bb4d44`; WP-84 part A started, its shared-file PR #154 open)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-04 (this session): «продолжай WP-90»; «продолжай по плану»; «после зелёного CI сливай #153».

## State at handoff
- `main` = `2bb4d44` (#153 WP-90). This memory PR: branch `chore/session-save-wp90`, worktree `.worktrees/session-wp90`; remove both by hand after its merge.
- **WP-84 part A in progress** (`docs/migration/wave-1/WP-84-owner-listings-native.md`, two PRs: A = tables, drafts, form, photos, boundaries, place lookup, shown point, leak protections; B = the rest):
  - #154 (branch `chore/wp-84-shared-postgis`, worktree `.worktrees/wp84-shared`): CI database image `postgres:18` → `postgis/postgis:18-3.7`; `SHOWN_POINT_SECRET` in `.env.example` and `environments.md`. Its CI run is the probe of PostGIS objects (`spatial_ref_sys`, views) against `migrate:fresh` and WP-47's table inventories.
  - Branch `feat/wp-84a-owner-listings`, worktree `.worktrees/wp84` from `2bb4d44`: no code yet. Next: step 3 (leak protections with their tests) before the first owner migration.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`); not fast-forwarded (#148 changes `frontend/app/package.json` too).
- Waiting for the production track: WP-40 … WP-47 and WP-90 (their queue rows). WP-90 has no migration; it needs `NEXT_DEPLOYMENT_ID` per deploy and manual Telegram checks (its Handoff).
- PostGIS 3.7.0 is available in the local Homebrew PostgreSQL 18.7 but not installed in `homi_test` (`pg_available_extensions`, this session).
- Verify: the WP-46 recipe (worktree `backend/`, `APP_KEY=… php artisan test --compact`, the pgsql run, `phpstan`, `openapi:check`); frontend `pnpm test`, `pnpm -r lint`, `pnpm -r typecheck`, `pnpm types:check`.

## Done this session
- WP-90 merged as #153 `2bb4d44` after green CI on `a4d3adb2` (`gh pr checks`: ci 3m53s/5m19s, e2e 33m31s). An `executor` review: 1 medium (reload while offline), 4 low — all fixed test-first; four nits kept with reasons (spec As built). Local: phpstan 0 errors, pint pass, `openapi:check` pass, app unit tests 4 527 passed; full backend suite red only in `ExampleTest` (no Vite manifest in a worktree; passes in CI).
- #154 opened (shared files of WP-84 step 2); CI watched in the background.

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`:** the WP-46/47 migrations are missing; until then local e2e signs in with `502` (`relation "access_grants" does not exist`). WP-84 will add PostGIS: `CREATE EXTENSION postgis` in `homi_db` is the developer's step too.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Local `backend/.env`:** the keys of #140, #144 and, after #154, `SHOWN_POINT_SECRET=` (blank works locally). Edits of `.env` are denied to agents: hand a `! printf … >> backend/.env` line.
4. A copy of legacy's owners' page before WP-61 (DEC-121, Q-LND-012).
5. One real `initData` of the dev bot checked with the WP-40 script (pass/fail only).
6. Product owner, legal: `config/votes.php` (DEC-112); WP-45/46 Handoff items; WP-61 profiles and `logo-512.png`; WP-70 checks (DEC-124); DEC-87 consent text before WP-84's production switch-on.
7. Shared-file PRs proposed, not opened: P-N3 (`supervisor-radar` timeout vs `retry_after`); CLAUDE.md sentences for WP-40 … WP-47 and WP-90.
8. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- `gh pr merge --match-head-commit` needs the full 40-character SHA; a short one fails with a GraphQL error.
- A `cd ..` in a compound Bash command moves the session's working directory: `git worktree add` then created `.worktrees/.worktrees/…`; fixed with `git worktree move`. Use absolute paths.
- The fake Telegram routes `t.me` links through `openTelegramLink`, not `openLink` (e2e assertions).
- Turbopack's chunk failure in Next 16.5 is an `Error` named `ChunkLoadError` with the message `Failed to load chunk …`; Next does not handle it itself.
- Next numbers: DEC-125, AM-139, KI-75, ADR-0022, WP-64.

## Active subagent work at handoff
- None running; a background `gh pr checks 154 --watch` of this session.
