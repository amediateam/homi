---
updated: 2026-12-10 (WP-55 part A merged as #198; intake of legacy `index-BUU2_cHg` #196 with DEC-129 … DEC-134 and WP-65; dependency updates #194, #197; WP-65 merged as #200)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work (migrations on `homi_db`, installs, restarts) is the agent's; ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec ("decided by the lead").
- 2026-12-10: «Хорошо, сливай после зелёного CI» (#200); local dependency edits go to `main` through a PR with checks («надо все перенести в main…» → «PR с проверками»); DEC-129 … DEC-134 «Принять все (Рекомендуется)».

## State at handoff
- `main` = `899ab9ae` (#200). Merged this session: #194 `09f0ab0a` (local deps: Laravel 13.45, vite-plus 1.9, next-intl 4.16.3, posthog-js 1.457.5; markercluster 2.0 and TypeScript 7 left to Dependabot #191 / #5), #196 `c0e0bbc0` (intake), #197 `ca195160` (second local `composer update`: Laravel 13.46, `laravel/ai` 1.6, Pest 5.4), #198 `cacef0ed` (WP-55 part A), #199 `f369a584` (memory), #200 `899ab9ae` (WP-65). All CI green (`gh pr checks`); #199 has no CI (memory only).
- The main checkout is at `899ab9ae`, clean; `composer install --dry-run` → nothing to install; `pnpm install --frozen-lockfile` done.
- No WIP: every worktree of this session is removed except this memory PR's `.worktrees/save1210b` (remove after its merge).
- **Next: WP-55 part B** (the developer, 2026-12-10: «Завтра продолжим с WP-55 часть B») (LLM gateway, free text, voice; shared-file PRs first: `llm` queue in `config/horizon.php`, `AI_*` in `.env.example`).
- Leftover not created by this session: the directory `.worktrees/wp47review` (not a registered worktree, 2026-11-29).
- Verify (from a worktree's `backend/`, `npm ci && npm run build` once for `ExampleTest`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`; the Pgsql suite with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= … --testsuite=Pgsql --fail-on-skipped`; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`.

## Done this session
- #194, #197: the developer's uncommitted lock/package edits carried over in worktrees; backend gate (SQLite 8 383, Pgsql 111) and `make ci-frontend` exit 0 locally; CI green (e2e of #194 needed one re-run, KI-63).
- Local `homi_db`: 38 of 46 pending migrations applied with `migrate --path=…`; `POST /auth/telegram` → 200 afterwards (was 500 `access_grants`). PostGIS chain pending (KI-76).
- #196 intake of `index-BUU2_cHg` (the step «Уточним радар»): executor draft, re-checked by the lead (`collect_ids.py --check` exit 0, `@homi/i18n` 127 passed); CI green after one re-run (KI-77).
- #200 WP-65 (merged; first CI run failed on a type error macOS hides, KI-78, fixed in `22223e26`): builder → spec review (3 should-fix, 4 nits) → fix round; lead's decisions: Back from a reloaded step → `/radars`, the flow answer uses the latest draft. Lead's checks on the merged head: `pnpm types:check`, `pnpm -r lint|typecheck|build`, `pnpm test` exit 0 (app 4 604), backend touched 233 passed, pint, `npm run check`; mutations `!radarsOn` → 2 red, threshold 14 → 5 red. e2e: builder's local runs only (reported, not re-run).
- #198 WP-55 part A: builder rounds, security review, spec review, fix round with the lead's D1–D3 (SEC-REQ-027 shared bucket implemented), narrow re-review (M1 retired codes, L1–L4), last fixes. Lead's checks on the merged head: SQLite 8 522 (8 387 passed, 135 skipped), Pgsql 111, phpstan 0, pint, `npm run check`, `openapi:check` exit 0; own mutation of the shared key → 2 red, of the refusal → 6 red.

## Waiting for the developer (do NOT start on your own)
1. **PostGIS on the local DB host** (KI-76): `CREATE EXTENSION postgis;` in `homi_db` by a superuser on that host, or ssh access for the agent; then the agent runs `php artisan migrate`.
2. **Production track:** deploy #194 … #200 (no migrations in #194 … #200; check MinIO media on staging first — `aws/aws-sdk-php` moved); the earlier WAITING rows of the queue as before.
3. **Product owner:** uz/en drafts of the new bot keys (`translation-status.json`); a city that left the reference data still blocks a radar edit (WP-55 Handoff 9); the owner events missing from `config/analytics.php` (found by the intake).
4. Earlier points unchanged: one real `initData` check; `config/votes.php` (DEC-112); WP-86 Handoff "Open"; shared-file PRs proposed (OPcache for CI, CLAUDE.md sentences for WP-40 … WP-55, P-N3).
5. Dependabot #5 (TypeScript 7: typescript-eslint does not support TS 7.0), #191 (markercluster 2.0 needs code changes), #147, #189, #190, #192, #193, #195 and `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- zsh does not split an unquoted `$var` into words: build argument lists with a bash array (`bash -c`) or `${=var}`.
- `gh pr merge --delete-branch` also removes the local branch's worktree.
- `gh pr checks --watch` right after a push can exit before the checks register; re-check or use a Monitor loop.
- The developer may run `composer update` in the main checkout at any time: compare its lock with `origin/main` before a fast-forward.
- `tsc` on macOS skips `ReturnNudge.test.tsx` and `FollowNudge.test.tsx` (KI-78): after editing them, typecheck them through a scratch tsconfig.
- Next numbers: DEC-135, AM-139, KI-79, ADR-0022, WP-66.

## Active subagent work at handoff
- None. WP-65's builder and reviewer finished; their work is committed on `feat/wp-65-noisy-radar`.
