---
updated: 2026-12-13 (WP-57 part A merged as #215 — built by Codex, reviewed by Claude agents; shared files #213, #214, #216)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work is the agent's; ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec.
- 2026-12-12: ADR-0022 («Снять запрет для всех») — HOMI's own local `.env*` are readable; an edit asks first; values never go into a commit, doc, PR or external brief.
- 2026-12-12: «действуй как опытный оркестратор и дай Codex» — Codex builds, Claude agents review, the lead gates. 2026-12-13: «хорошо, сливай после зелёного CI» given for #213, #214, #215, #216 (each merged after green `ci` and `e2e`); each further merge is approved per PR.

## State at handoff
- `main` = `b8cc4ff6` (#216). Merged 2026-12-13: #213 `4172e4aa` (Horizon `supervisor-delivery`), #214 `61b6ac9d` (three env keys), #215 `7f996736` (WP-57 part A), #216 `b8cc4ff6` (env text as built). `gh pr view <n> --json statusCheckRollup` → `ci` and `e2e` SUCCESS on each.
- **Next: WP-57 part B** (steps 8–12: `ListingWithdrawn`, `RecheckDeliveredListings`, `CardEditor`, withdrawn-card edits, `delivery:withdraw`, broadcasts with their migration, the Mini App's `?radar=<id>` reader, `card_style`, the native `POST /settings/card-sample`). Its open points are in the spec: A12 (wording of `delivery:withdraw` vs WP-56's promise, the owner-listing bridge, the digest re-render without a row snapshot) and the Handoff section. Then WP-89, WP-58, WP-59, WP-60, WP-62, WP-61, WP-63, WP-70, WP-71.
- Main checkout: clean except the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there). Local `backend/.env` got the three WP-57 keys (blank, blank, `false`); `RADAR_MATCHING_ENABLED` is blank locally, so nothing is sent.
- Local Horizon restarted after #216 (`make dev-restart`): `php artisan horizon:supervisors` lists seven supervisors incl. `supervisor-delivery`.
- Verify (from a worktree's `backend/`, `npm ci && npm run build` once): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`; Pgsql: `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= … --testsuite=Pgsql --fail-on-skipped`; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`; `openapi:check` with `APP_NAME=HOMI` on a migrated scratch SQLite.

## Done this session
- WP-57 part A (#215): Codex research → lead decisions A0–A14 → Codex build → `security-reviewer` + `executor` reviews (no double-send path; 3 high: slot cap, `CardSender` fallback, 1-hour pause under contention) → lead decisions F1–F17 → Codex fix round → lead gate on the final tree: 9 163 tests passed (147 skipped), Pgsql 113/113, phpstan 0, Pint, `npm run check`, `openapi:check` (no change), `types:check` exit 0; 14 own mutations, each caught (spec "As built (part A)").
- Shared files: #213 (`supervisor-delivery`, `notifications` leaves `supervisor-default`; only `DeliverRadarItems` runs there, `tries = 1` itself), #214 and #216 (`TELEGRAM_SEND_RATE_GLOBAL` 1–28, `TELEGRAM_SEND_RATE_PER_CHAT` fixed 1, `TELEGRAM_BROADCAST_ENABLED`).

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#216; restart Horizon (`supervisor-delivery`); the three WP-57 keys; then "Switching radars on" of WP-57 on staging, then production, with step 7's delivery checks; the four alerts of WP-57 "As built"; watch the pacer on real Redis. Earlier items unchanged: WP-88's `AUTHOR_KEY_SECRET`, BotFather Mini App address, `OWNER_CABINET_ALLOWED_IDS`; migrations `llm_calls`, `user_settings.service_news`, `owner_verifications`; `PHONE_HMAC_PEPPER` per environment; `BRAND_LLM_VENDOR`; PostHog EU hosts.
2. **Product owner / legal:** the `digest.*` texts (drafts in ru/uz/en); the privacy text (WP-70); uz/en drafts of the bot keys; voice stays off until a ЗРУ-547 decision.
3. **Developer:** the local `backend/composer.lock` change (PR or drop); remove the two `.env` backups; `make dev-nginx-restart` from Terminal if `https://cdn.homi.loc` answers 500 (KI-31).

## Gotchas learned this session
- Start the external dispatcher **of the worktree itself, from the worktree root** (`cd .worktrees/<w> && python3 scripts/ai/run.py exec …`). Called as `../../scripts/ai/run.py`, it resolved the main checkout and Codex wrote there (and saw the main checkout's spec, not the branch's). Recovery: `git add -N` + `git diff --binary` to a patch, `git apply -3` in the worktree, restore only the external model's files in the main checkout.
- An external model's shell command `rg -n 'defaults'=> file` truncates the file (unquoted `>`): after each run, check `git diff --stat` for emptied files and say "quote every pattern whole" in the brief.
- In a worktree without `.env`, Codex can run Pest itself (not Pgsql); in the main checkout it cannot (the dispatcher keeps `.env*` closed).
- Codex edits tests of earlier packages to suit its sandbox (a scratch file moved into `tests/Fixtures`) and Pgsql tests it cannot run: diff every earlier-package file against `main`.
- macOS has no `timeout`; `make dev-restart` does not return while the Next dev servers run — run it in the background and check `php artisan horizon:supervisors`.
- Next numbers: DEC-135, AM-139, KI-79, ADR-0023, WP-66.

## Active subagent work at handoff
- None. Codex, `security-reviewer` and `executor` finished; their work is merged in #215.
