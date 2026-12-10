---
updated: 2026-12-06 (WP-54 merged as #182/#185, WP-64 as #183, KI-75 as #184; DEC-128; WP-55 part A building on `feat/wp-55a-radar-screens`)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-06: DEC-126 and DEC-127 «Общий лимит (Рекомендуется)»; DEC-128 «Фильтр и для посуточной» (the tenant filter applies to daily rent too, one rule for the API, the Mini App and the bot). Every merge went through the `gh pr merge` prompt.

## State at handoff
- `main` = `2e85dae` (#185). This memory PR: branch `chore/session-save-wp54`, worktree `.worktrees/save54`; remove both after its merge. The WP-54, WP-64 and KI-75 worktrees and branches are removed, locally and on GitHub.
- **WAITING** (queue rows): WP-52, WP-53 as before; **WP-54** (the migration `2026_12_06_050502` `users.first_radar_tip_sent_at`, `telegram:assets:refresh`, `RADAR_STARTER_ENABLED=true`, `RADAR_REQUIRE_CHAT=true`, `RADAR_CREATION_ENABLED` stays off; spec "Needs" row); **WP-64** (deploy; the staging check whether legacy's server applies `tenant` on daily rent, Q-BOT-027).
- **WP-55 part A** (steps 1–9: `/subs`, radar card, pause, mode, hidden rules, delete, poll, edit) is being built by a `telegram-bot-engineer` subagent in `.worktrees/wp55a`, branch `feat/wp-55a-radar-screens`, stacked on part B's `dcc616aa`. Part B's last fix `b373a644` (merged in `2e85dae`) is not in it yet: merge `origin/main` into it after the builder reports, then reviews, fix round, docs, PR.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits; not fast-forwarded.
- Verify (from a worktree's `backend/`, `vendor` copied with `ditto`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --parallel` and once without `--parallel` as CI does (KI-75); `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`. On WP-54 part B's branch after merging `main` (`922fcbec`): one process with `phpunit.xml` lowered to 448M for the run, 8 381 tests, 8 250 passed, 130 skipped, `ExampleTest` red (no Vite manifest).

## Done this session (since the WP-53 save #181)
- **WP-54 part A (#182):** spec review, fix round, narrow re-review; its A (double tap on «Своя сумма») and B (commands while radars are off mid-wait) fixed test first, both mutation-checked.
- **WP-54 part B (#185):** builder (15 mutations), security review (F1–F8) and spec review (B1, G1–G6) → one fix round (9 mutations, PostgreSQL 111/111 reported, not re-run); integrator merged `main`, fixed B1 for WP-64 and wrote the webhook registrations; narrow re-review → N1 (a legacy daily relax option dropped the tenant) and N4 (lock per user) fixed, N2/N3 in Handoff 5 for WP-57.
- **WP-64 (#183):** built by a `mechanic`, reviewed by an `executor` (approve; stale docblocks, an e2e apply case and the flag's warning added). DEC-128 notes in BR-API-029, C-01, DEV-017, WP-12, WP-25, WP-54.
- **KI-75 (#184):** root cause found — without OPcache every boot recompiled config and route closures (≈17–19 KiB per test) plus Scramble's static caches (≈49 MiB). Integrator's control: at 384M the suite passes with the fix and dies without it (`AuthorKeyTest`).

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`** (WP-46/47, WP-50, WP-52, WP-53, WP-54, WP-84, WP-85 migrations; PostGIS first) and the local `backend/.env` keys of #140 … #178 (blank works locally); hand a `! printf … >> backend/.env` line.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Product owner:** `TELEGRAM_SUPPORT_USERNAME`, the privacy e-mail, attribution retention (WP-52 Handoff); WP-53 card style (DEC-57 open point) and whether «Скрыть похожие» shows while radars are off. The proofreader: uz/en drafts in `translation-status.json`.
4. Earlier points unchanged: legacy's owners' page before WP-61; one real `initData` check; WP-86 Handoff "Open"; `config/votes.php` (DEC-112); the privacy lines of DEC-116/125.
5. **Shared-file PRs proposed, not opened:** OPcache for the CLI in CI (KI-75, ≈223 MB peak); CLAUDE.md sentences for WP-40 … WP-54, WP-64, WP-84 … WP-90; P-N3 (`supervisor-radar` timeout).
6. Dependabot and `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- `scripts/ai/run.py --diff` diffs against the local `main`; with a stale main it sends every merged PR. Attach `git diff origin/main...HEAD` instead (KI-73); Codex still refuses its model.
- Since #184 the test config and routes are cached once per process: a test cannot re-read config files through a new app, and the Pgsql suite never runs with `--parallel`.
- After a dependency package lands (WP-64), re-run the stacked branch's tests: a text-clean merge can still flip assertions (B1).
- Next numbers: DEC-129, AM-139, KI-76, ADR-0022, WP-65.

## Active subagent work at handoff
- WP-55 part A builder (`telegram-bot-engineer`) in `.worktrees/wp55a`; no commit by it.
