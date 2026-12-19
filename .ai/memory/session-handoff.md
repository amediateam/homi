---
updated: 2026-12-17 (WP-61 part B1 #250 and the Leaflet cluster fix #251 merged, part B2 in progress; end of the day)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-17: «Обнови проект из git … продолжим разработку там где остоновились все сам сделай codex занят» — no work goes to Codex. Then: «На сегодня все! завтра продолжим!».
- «сливай … после зелёного CI» is given per PR (2026-12-17: #250, #251, #252). The PR of part B2 needs its own.

## State at handoff
- `main` = `01e2c010`, after two merges on 2026-12-17, each with `ci` and `e2e` green:
  - **#251** `b56f359d`: the pending cluster step of the Leaflet map outlived the map and made green unit runs exit 1 now and then (KI-61).
  - **#250** `01e2c010`: WP-61 part B1 (the first scene, the phone, the pins route). Decisions D22–D36 and "As built B1" are in its specification.
- This memory is #252, merged last. The branches of all three are deleted; the main checkout needs `git pull --ff-only` if it is behind.
- **Part B2** (the live map): local branch `feat/wp-61-live-map` on top of #250's last commit (merge `origin/main` into it first), worktree `.worktrees/wp61b`, one WIP commit, **not pushed**. Types and lint pass; 7 unit tests fail:
  - `tests/motion.test.ts` (4): the show now ends at `map 2` (the live beat), the tests still say `map 1`;
  - `tests/story.test.tsx` (3): queries find layers that are `inert`. Query inside the shown layer; the component may be right.
- Left in B2, in this order: those tests; `e2e/landing-versions.spec.ts` (the pins route's fields, `.phone-pin-example` is gone) and a new `e2e/live-map.spec.ts`; a look at uz, en, narrow and low windows; decisions from D37 on, "As built B2", `frontend/landing/README.md`, CLAUDE.md; a review by `executor` and of the wider pins route by `security-reviewer`; the PR.
- D37, not written down yet: one phone and one set of screens. The state comes from the show (`scriptedView`) or, once the map is live, from the visitor (`phoneReducer`); during the show the screen is `inert`.
- After B2: part C of WP-61 (steps 13–17 of its specification).
- Next numbers: DEC-135, AM-140, KI-82, ADR-0024, WP-93.
- Verify: in `.worktrees/wp61b/frontend`, `pnpm exec vitest run --project landing` → the 7 failures above and no other.

## Done this session
- B1 built, reviewed (code and security) and fixed. Local: types, lint and the three builds → exit 0; landing unit tests 256 passed; landing e2e on the production build: desktop 71 passed and 1 skipped, phone 70 passed. The full `pnpm test` exited 1 because of the timer that #251 fixes.
- #251: the new test fails without the fix and passes with it; app suite 4 699 passed, exit 0. Its browser specs ran in CI only, and passed.
- Local `homi_db`: 10 pending migrations applied after a dump (`~/Documents/homi-db-backups/homi_db-20261217-070846.dump`; a restore was not tried).

## Waiting for the developer (do NOT start on your own)
1. The production track: the deploy of #203 and later, now with #250 and #251.
2. Unchanged: the product owner's items of WP-92, WP-60 L18 and WP-59 R7, S14; the owners' page copy for WP-61.
3. Template keys missing from the local `backend/.env`, `frontend/landing/.env.local` and `frontend/app/.env.local` (files not changed).

## Gotchas learned this session
- The landing e2e needs the API on stubs; how to run it is in `frontend/landing/README.md`.
- A page's scroll-driven ranges are measured on a page that has stopped: at first the timed show began with half of the phone visible.
- Not checked for B1: Safari, Firefox, real devices.
- Gemini is out of quota until 2026-12-20 07:00.

## Active subagent work at handoff
- None. The stub API and the dev servers of this session are stopped.
