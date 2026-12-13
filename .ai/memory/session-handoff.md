---
updated: 2026-12-13 (WP-89 part A merged as #220; flaky-test fixes #222; Codex out of credits)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (work the plan without waiting); questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать» — local work is the agent's; ask only for sudo, staging/production, destructive or paid actions, dependency changes. Technical decisions are the lead's, recorded in the spec.
- 2026-12-12: ADR-0022 («Снять запрет для всех») — HOMI's own local `.env*` are readable; an edit asks first; values never go into a commit, doc, PR or external brief.
- 2026-12-12/13: «действуй как опытный оркестратор и дай Codex» — Codex (or a Claude agent when Codex is out) builds, Claude agents review, the lead decides, gates, runs mutations and opens the PR. «хорошо, сливай после зелёного CI» is given per PR (2026-12-13: #218, #219, #220, #222).

## State at handoff
- `main` = `329c4a9e` (#220). Merged 2026-12-13 after #219: #221 (memory), #222 `64818dfd` (two flaky tests), #220 `329c4a9e` (WP-89 part A). `gh pr view 220 --json statusCheckRollup` → `ci` SUCCESS, `e2e` SUCCESS on the rerun (attempt 1 failed on `radars.spec.ts:320`, KI-79).
- Local: migration `bot_notices` applied (`php artisan migrate`); `make dev-restart` run after #220 for the new jobs (check `php artisan horizon:supervisors`: seven supervisors).
- **Codex is out of credits** (`scripts/ai/run.py` → "Your workspace is out of credits"): topping up is the developer's paid decision. Until then `executor` builds and Claude agents research.
- Main checkout: clean except the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md`, `backend/.env.bak-20261212-045239` (**not gitignored** — never `git add -A` there).
- Verify (from a worktree's `backend/`): full suite with a throwaway `APP_KEY`; Pgsql `--testsuite=Pgsql --fail-on-skipped` **on an idle machine** (see Gotchas); `phpstan analyse --memory-limit=2G`; `pint --test`; `npm run check`; `openapi:check` with `APP_NAME=HOMI` on a migrated scratch SQLite.

## Done this session
- WP-89 part A (#220): Codex research (N1–N16) → Codex build → two Claude reviews (one High) → P1–P16 → Codex fix round → `security-reviewer` on the fix round (two Medium) → P17–P21 built by `executor` → `security-reviewer` again (no High/Medium; Lows N3–N6 fixed by the lead, N1/N2 to part B). Final gate: 9 448 tests (9 299 passed, 149 skipped), Pgsql 116/116 (idle machine), phpstan 0, Pint, `npm run check`; mutations 16 + 10 + 2, each caught except one equivalent (spec "As built (part A)").
- #222: the flaky `shell.spec.ts:178` was a real bug — `usePullToRefresh` lost a pull when the touched photo was swapped for its placeholder; it now also listens on the touched element (2 new Vitest cases fail without the fix). `PostHogDeletionTest` freezes the second.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#222; migrations of WP-57 part B (four) and WP-89 part A (`bot_notices`); restart Horizon; staging checks of WP-57 "As built (part B)"; alerts `delivery.recheck_anomaly`, `notice_redaction_gave_up_total` > 0, `erasing` rows older than 2 days; keep `TELEGRAM_BROADCAST_ENABLED=false`. Earlier items unchanged (WP-57 part A switch-on and alerts, `AUTHOR_KEY_SECRET`, BotFather Mini App address, `OWNER_CABINET_ALLOWED_IDS`, `PHONE_HMAC_PEPPER`, `BRAND_LLM_VENDOR`, PostHog EU hosts).
2. **Product owner / legal:** drafts in ru/uz/en — `digest.*`, `card.withdrawn*`, `requests.*` (incl. `requests.owner.texts_pruned`); the privacy text (WP-70) must mention that an erased owner's chat id stays in `erasing` rows up to 30 days.
3. **Developer:** Codex credits (paid); the local `backend/composer.lock` change; remove the two `.env` backups.

## Gotchas learned this session
- `mut.sh` restores the mutated file **from the index**: stage your own edits first, or they are lost (happened once this session).
- The Pgsql race tests (`ErasureRaceTest`, `DeliveryRaceTest`) are timing-based: run the Pgsql gate alone; under parallel builds three of them failed, on an idle machine 4/4 passed.
- zsh: an unquoted `$T` with several paths is one argument — put mutation runs in a `bash` script with an array.
- `gh pr view --json statusCheckRollup` lists only the workflows a PR's diff triggers; a docs-only PR has none.
- Next numbers: DEC-135, AM-139, KI-80, ADR-0023, WP-91.

## Active subagent work at handoff
- None.
