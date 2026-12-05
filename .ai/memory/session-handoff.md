---
updated: 2026-12-06 (WP-51 bot core merged as #172 `88a7e59` and #173 `fcc1462`; WP-50 #169/#170; WP-48 part A #167; next WP-52)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-04: «продолжай WP-90»; «продолжай по плану»; «после зелёного CI сливай #153»; DEC-125 «Блок оператора и отметки».
- No new user message since the WP-86 save; every merge since went through the `gh pr merge` prompt.

## State at handoff
- `main` = `fcc1462` (#173). This memory PR: branch `chore/session-save-wp51`, worktree `.worktrees/session-wp51`; remove both after its merge. Every WP-48/50/51 worktree and branch is removed (locally and on GitHub).
- **WAITING** (queue rows): WP-48 (part B is the production track's), WP-50 (migrations, keys, scheduler, `setWebhook`, staging check), WP-51 (regular deploy with WP-50, no migration; brand/bot env values; optionally `TELEGRAM_STICKER_SET` + `telegram:assets:refresh`).
- **Next package: WP-52** (start, commands, language, reachability), the first `TODO` row; it registers the first handlers, so the deployed bot stops being silent. Read WP-51's "As built (part A/B)" and Handoff items 3, 5, 6 first (handler rules: idempotent `handle()`, `accepts()` checks `sid` and step, group limits in `NonPrivateHandler`).
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`); not fast-forwarded.
- Verify (from a worktree's `backend/`, `vendor` copied in with `cp -Rc`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --parallel --processes=8` (7 205 tests, `ExampleTest` red: no Vite manifest) **and once without `--parallel`, as CI** (KI-75); `vendor/bin/phpstan analyse --memory-limit=2G` (0); `vendor/bin/pint --test`; `vp check` with `backend/node_modules` symlinked from the main checkout (then unlink). Run on `e36583bb` by this session.

## Done this session (since the WP-86 save #166)
- **WP-48 part A (#167):** the contract tests across drivers (`tests/Feature/Contract/`). Merged on green CI.
- **WP-50 (#168 env, #169 part A, #170 part B):** webhook, ledger, Bot API client, metrics, `telegram:webhook`/`health`. Several review rounds; #169 first failed CI (33 × 404) because a test refreshed the app with the env key unset, after which Dotenv's ImmutableWriter owned the key — rewritten with `EnvOverride::with(…, fn () => require config_path(…))`.
- **WP-51 (#171 env, #172 part A, #173 part B):** built by one `executor` subagent; per part a security review, a specification review, one fix round, a narrow re-review, a second fix round; every fix test-first and mutation-checked (the integrator re-ran key mutations: `language_code` rule, notice cap, group button answer, Telescope exception filter, codec length, URL allow-list, `begin()` idempotency — all red). DEC-54 applied to the hints of TXT-BOT-016/017 (no new DEC). CI and e2e green before each merge.
- Found and fixed while doing it: CI's `vp check` formats JSON fixtures (generated fixtures must go through `vp fmt`); the single-process memory leak of bound Telescope callbacks (KI-75).

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`** (WP-46/47, WP-50, WP-84, WP-85 migrations; PostGIS first). Local `backend/.env` keys of #140, #144, #154, #157, #160, #168, #171 (blank works locally); hand a `! printf … >> backend/.env` line.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Product owner, release gates (WP-51 Handoff 1–2):** `TELEGRAM_SUPPORT_USERNAME` and the contact e-mail of `privacy.text`; `privacy.text` is legacy's word for word (PostHog on EU servers, 180/90-day retention) and must be rewritten for HOMI in WP-56. The proofreader: uz/en drafts in `translation-status.json`.
4. Earlier points unchanged: legacy's owners' page before WP-61; one real `initData` check; WP-86 Handoff "Open" 1–7; `config/votes.php` (DEC-112); the privacy lines of DEC-116/125.
5. **Shared-file PRs proposed, not opened:** CLAUDE.md sentences for WP-40 … WP-51 and WP-84 … WP-90; `.env.example` comment of `OWNER_LISTINGS_PUBLIC`; P-N3 (`supervisor-radar` timeout); raising `phpunit.xml`'s `memory_limit` if KI-75 bites again.
6. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- CI runs the backend suite in one process at 512 MB; `--parallel` locally hides memory growth (KI-75). Static closures for every callback a provider hands to a static registry.
- Pest `toOnlyBeUsedIn()` parses every class (≈120 MB); `ignoring()` drops the name as a dependency too, so `expect(ns)->not->toUse(X)->ignoring(X)` never fails. Use a `token_get_all` scan.
- A test that unsets an env key and refreshes the app leaves Dotenv's ImmutableWriter owning that key for the process.
- A shell `cd` into another worktree does not persist: a later relative `rm backend/vendor` ran in the wrong worktree (refused, nothing lost). Use absolute paths across worktrees.
- A stacked PR's base can be the earlier feature branch (CI triggers on any base); retarget with `gh pr edit N --base main` after the first merges, without deleting its branch first.
- Next numbers: DEC-126, AM-139, KI-76, ADR-0022, WP-64.

## Active subagent work at handoff
- None running.
