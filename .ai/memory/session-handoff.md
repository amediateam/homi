---
updated: 2026-12-04 (WP-85 contact requests merged as #161 `62380ea`, env keys #160, DEC-125 follow-up #162 `0bbef76`; next WP-86)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-04: «продолжай WP-90»; «продолжай по плану»; «после зелёного CI сливай #153»; DEC-125 «Блок оператора и отметки» (`docs/migration/decisions/2026-12-04-developer-answers.md`).

## State at handoff
- `main` = `0bbef76` (#162). This memory PR: branch `chore/session-save-wp85`, worktree `.worktrees/session-wp85`; remove both by hand after its merge. The WP-85 worktrees and branches are removed (locally and on GitHub). A folder `.worktrees/wp47review` that `git worktree list` does not show was left untouched (not made in this part of the session).
- **WP-85 is WAITING** (queue row): the four additive migrations of its Handoff (`2026_12_04_113703`, `…113705`, `…113706`, `2026_12_04_144712_add_request_carry_to_erasure_requests_table`), the four `REQUEST_*` keys of #160 blank; nothing is switched on.
- **Next package: WP-86** (the mixed feed), first not-`DONE` row after WP-85 in queue order; check `gh pr list` first.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`); not fast-forwarded.
- Verify (from a worktree's `backend/`, `vendor` copied in): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (5 363 tests, 5 271 passed, 91 skipped, `ExampleTest` red: no Vite manifest in a worktree); the same with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD=` (5 362 of 5 363) and `--testsuite=Pgsql --fail-on-skipped` (91); `vendor/bin/phpstan analyse` (0); `APP_ENV=testing APP_NAME=HOMI` + the pgsql variables: `migrate:fresh --force`, `composer openapi:check` (exit 0). All run on `d747ca3d` by this session.

## Done this session (since the WP-84 save #159)
- #160 (WP-85 env keys) merged. **WP-85 (#161)**: built, then a security and a specification review, fix round 1 (`87206df8`, `2696768c`), a narrow re-review (1 medium: the new listing lock inverted the cabinet's account → listing order) and fix round 2 (`4cb39bb2`, `cd0a5584`; `RequestLockOrderTest` turns red without the account lock). Mutation checks: 17 + 12 + 6 single mutations, all red. CI green (`gh pr checks`), merged at `5e78ec6f`.
- **DEC-125** (the reviews' open M1) asked after the merge, one question with options; answer «Блок оператора и отметки» (not the recommended option). Built as #162: `erasure_requests.requests_blocked_at` and `seeker_marks` (a number of owners within 30 days, no owner; cleared by `privacy:purge-operational` 30 days after the erasure), the ledger's copy fields for `user` objects only, the request block back at a first contact, the warning counting the carried number. A narrow security review: no high; its M1 (the first build kept mark times, more than «число») fixed before the merge, with L3 … L5, I2, I4, T1. 16 mutations red. CI green on e2e attempt 2 (KI-63 again), merged at `d747ca3d`.

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`:** the WP-46/47 and WP-84 migrations and now WP-85's four (PostGIS first: `CREATE EXTENSION postgis` in `homi_db` is the developer's step). Until then local e2e signs in with `502`.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Local `backend/.env`:** the keys of #140, #144, #154 (`SHOWN_POINT_SECRET=`), #157 (`OWNER_MODERATOR_IDS=`) and #160 (`REQUEST_*`); blank works locally. Hand a `! printf … >> backend/.env` line; agents cannot edit `.env`.
4. A copy of legacy's owners' page before WP-61 (DEC-121, Q-LND-012).
5. One real `initData` of the dev bot checked with the WP-40 script (pass/fail only).
6. Product owner, legal: `config/votes.php` (DEC-112); WP-45/46 Handoff items; WP-61 profiles and `logo-512.png`; WP-70 checks (DEC-124); DEC-87 consent text; WP-84's and WP-85's choices to review (#158, #161, #162 bodies); the privacy policy must say that an erasure keeps an access block (DEC-116) and a request block with the number of owners' marks (DEC-125).
7. Shared-file PRs proposed, not opened: P-N3 (`supervisor-radar` timeout vs `retry_after`); CLAUDE.md sentences for WP-40 … WP-47, WP-84, WP-85 and WP-90.
8. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- A mutation script that restores with `git checkout -- file` wipes uncommitted edits: commit first and restore from a copy. One with a hard-coded `cd` mutates another worktree: run it from the worktree (`MUT_DIR` / `$PWD`).
- A PHP fatal error (memory) in a Pest run prints no JSON result: run the file alone to see which test dies.
- `gh pr checks --watch` can stop on a network error ("can't assign requested address") while a job still runs: wait on `gh run view <id> --json status,conclusion`.
- `scripts/migration/collect_ids.py` always rewrites `docs/migration/data/ids.csv`: commit it when only line numbers moved by your own edits.
- `concurrently()` children do not see the parent's `config()`: pass `erasure.subject_key` (and any other value) into the child.
- Next numbers: DEC-126, AM-139, KI-75, ADR-0022, WP-64.

## Active subagent work at handoff
- None running. The WP-85 test-writing subagent (finished long ago) kept sending its old report again; its tests are in `main` through #161.
