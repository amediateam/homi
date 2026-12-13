---
updated: 2026-12-13 (WP-89 parts B1 #224 and B2 #225 merged; WP-89 WAITING; next WP-58)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work is the agent's; ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec.
- 2026-12-12: ADR-0022 («Снять запрет для всех») — HOMI's own local `.env*` are readable; an edit asks first; values never go into a commit, doc, PR or external brief.
- 2026-12-12/13: «действуй как опытный оркестратор и дай Codex»; «У тебя есть и Сodex и Gemini все модели» — Codex/Gemini research and build, Claude agents review, the lead decides, gates, runs mutations and opens the PR. «хорошо, сливай после зелёного CI» is given per PR (2026-12-13: #219, #220, #222, #224, #225).

## State at handoff
- `main` = `fa526d9d` (#225). Merged 2026-12-13 after #223: #224 `382ff2e0` (WP-89 part B1), #225 `fa526d9d` (part B2). `gh pr view 225 --json statusCheckRollup` → `ci` SUCCESS, `e2e` SUCCESS.
- WP-89 is **WAITING** (spec status line and README row): all code merged; the production track owns the migrations and the switch-on.
- Local: migration `bot_notices.is_photo` applied (`php artisan migrate` → DONE). Horizon has not been restarted since #224 (run `make dev-restart` before trying the bot locally; check `php artisan horizon:supervisors`).
- Codex and Gemini both answer (`python3 scripts/ai/run.py status`).
- Main checkout: clean except the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there).
- Verify (from a worktree's `backend/`): full suite with a throwaway `APP_KEY`; Pgsql `--testsuite=Pgsql --fail-on-skipped` alone on an idle machine; `phpstan analyse --memory-limit=2G`; `pint --test`; `npm run check` (run `npm ci && npm run build` once in a new worktree, or `ExampleTest` fails on the Vite manifest).

## Done this session
- WP-89 B1 (#224): final gate on `639ea18f` — 9 550 tests (9 399 passed, 151 skipped), phpstan 0, Pint; Pgsql 119/119 on `b6f909e2`; race tests fail on the old lock order 3/3 and pass 14/14 on the new; three security passes (last: no High/Medium, Lows L1–L3 fixed by the lead with mutations caught).
- WP-89 B2 (#225): final gate on `02309d81` — 9 606 tests (9 454 passed, 152 skipped), Pgsql 120/120 run alone, phpstan 0, Pint, `npm run check`; mutations T1–T7 each caught. "As built (part B2)" in the spec.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#225; migrations of WP-57 part B (four), WP-89 `bot_notices` and `bot_notices.is_photo`; restart Horizon; scheduler entries `delivery:sweep-native-takedowns` (hourly) and `notices:sweep-erasing`; `OWNER_MODERATOR_IDS`, every operator presses Start, `notices:test-moderators` all `sent`; alerts listed in PR #224 and #225 (`native_takedown_unedited`, `privacy_bot_erase_failed_total`, `owner_retention_failed_total`, `notice_moderator_unreachable_total`, `moderation_cover_failed_total`, `notice_redaction_gave_up_total`, `owner:purge` non-zero); then the cabinet switch-on (DEC-81): staging with staff on the allow-list first, production only after the lawyer-approved consent text (WP-70). `OWNER_CABINET_ENABLED` is now on only for `true`/`1`/`yes`/`on`. Earlier items unchanged (WP-57 switch-on and alerts, `AUTHOR_KEY_SECRET`, BotFather Mini App address, `PHONE_HMAC_PEPPER`, `BRAND_LLM_VENDOR`, PostHog EU hosts).
2. **Product owner / legal:** drafts in ru/uz/en — `digest.*`, `card.withdrawn*`, `card.contact_owner`, `privacy.deleting|delete_failed|delete_running`, `requests.*`, `moderation.*`; the privacy text (WP-70).
3. **Developer:** the local `backend/composer.lock` change; remove the two `.env` backups.

## Next
- Queue: WP-66 waits for Q-BOT-046; the next buildable package is **WP-58** (bot profile as code, action log, conversation tests; its deps WP-52 … WP-57, WP-88, WP-89 are merged). Start it with a Codex/Gemini read-only check of the spec against the code, as for WP-89.

## Gotchas learned this session
- `mut.sh` in the scratchpad was rewritten by a reviewer (`name file perl-expr tests…`); the lead's `mutpy.py` (`name file old new tests…`, restores from a copy) is safer. Run mutation batches from a `bash` script with arrays.
- Codex cannot boot Laravel in its sandbox while a worktree's `backend/.env` symlink exists; ask it to use an isolated SQLite config (it did once), or gate it yourself.
- A lead "fix" at the gate can be wrong: B2's M1 was the lead's narrowing of Codex's redactor. Let the reviews see the gate fixes.
- A negated multi-needle Pest `not->toContain(a, b, …)` fails only if every needle is present: one needle per assertion.
- Next numbers: DEC-135, AM-139, KI-80, ADR-0023, WP-91.

## Active subagent work at handoff
- None.
