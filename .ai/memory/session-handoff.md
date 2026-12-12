---
updated: 2026-12-12 evening (WP-56 merged as #209; WP-88 started with Codex as the builder)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work (migrations, installs, restarts) is the agent's. Ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec ("decided by the lead").
- 2026-12-12: «читай тебе можно! …» → «Снять запрет для всех» (ADR-0022): HOMI's own local `.env*` are readable; an edit asks first. Values read from a `.env` never go into a commit, doc, PR or external brief.
- 2026-12-12: «после слияния начинай WP-88 и действуй как опытный оркестратор и дай Codex» — Codex builds through `scripts/ai/run.py`, Claude agents review, the lead runs every gate. Then «хорошо, сливай после зелёного CI на сегодня все продоожим завтра» — WP-88's PR may be merged after green `ci` and `e2e`; each other merge is approved per PR.

## State at handoff
- `main` = `9a3d2cf4` (#209 WP-56). Merged 2026-12-12: #203–#206 (WP-55 part B, ADR-0022), #207 (memory), #208 `932b00d2` (`BRAND_LLM_VENDOR`), #209 (WP-56). `gh pr checks` → `ci` and `e2e` pass on each.
- **WIP: WP-88** in `.worktrees/wp88`, branch `feat/wp-88-bot-owner-phone` (not pushed). Commit `2271ec71`: lead decisions M1–M7 in the spec (reconcile it with WP-56 as built). Codex was started on steps 1–8: `python3 scripts/ai/run.py exec --role complex --provider codex --write --effort xhigh --timeout 5400 --label wp88-build --brief <scratchpad>/wp88-codex-brief.md`, output in the session scratchpad. If the session ended before it returned, the worktree may hold a partial build: read `git status`, then hand the same brief and the diff to `telegram-bot-engineer` (never re-run Codex on a dirty checkout).
- Acceptance plan for WP-88: commit Codex's raw build alone; `pint --dirty`, `npx vp fmt` on new JSON; full gate; mutations (duplicate delivery reaches the interceptor; marker ignored on each route; Telescope filter removed — `phpunit.xml` disables Telescope, so check the no-trace test is not vacuous); `security-reviewer` + `executor` spec review (Claude only: Gemini out until 13.12 07:00, Codex does not review its own build); fix round; As built; PR; merge after green CI.
- Lead's notes found before acceptance (to apply after Codex): M3 has **three** routes, not two — an awaited `OwnerPhone` input also takes a contact (`UpdateRouter.php:432`); `PhoneWindow::accept()` takes a non-null `contactUserId`, so a hand-typed contact must map to `not_own` in the interceptor; WP-84's "exception reporter" is `PersonalWrites::run` / `PersonalDataWriteFailed`; `UpdateLedger::accept()` has no explicit transaction today. Ask the security reviewer: can a blocked sender with an open window have a number set (the interceptor runs before the block guard)?
- Main checkout: at `9a3d2cf4`. Uncommitted, not this session's: `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there).
- Local DB `homi` on 127.0.0.1: WP-56's two migrations applied; `migrate:status` → none pending. Horizon runs six supervisors incl. `supervisor-llm` (`horizon:status` → running), started before #209: run `make dev-restart` before trying the bot locally.
- Verify (from a worktree's `backend/`, `npm ci && npm run build` once): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`; Pgsql: `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= … --testsuite=Pgsql --fail-on-skipped`; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`; `openapi:check` needs a migrated scratch SQLite and `APP_NAME=HOMI` in a worktree without `.env`.

## Done this session
- #209 WP-56 (bot `/settings`, `/owner`, `/privacy`, «Удалить мои данные»): three `telegram-bot-engineer` rounds, `security-reviewer` (0 critical, 1 high, 7 medium, 9 low), `executor` spec review (12 items), lead decisions L1–L7, S1–S17, R1–R12 (spec "As built"). Lead's gate on the final tree: 8 952 tests (8 807 passed, 145 skipped), Pgsql 111, phpstan 0, pint, `npm run check`, `openapi:check` exit 0; own mutation `blockFree` → 2 red. `ci` and `e2e` pass.
- #208 `BRAND_LLM_VENDOR=` in `.env.example` and `environments.md`; the same blank key added to the local `backend/.env`.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#209. Migrations: `llm_calls`, `user_settings.service_news`, `owner_verifications`; restart Horizon. `PHONE_HMAC_PEPPER` per environment; backup retention «около трёх недель»; `BRAND_LLM_VENDOR` with the provider; PostHog EU hosts for backend and Mini App together (WP-56 PR). WP-55 Handoff 13 for the provider.
2. **Product owner / legal:** the privacy text (WP-70); uz/en drafts of the new bot keys; voice stays off until a ЗРУ-547 decision (WP-55 Handoff 14).
3. **Developer:** the local `backend/composer.lock` change (PR or drop); remove the two `.env` backups; `make dev-nginx-restart` from Terminal if `https://cdn.homi.loc` answers 500 (KI-31).
4. Earlier points unchanged: one real `initData` check; `config/votes.php` (DEC-112); WP-86 Handoff "Open"; Dependabot PRs and `chore/php-8.6` only with the first developer.

## Gotchas learned this session
- A bot text over `Html::TEXT_LIMIT` (4096) splits into two messages and breaks the one-message tests: measure every locale after a wording change (uz is the longest).
- In a linked worktree a `--write` dispatcher run cannot use git inside its sandbox: the lead diffs and commits.
- `gh pr create` may print only a `gh event listen` hint: check with `gh pr list --head <branch>`.
- Next numbers: DEC-135, AM-139, KI-79, ADR-0023, WP-66.

## Active subagent work at handoff
- Codex (external, through `scripts/ai/run.py`) building WP-88 steps 1–8 in `.worktrees/wp88`; not yet returned when this was written.
