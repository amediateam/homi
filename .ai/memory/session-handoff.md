---
updated: 2026-12-16 (#243 … #247 merged — intake of legacy `index-Bu4n8zm5` #246, WP-91 #247; WP-92 is #248, merge on green CI authorized; end of the day)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-16: «посмотри что нужно нам перенести … CHANGELOG.md оркестрируй задачу Codex»; «да, после intake сразу WP-91 через Codex»; «отдай две гонки из ревью Codex отдельным пакетом»; «после WP-92 сохрани сессию на сегодня все». Codex researches, builds and reviews; the lead decides, gates, runs e2e and opens the PR. «сливай … после зелёного CI» is given per PR (2026-12-16: #243 … #247, WP-92).

## State at handoff
- Merged 2026-12-16, each after `ci` and `e2e` SUCCESS: #244 `05880d49`, #243 `5b926b76`, #245 `d3a9cb76`, #246 `764f2a98` (intake), #247 `1e9c6250` (WP-91; branch and worktree removed).
- **#248 (WP-92, branch `feat/wp-92-map-races`, worktree `.worktrees/wp92`) carries this memory; the developer said «сливай WP-92 после зелёного CI».** If it is still open: `gh pr view 248 --json statusCheckRollup`, then `gh pr merge 248 --merge --match-head-commit <head>`, remove the worktree (its `backend/.env` is a gitignored symlink; `backend/vendor` is its own install) and both branch copies.
- Legacy pin: `index-Bu4n8zm5.js` (SVN r52); landing pin `d82e3a08283c` unchanged (changelog head checked 2026-12-16).
- `.worktrees/wp61` (`feat/wp-61-landing-a2`, merged as #245, remote branch deleted) belongs to another session: left in place. WP-61 is `TODO` with parts A1 (#242) and A2 (#245) merged; its next step is in its specification (not read by this session).
- Main checkout: at `ef8b94be` (behind `main`), with the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md` and `backend/.env.bak-20261212-045239` (**not gitignored**, never `git add -A`). Run `git pull --ff-only` there.
- Next numbers: DEC-135, AM-140, KI-82, ADR-0024, WP-93; audit ids BR-APP-133, LB-APP-099, TMA-050.
- Queue: WP-66 waits for Q-BOT-046; WP-61 (landing pages) continues; WP-91 and WP-92 wait for the deploy (WP-91 also for the Android pass).
- Verify: from a worktree's `frontend/`, after a Codex write see KI-81 first; `make ci-frontend`; `HOMI_E2E_API_PORT=8091 scripts/dev/e2e-local.sh <specs>` (port 8080 is taken here; the worktree needs its own `composer install` in `backend/` and the `backend/.env` symlink, which must be removed before a Codex `--write` run).

## Done this session
- **Intake of `index-Bu4n8zm5.js` (#246):** Codex gap table → lead decisions L1–L8 → Codex docs → lead re-stamp of `legacy` (808 names, no text change), `ids.csv`, `20`, 648 references moved. `collect_ids.py --check` → 0; `@homi/i18n` → 168 passed; CI green.
- **WP-91 (#247):** `make ci-frontend` → exit 0 (4 669 tests); four map/boot e2e specs → 66 passed after Codex's F1–F4; CI green; merged.
- **WP-92 (#248):** lead decisions N1–N4 in the brief; Codex built it; three Codex reviews → fix rounds R1–R6, S1–S2, then clean. Lead gates after each round, final: `make ci-frontend` → exit 0 (281 files, 4 697 tests); `map`, `map-leaflet`, `map-lasso`, `spot-map`, `owner-form` e2e → 83 passed. Codex's mutation counts are reported, not re-run.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#248; WP-91: then inside Telegram on Android (startup, viewport/theme, Back with a slow SDK) and, if at hand, a device where GL fails (WP-33 manual pass); WP-92: deploy only. WP-60 and WP-59 items unchanged (`docs/ai/reports/production-notes.md`, the PR bodies of #237 and #233).
2. **Product owner:** two pre-existing owner-picker issues in WP-92's Handoff — «Готово» during the 800 ms Locate flight (disable while the camera moves, or mark `located` at the flight's end) and the camera reset on a theme/basemap restart. WP-60 L18; WP-59 R7, S14 and the bot texts (unchanged).
3. **Developer:** the local `backend/composer.lock`; remove the two `.env` backups; `dropdb homi_nonexistent_test`.

## Gotchas learned this session
- **KI-81:** a Codex `--write` run that calls `pnpm` in a linked worktree breaks `frontend/node_modules`. Briefs that forbid `pnpm` and name `node_modules/.bin/vitest|eslint|tsc` avoided it in all three WP-92 runs.
- A delegate cannot read the legacy checkout: attach the release's `REPORT.md`, `svn diff -c <rev>` and the changed files (`cat -n`) from the scratchpad.
- `collect_ids.py --help` regenerates `ids.csv`; only `--check` is read-only.
- Playwright: `.leaflet-map-pane` has an empty box (assert `.leaflet-container`); with `html.chrome-mini` the first toggle tap only expands the chrome.
- Review every fix round again: WP-92's R4 (keep the host mounted) created S1 (a partial Leaflet map blocking the retry).
- Gemini is out of quota until 2026-12-20 07:00; use `--provider codex` for reviews.

## Active subagent work at handoff
- None. The lead's session may be waiting on #248's checks.
