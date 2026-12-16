---
updated: 2026-12-16 (#243 … #246 merged — intake of legacy `index-Bu4n8zm5` is #246; WP-91 is #247, merge on green CI authorized)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-13/16: «грамотно оркеструй Codex»; 2026-12-16: «посмотри что нужно нам перенести … CHANGELOG.md оркестрируй задачу Codex», «да, после intake сразу WP-91 через Codex». Codex researches, builds and reviews; the lead decides, gates, runs e2e and opens the PR. «сливай … после зелёного CI» is given per PR (2026-12-16: #243, #244, #245, #246, WP-91).

## State at handoff
- `main` = `764f2a98` (#246) when this was written; merged this session: #244 `05880d49` (KI-72), #243 `5b926b76` (KI-78/74), #245 `d3a9cb76` (WP-61 part A2), #246 `764f2a98` (intake). Each after `ci` and `e2e` SUCCESS (`gh pr view <n> --json statusCheckRollup`).
- **#247 (WP-91, branch `feat/wp-91-gl-failure`, worktree `.worktrees/wp91`) is open; the developer said «сливай WP-91 после зелёного CI».** Merge with `gh pr merge 247 --merge --match-head-commit <head>`, then remove the worktree and both branch copies.
- Legacy pin: `index-Bu4n8zm5.js` (SVN r52) since #246; the landing pin `d82e3a08283c` is unchanged (its changelog head checked 2026-12-16).
- `.worktrees/wp61` (`feat/wp-61-landing-a2`, merged as #245, remote branch deleted) was made by another session: left in place. WP-61 is `TODO` with parts A1 (#242) and A2 (#245) merged; its next step is in its specification (not read by this session).
- Main checkout: at `ef8b94be` (behind `main`), with the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md` and `backend/.env.bak-20261212-045239` (**not gitignored**, never `git add -A`). Run `git pull --ff-only` there.
- Next numbers: DEC-135, AM-140, KI-82, ADR-0024, WP-92; audit ids BR-APP-133, LB-APP-099, TMA-050.
- Queue: WP-66 waits for Q-BOT-046; WP-61 (landing pages) continues; WP-91 waits for the deploy and the Android pass.
- Verify: from a worktree's `frontend/`, after a Codex write see KI-81 first; `make ci-frontend`; `HOMI_E2E_API_PORT=8091 scripts/dev/e2e-local.sh <specs>` (port 8080 is taken on this machine; the worktree needs its own `composer install` in `backend/`, a `vendor` symlink would load the main checkout's `app/`).

## Done this session
- **Intake of `index-Bu4n8zm5.js` (#246).** Codex gap table (read-only) → lead decisions L1–L8 → Codex wrote audits, specs and WP-91 → lead: `import-legacy.mjs --release index-Bu4n8zm5.js` (808 names, no text change), `collect_ids.py` + `build_open_questions.py`, 648 stale `doc:line` references moved to `ids.csv` (every `07` row re-checked). `collect_ids.py --check` → 0; `pnpm --filter @homi/i18n test` → 168 passed; CI green.
- **WP-91 (#247).** Codex built it; lead gates: `make ci-frontend` → exit 0 (app 281 files, 4 669 tests); e2e-local with `map-leaflet`, `spot-map`, `owner-form`, `boot-failure` → first 62 passed / 4 failed (two test defects), after Codex's fix round F1–F4 → 66 passed. Codex review: no defect in classification, one-shot `onFail`, the failure flag, the ES5 stub or Playwright timing; two older races recorded in WP-91's Handoff.

## Waiting for the developer (do NOT start on your own)
1. **Production track:** deploy #203–#247; WP-91: the regular Mini App deploy, then inside Telegram on Android (startup, viewport/theme, Back with a slow SDK) and, if at hand, a device where GL fails (WP-33 manual pass). WP-60 and WP-59 items unchanged (`docs/ai/reports/production-notes.md`, the PR bodies of #237 and #233).
2. **Product owner and legal:** WP-60 L18 (a withdrawn listing's photo at `/ls/<id>.webp`); WP-59 R7, S14 and the bot texts (unchanged).
3. **Developer:** the local `backend/composer.lock`; remove the two `.env` backups; `dropdb homi_nonexistent_test`.

## Gotchas learned this session
- **KI-81:** a Codex `--write` run that calls `pnpm` in a linked worktree leaves packages without files in `frontend/node_modules` (`https-proxy-agent/dist` empty → `pnpm types:generate` fails). Delete the empty `.pnpm-store/`, remove all `node_modules`, `pnpm install --frozen-lockfile`; `--force` does not repair it.
- A delegate cannot read the legacy checkout: attach the release's `REPORT.md`, `svn diff -c <rev>` and the changed files with line numbers (`cat -n`) from the scratchpad; cite them as `$KVADRO_ROOT/…:line`.
- `collect_ids.py --help` regenerates `ids.csv` (there is no help flag); only `--check` is read-only.
- Playwright: `.leaflet-map-pane` has an empty box (assert `.leaflet-container`); on a scrolled feed `html.chrome-mini` makes the first toggle tap only expand the chrome.
- Gemini is out of quota until 2026-12-20 07:00; `run.py --role review` then needs `--provider codex`.

## Active subagent work at handoff
- None. A background wait on #247's checks may be running in the lead's session.
