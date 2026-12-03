---
updated: 2026-12-04 (WP-47 merged as #149 `ec38878`; frontend packages #148; intakes `index-BWBs2Kjq` #150 and landing `d82e3a08283c` #151; DEC-116 … DEC-124; next WP-90)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03 … 04 (this session): «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам»; «После WP-47 перенеси эти релизы»; «после зелёного e2e открывай PR и сливай»; «после слияния продолжай WP-47»; «после зелёного CI сливай #149»; «да, переноси релизы»; «после зелёного e2e сливай #150 и задавай вопросы по одному с вариантами ответа».

## State at handoff
- `main` = `9345148` (#151). This memory PR: branch `chore/session-save-landing-intake`, worktree `.worktrees/session-landing`; remove both by hand after its merge.
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits (`HANDOFF.md`, `backend/composer.lock`, `backend/package-lock.json`, `backend/package.json`, `frontend/app/package.json`). It was **not** fast-forwarded: #148 on `main` changes `frontend/app/package.json` too, with other versions (`git diff e28d8d84 origin/main -- frontend/app/package.json`).
- **Next package: WP-90** (catch-up with `index-BWBs2Kjq`, DEC-120: right after the intake), then the queue order. WP-63 (Meta ads) waits for WP-52 and WP-61 (DEC-123).
- Waiting for the production track: WP-40 … WP-47 (their queue rows); WP-47 adds four migrations and needs `ERASURE_SUBJECT_KEY` before the code serves.
- Verify the documents: `python3 scripts/migration/collect_ids.py --check` → exit 0 (2 602 ids, run on #151's head). Code: the WP-46 recipe of the earlier handoff (worktree `backend/`, `APP_KEY=… php artisan test --compact`, the PostgreSQL run, `phpstan`); not re-run in this save.

## Done this session
- #148 frontend packages (the safe set: Next 16.5.0 in three apps and others) merged as `e524a38` after green CI.
- WP-47 (action log, retention and erasure registries, PostHog server side) merged as #149 `ec38878` after green CI; DEC-116, DEC-117, AM-137, AM-138.
- Intake of `index-D95lzbQ1` … `index-BWBs2Kjq` merged as #150 `ff1d275`: DEC-118 … DEC-120, new WP-90; e2e green on attempt 3 (KI-63 twice).
- Landing intake of `1f7feec3b575` … `d82e3a08283c` merged as #151 `9345148`: DEC-121 (amended by answer 1b «Сначала копия legacy»), DEC-122 … DEC-124, new WP-63. An `executor` review gave 18 findings; five code claims re-checked in `backend/` and held; all fixed or asked. Checks: `collect_ids.py --check` exit 0, `build_open_questions.py` 292 questions, `json.tool` exit 0. Docs only, so no CI workflow ran (path filters). Details: `docs/ai/reports/phase-3-notes.md` §AN, §AO.

## Waiting for the developer (do NOT start on your own)
1. **A copy of legacy's owners' page** `/sdat-kvartiru/`, `/uz/kvartira-ijaraga-berish/`, `/en/list-your-apartment/` (saved pages, or leave to open them read-only) before WP-61 starts (DEC-121, Q-LND-012).
2. **The main checkout:** settle the local edits against `main` (#148) before `git pull`.
3. **`php artisan migrate` on the local `homi_db`:** 20 pending after WP-46 plus WP-47's four (not re-run).
4. **Local `backend/.env`:** the keys of #140 and #144 (WP-47: `ERASURE_SUBJECT_KEY`, `ERASURE_LEDGER_DISK`, the `POSTHOG_*` keys, `ANALYTICS_FORWARD_TO_POSTHOG`); a blank `ERASURE_SUBJECT_KEY` makes every first sign-in answer `503`. Edits of `.env` are denied to agents: hand a `! printf … >> backend/.env` line.
5. One real `initData` of the dev bot checked with the WP-40 script (pass/fail only).
6. Product owner, legal: `config/votes.php` (DEC-112); WP-45/46 Handoff items; WP-61 asks for HOMI's profiles and `logo-512.png`; WP-70 checks the Meta ads paragraph and the figures ×11 and 40 % (DEC-124).
7. Shared-file PRs proposed, not opened: P-N3 (`supervisor-radar` timeout vs `retry_after`); CLAUDE.md sentences for WP-40 … WP-47.
8. Dependabot #5, #60, #145, #147 and the branch `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- A PR that changes only `docs/` runs no CI workflow (`.github/workflows/*.yml` path filters): `gh pr checks` says "no checks"; merge on the local checks and the review.
- A review can show that an answered question rested on a wrong premise: ask the developer again with the corrected premise and record both answers (DEC-118's first answer, landing answer 1b).
- KI-73: the external dispatcher cannot review (Codex refuses its model, Gemini out of quota until 2026-12-09); reviews go to `executor`.
- KI-74: `collect_ids.py` skips DEC ids of three digits; take the next DEC from `24` §8.1.
- Next numbers: DEC-125, AM-139, KI-75, ADR-0022, WP-64.

## Active subagent work at handoff
- None running.
