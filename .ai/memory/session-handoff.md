---
updated: 2026-12-12 night (WP-56 merged as #209, WP-88 merged as #211 — built by Codex, reviewed by Claude agents)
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
- `main` = `ce1df554` (#211 WP-88). Merged 2026-12-12: #203–#206 (WP-55 part B, ADR-0022), #207 and #210 (memory), #208 `932b00d2` (`BRAND_LLM_VENDOR`), #209 `9a3d2cf4` (WP-56), #211 (WP-88). `gh pr checks` → `ci` and `e2e` pass on each code PR (memory PRs have no checks).
- No WIP. **Next: WP-57** (broadcast and the radar switch-on), then WP-89, WP-58, WP-59, WP-60, WP-62, WP-61, WP-63, WP-70, WP-71.
- How WP-88 was run (worked well, reuse it): lead decisions in the spec before the build → brief in the scratchpad → `python3 scripts/ai/run.py exec --role complex --provider codex --write --effort xhigh --timeout 5400 --brief <file>` in a clean worktree (Codex: 18 min build, 15 min fix round) → commit the raw build alone → lead gate (Codex runs no Pgsql) → `security-reviewer` + `executor` in parallel (Claude only) → lead decisions F1–F12 into a second Codex brief → lead edits, gate, mutations in a scratch worktree → As built → PR.
- Main checkout: at `9a3d2cf4`. Uncommitted, not this session's: `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there).
- Local DB `homi` on 127.0.0.1: WP-56's two migrations applied; `migrate:status` → none pending. Horizon runs six supervisors incl. `supervisor-llm` (`horizon:status` → running), started before #209: run `make dev-restart` before trying the bot locally.
- Verify (from a worktree's `backend/`, `npm ci && npm run build` once): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`; Pgsql: `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD= … --testsuite=Pgsql --fail-on-skipped`; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`; `openapi:check` needs a migrated scratch SQLite and `APP_NAME=HOMI` in a worktree without `.env`.

## Done this session
- #209 WP-56 (bot `/settings`, `/owner`, `/privacy`, «Удалить мои данные»): three `telegram-bot-engineer` rounds, `security-reviewer` (0 critical, 1 high, 7 medium, 9 low), `executor` spec review (12 items), lead decisions L1–L7, S1–S17, R1–R12 (spec "As built"). Lead's gate on the final tree: 8 952 tests (8 807 passed, 145 skipped), Pgsql 111, phpstan 0, pint, `npm run check`, `openapi:check` exit 0; own mutation `blockFree` → 2 red. `ci` and `e2e` pass.
- #211 WP-88 (the owner's phone at the webhook, the way back to the listing, `owner_phone`, `owner_new`): lead decisions M1–M7 and F1–F12 in the spec; lead's gate: 9 042 tests (8 895 passed, 147 skipped), Pgsql 113, phpstan 0, pint, `npm run check`, `openapi:check` exit 0; 13 own mutations, each red. `ci` and `e2e` pass.
- #208 `BRAND_LLM_VENDOR=` in `.env.example` and `environments.md`; the same blank key added to the local `backend/.env`.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#211. WP-88: `AUTHOR_KEY_SECRET` wherever the cabinet is on, the Main Mini App address of the staging bot in @BotFather, `OWNER_CABINET_ALLOWED_IDS` and the staging switch before the checks inside Telegram, a Telescope/log sample for author-key prefixes. Migrations: `llm_calls`, `user_settings.service_news`, `owner_verifications`; restart Horizon. `PHONE_HMAC_PEPPER` per environment; backup retention «около трёх недель»; `BRAND_LLM_VENDOR` with the provider; PostHog EU hosts for backend and Mini App together (WP-56 PR). WP-55 Handoff 13 for the provider.
2. **Product owner / legal:** the privacy text (WP-70); uz/en drafts of the new bot keys; voice stays off until a ЗРУ-547 decision (WP-55 Handoff 14).
3. **Developer:** the local `backend/composer.lock` change (PR or drop); remove the two `.env` backups; `make dev-nginx-restart` from Terminal if `https://cdn.homi.loc` answers 500 (KI-31).
4. Earlier points unchanged: one real `initData` check; `config/votes.php` (DEC-112); WP-86 Handoff "Open"; Dependabot PRs and `chore/php-8.6` only with the first developer.

## Gotchas learned this session
- A bot text over `Html::TEXT_LIMIT` (4096) splits into two messages and breaks the one-message tests: measure every locale after a wording change (uz is the longest).
- In a linked worktree a `--write` dispatcher run cannot use git inside its sandbox: the lead diffs and commits. Codex cannot run Pgsql either: re-check its Pgsql tests (WP-88's race test expected a reply count from before its own fix round).
- Codex tends to over-reach into core files (a `dispatch()` refactor, a router-wide refusal, a hard-coded Telescope host): diff every file of an earlier package and restore what the brief did not ask for.
- `gh pr create` may print only a `gh event listen` hint: check with `gh pr list --head <branch>`.
- Next numbers: DEC-135, AM-139, KI-79, ADR-0023, WP-66.

## Active subagent work at handoff
- None. Codex and both reviewers of WP-88 finished; their work is merged in #211.
