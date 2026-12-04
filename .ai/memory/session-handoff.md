---
updated: 2026-12-05 (WP-86 mixed feed merged as #164 `cd1ec15`; #165 `2a40de2` RequestLimiterTest order fix; next WP-48)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-04: «продолжай WP-90»; «продолжай по плану»; «после зелёного CI сливай #153»; DEC-125 «Блок оператора и отметки».

## State at handoff
- `main` = `cd1ec15` (#164 WP-86), after `2a40de2` (#165). This memory PR: branch `chore/session-save-wp86`, worktree `.worktrees/session-wp86`; remove both by hand after its merge. The WP-86 and #165 worktrees and branches are removed (locally and on GitHub).
- **WP-86 is WAITING** (queue row): the regular deploy, no migration, env key or flag change.
- **Next package: WP-48** (stubs off: contract tests across drivers, flags to real sources), first not-`DONE` row after WP-86; check `gh pr list` first.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`); not fast-forwarded.
- Verify (from a worktree's `backend/`, `vendor` copied in with `cp -Rc`): `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (5 951 of 5 952, `ExampleTest` red: no Vite manifest in a worktree), `--testsuite=Pgsql --fail-on-skipped` (96); `vendor/bin/phpstan analyse --memory-limit=2G` (0); `APP_ENV=testing APP_NAME=HOMI` + the pgsql variables: `migrate:fresh --force`, `composer openapi:check` (exit 0). All run on `f92e1996` by this session.

## Done this session (since the WP-85 save #163)
- **WP-86 (#164):** built in stages (core, routing, test kit, tests by `mechanic`), then a security review (F1–F9), a specification review with probes (5 bugs, 5 gaps) and a narrow security re-review (R1 medium: a replayed purge kept the native ref). Fixed: native refs retired on erase, purge and replay; the radar send check of a native number; personal writes through the card source; the trimmed unlisted card; the fail-closed raw switch; the legacy cursor's anchor (re-read pages neither repeat nor skip); keyless order and the price text; the author key after a phone change; no card for a never-published listing; Remember under the listing's lock; one legacy read at most for an anchor. Every fix mutation-checked (red). CI and e2e green on the first attempt; merged at `f92e1996`.
- **#165:** `RequestLimiterTest` (WP-85) failed whenever it was the first test of its process to use the erasure stand-in key (alone, or first in a `--parallel` worker; red on `origin/main` too); it now sets `erasure.subject_key`. CI green, merged.

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`** (WP-46/47, WP-84, WP-85 migrations; PostGIS first: `CREATE EXTENSION postgis`). WP-86's Mini App walk (step 10) waits for it or for staging.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Local `backend/.env`:** the keys of #140, #144, #154 (`SHOWN_POINT_SECRET=`), #157 (`OWNER_MODERATOR_IDS=`) and #160 (`REQUEST_*`); blank works locally. Hand a `! printf … >> backend/.env` line; agents cannot edit `.env`.
4. A copy of legacy's owners' page before WP-61 (DEC-121, Q-LND-012).
5. One real `initData` of the dev bot checked with the WP-40 script (pass/fail only).
6. **Product owner:** WP-86 Handoff "Open" 1–7 (keyless `new` order and the radar poll, F3 block linkage, F7 two digits, room vs one-room median, a resumed listing's `published_at`, the cap before filters, the `since` boundary) and the WP-80/85 points R4/R7 there; earlier: `config/votes.php` (DEC-112), WP-45/46 Handoff items, WP-61 profiles, WP-70 checks (DEC-124), DEC-87 consent text, WP-84/85 choices to review, the privacy-policy lines of DEC-116 and DEC-125.
7. **Shared-file PRs proposed, not opened:** `.env.example` comment of `OWNER_LISTINGS_PUBLIC` (now fails closed: only blank/`true`/`1`/`yes`/`on` are on); P-N3 (`supervisor-radar` timeout vs `retry_after`); CLAUDE.md sentences for WP-40 … WP-47, WP-84 … WP-86 and WP-90.
8. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- zsh does not split an unquoted `$T`: pass a test command to a mutation script as an array (`T=(php artisan test …)`, `"${T[@]}"`), or every mutation reports RED without running.
- Pest helper functions are global across files: a second `leakFound()` is a fatal redeclare in the full suite only. Prefix them per file.
- `use ArrayObject;` in a test file without a namespace warns ("no effect"), which fails a `--parallel` run although a single-file run passes.
- `env()` turns `null`, `(null)`, `empty` into nothing: read a fail-closed switch raw with `Env::getRepository()->get()`.
- A single-file run can fail on a once-per-process log (`SubjectKey`'s stand-in warning) that the full single-process CI run hides.
- Next numbers: DEC-126, AM-139, KI-75, ADR-0022, WP-64.

## Active subagent work at handoff
- None running.
