---
updated: 2026-12-13 (WP-57 part B merged as #219 with the switch text #218; WP-89 part A in PR #220, CI running)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work is the agent's; ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec.
- 2026-12-12: ADR-0022 («Снять запрет для всех») — HOMI's own local `.env*` are readable; an edit asks first; values never go into a commit, doc, PR or external brief.
- 2026-12-12/13: «действуй как опытный оркестратор и дай Codex», «Пока мы ждем … Передай Codex следующей задаче» — Codex researches and builds, Claude agents review, the lead decides, gates, runs mutations and opens the PR. «хорошо, сливай после зелёного CI» was given for #218, #219 and for WP-89 part A (#220) after its reviews, fix round, gate and mutations.

## State at handoff
- `main` = `81e6d379` (#219, WP-57 part B). Merged 2026-12-13 after #216: #217 (memory), #218 `d1a003c2` (`TELEGRAM_BROADCAST_ENABLED` text), #219 `81e6d379`. `gh pr view 219 --json statusCheckRollup` → `ci` and `e2e` SUCCESS (the first e2e failed once on `shell.spec.ts:178` pull-to-refresh in header mode; the rerun passed — a flake).
- **Open: PR #220, WP-89 part A** (branch `feat/wp-89-bot-requests-a`, worktree `.worktrees/wp89`, head `4affd649`, `main` merged in). One additive migration `bot_notices`. Merge after green `ci` and `e2e` (approved) **and** after the security review of the fix round (`0dc285f2..225563bf`) reports no High/Medium.
- Local: the four part B migrations applied (`php artisan migrate`); Horizon was found stopped and started with `make dev-start` (`php artisan horizon:supervisors` lists seven supervisors incl. `supervisor-delivery`).
- Main checkout: clean except the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there).
- Verify (from a worktree's `backend/`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`; Pgsql with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= … --testsuite=Pgsql --fail-on-skipped`; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`; `openapi:check` with `APP_NAME=HOMI` on a migrated scratch SQLite.

## Done this session
- WP-57 part B (#219): Codex research → decisions → Codex build → three Claude reviews → G1–G25 → two Claude fixers in parallel worktrees, merged → lead G26 (`delivery:recheck-delivered --accept-anomaly --by= --reason=`) and the PostgreSQL append-only trigger on `operator_actions`. Gate on the final tree: 9 343 tests (9 195 passed, 148 skipped), Pgsql 115/115, phpstan 0, Pint, `npm run check`, `openapi:check` no diff, Mini App 4 622 tests; 29 mutations, each caught (spec "As built (part B)").
- WP-89 part A (#220): Codex research (N1–N16) → Codex build (29 min) → `security-reviewer` (no High) + `executor` spec review (one High: a `401` failed every notice) → P1–P16 → Codex fix round (24 min) → lead gate with `main` merged: 9 433 tests (9 284 passed, 149 skipped, before one added test), Pgsql 116/116, phpstan 0, Pint, `npm run check`, `openapi:check` exit 0; 16 mutations, 15 caught, the 16th (`CardCallback` without the seeker binding) survives because `NativeContact::forCaller()` refuses a stranger as well — re-run with the added stranger test, still survives (spec "As built (part A)").

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#219; the four part B migrations (`bot_digest_snapshots`, `listing_marks.taken_down_at`, `broadcasts` + `broadcast_recipients`, `operator_actions`); restart Horizon; staging checks of WP-57 "As built (part B)" (broadcast to own accounts, a takedown); an alert on `delivery.recheck_anomaly`; keep `TELEGRAM_BROADCAST_ENABLED=false` until a broadcast is planned. Earlier items unchanged (WP-57 part A switch-on and its four alerts, WP-88 `AUTHOR_KEY_SECRET`, BotFather Mini App address, `OWNER_CABINET_ALLOWED_IDS`, `PHONE_HMAC_PEPPER`, `BRAND_LLM_VENDOR`, PostHog EU hosts). After #220: approve `bot_notices` at deploy; the scheduler gains `notices:sweep-erasing`.
2. **Product owner / legal:** drafts in ru/uz/en — `digest.*`, `card.withdrawn*`, `digest.row_withdrawn`, WP-89's `requests.*`; the privacy text (WP-70); voice stays off until a ЗРУ-547 decision.
3. **Developer:** the local `backend/composer.lock` change (PR or drop); remove the two `.env` backups; `make dev-nginx-restart` from Terminal if `https://cdn.homi.loc` answers 500 (KI-31).

## Gotchas learned this session
- zsh does not word-split an unquoted `$T` holding several paths: pass test files to scripts explicitly.
- Pest's JSON puts exceptions under `error_details`, not `failures`: a mutation "caught by an error" shows `failed=0` there.
- A test must not hardcode auto-increment ids: CI's ids differ (#219's first `ci` failure, fixed in `cb6051cf`).
- A Codex "green" build still needs both Claude reviews: WP-89's passed the gate and 13 mutations yet had a High; review the fix round too before merging.
- `make dev-restart` / `dev-start` do not return while the Next dev servers run: run them in the background, then check `php artisan horizon:supervisors`.
- Next numbers: DEC-135, AM-139, KI-79, ADR-0023, WP-91.

## Active subagent work at handoff
- `security-reviewer` on WP-89 part A's fix round (`git diff 0dc285f2 225563bf` in `.worktrees/wp89`) and the CI watcher of #220 — both running.
