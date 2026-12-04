---
updated: 2026-12-04 (WP-84 merged: part A #156 `22c13ad`, part B #158 `3b4e4df`, env keys #154, #157; next WP-85)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-04: «продолжай WP-90»; «продолжай по плану»; «после зелёного CI сливай #153».

## State at handoff
- `main` = `3b4e4df` (#158). This memory PR: branch `chore/session-save-wp84`, worktree `.worktrees/session-wp84`; remove both by hand after its merge. No other worktree is left.
- **WP-84 is WAITING** (queue row): PostGIS 3.7 in the database before the deploy, twelve additive migrations (`2026_12_03_231834` … `2026_12_04_100007`), `geo:load-boundaries`, `SHOWN_POINT_SECRET`, `ERASURE_SUBJECT_KEY`, `OWNER_MODERATOR_IDS`, the scheduler entries, PostgreSQL parameter logging off — the specification's two Handoff sections.
- **Next package: WP-85** (contact requests), first not-`DONE` row after WP-84 in queue order; check `gh pr list` first.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`); not fast-forwarded.
- Verify (from a worktree's `backend/`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (5 073 tests, 4 988 passed, 84 skipped, `ExampleTest` red: no Vite manifest in a worktree); the same with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD=` (5 072 of 5 073) and `--testsuite=Pgsql --fail-on-skipped` (84); `vendor/bin/phpstan analyse` (0); `APP_ENV=testing APP_NAME=HOMI` + the pgsql variables: `migrate:fresh --force`, `composer openapi:check` (exit 0). All run on `a456accc` by this session.

## Done this session
- WP-84 part A (#156) and part B (#158) merged after green CI (`gh pr checks`: #156 e2e 47m21s, #158 ci 5m47s / e2e 44m45s); #157 (`OWNER_MODERATOR_IDS`) merged on green CI. #156 merged without `--delete-branch` while part B stood on it, its branch deleted after.
- Part B: a security review (2 medium, 7 low, 3 info) and a specification review (4 bugs, 11 gaps, 3 false As-built statements, 3 nits), fix round 1 (`a8b6c8d4`, docs `2eb263b4`, tests `ae8172ac` by an `executor` subagent, re-run here: 364 + 20 passed); a narrow re-review by `executor` (2 medium, 6 low, 4 info), fix round 2 (`a456accc`). Each key fix mutation-checked here (listed in #158's body).
- `PhotoReferenceTest`'s earlier flake not reproduced: 12 isolated runs on part A, all green (it showed only when two runs shared a worktree's fake disk).

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`:** the WP-46/47 migrations and now WP-84's twelve (PostGIS first: `CREATE EXTENSION postgis` in `homi_db` is the developer's step). Until then local e2e signs in with `502`.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Local `backend/.env`:** the keys of #140, #144, #154 (`SHOWN_POINT_SECRET=`) and #157 (`OWNER_MODERATOR_IDS=`); blank works locally. Hand a `! printf … >> backend/.env` line; agents cannot edit `.env`.
4. A copy of legacy's owners' page before WP-61 (DEC-121, Q-LND-012).
5. One real `initData` of the dev bot checked with the WP-40 script (pass/fail only).
6. Product owner, legal: `config/votes.php` (DEC-112); WP-45/46 Handoff items; WP-61 profiles and `logo-512.png`; WP-70 checks (DEC-124); DEC-87 consent text before the cabinet's production switch-on; WP-84's choices to review (#158 body: a hold keeps the stored status, demand differencing under DEC-84, votes keep the owner's author key).
7. Shared-file PRs proposed, not opened: P-N3 (`supervisor-radar` timeout vs `retry_after`); CLAUDE.md sentences for WP-40 … WP-47, WP-84 and WP-90.
8. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- A class declared in a Pest file is unknown to a `concurrently()` child (it does not load the test file): put it in `tests/Support` (`SlowPlaceLookup`).
- `env()` turns `null`, `false`, `empty` into nothing: read a fail-closed allow-list raw (`Env::getRepository()->get()`).
- A background Bash command starts in the session's current directory: use absolute paths in it (one run died on `cd backend`).
- Two test runs in one worktree share its fake disks (`storage/framework/testing`): never run tests there while a subagent does.
- `scripts/ai/run.py exec --role review` hands over to `claude:executor` while KI-73 lasts.
- Next numbers: DEC-125, AM-139, KI-75, ADR-0022, WP-64.

## Active subagent work at handoff
- None running.
