---
updated: 2026-12-14 (WP-58 merged #229/#231, WP-59 part A merged #232; WP-59 part B WIP as draft #233, handed to a colleague)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-13/14: «грамотно оркеструй Codex»; «У тебя есть и Сodex и Gemini все модели». Codex/Gemini research and build, Claude agents review, the lead decides, gates, mutates and opens the PR. «Сливать после CI» is given per PR. Adding Codex credits is paid: the developer's call.
- 2026-12-14: «Codex и Gemini вернутся через 2 часа поэтому не будем ждать закомить все и запиши где остоновились далше продолжить коллега».

## State at handoff
- `main` = `972c5b69` (#232). Merged today: #229 (WP-58 part A), #230 (support env keys), #231 (WP-58 part B), #232 (WP-59 part A). Each had `ci` and `e2e` SUCCESS (`gh pr view <n> --json statusCheckRollup`).
- **WP-59 part B is WIP:** branch `feat/wp-59-support-bot-b`, **draft PR #233**, worktree `.worktrees/wp59b` (deps installed). Commits: `dda7abbe` Codex's build; `c95eb514` the lead's race-test fix; `915f9966` fix-round decisions **Y1–Y20** (spec section "Part B fix round decided by the lead"); `cd15d84d` Gemini's partial round (its quota ran out, no report).
- **Measured by the lead on `cd15d84d`:** full suite 10 177 tests (10 015 passed, 162 skipped, 0 failed); Pgsql run alone 130/130; phpstan 0; Pint clean.
- **Quick grep audit, not a full one:**
  - present: Y1 (marker and `StringNumbersArrayStore`), Y2 (`FOR KEY SHARE` in `UserResolver`, short transactions, new Pgsql tests), Y3, Y7, Y8, Y9, Y12 (CHECK constraints), Y13, Y17's Telescope claim removed, Y18 (the processor split into `SupportUserFlow` and `SupportOperatorFlow`);
  - **missing:** Y19 (the "Support bot" runbook section in `docs/infrastructure/telegram-webhook.md`);
  - **not verified:** Y4, Y5, Y6, Y10, Y14, Y16 and the rest of Y17.
- Codex is out of credits. Gemini's quota is back at about 10:56 on 2026-12-14 (`python3 scripts/ai/run.py status`). Next numbers: DEC-135, AM-139, KI-80, ADR-0023, WP-91.

## Done this session
- **WP-58 part B (#231).** The PostgreSQL CI failure was fixed in `73e267cd`: two injection values were longer than their columns. Lead gate: 10 009 tests and Pgsql 124/124.
- **WP-59 part A (#232).**
  - Built by Codex and Gemini. Three Claude reviews, with no High or Medium left.
  - The lead's gate fixes: F1 strips a failed support row; F3 refuses an unknown serialized bot.
  - Final gate: 10 126 tests, Pgsql 124/124, 15 of 15 mutations caught.
- **WP-59 part B review.** Two Claude reviews: security found H1 (the Redis numeric-string livelock), M1–M3 and L1–L7; the specification review found test gaps. Both became Y1–Y20. The race test fix `c95eb514` was proven with a mutation (`insertOrIgnore` → `insert` caught on PostgreSQL).

## Waiting for the developer (do NOT start on your own)
1. **Colleague continuing WP-59 part B** (`gh pr checkout 233`):
   1. Audit Y1–Y20 against the code.
   2. Finish what is missing, Y19 included.
   3. Run the mutation list in the spec's fix brief (Y1, Y2 on PostgreSQL, Y3, Y7, Y9, Y13, Y17 ×2).
   4. Write the spec handoff "Part B fix round" and "As built (part B)".
   5. Run a security re-review.
   6. Mark #233 ready and merge it after green CI, with the developer's go.
2. **Production track:**
   - deploy #203–#232;
   - WP-59 part A needs no migration;
   - WP-59 part B brings one additive migration (three `support_*` tables);
   - before enabling support: a separate `telegram-support` queue (Y15) and the WP-70 privacy wording (Y16);
   - the earlier items in `docs/ai/reports/production-notes.md` and the PR bodies of #224, #225, #229 and #232.
3. **Product owner and legal:**
   - bot text drafts (ru/uz/en), the `bot.support.*` texts included;
   - whether any staff are on both the support and the moderator lists (S14).
4. **Developer:** the local `backend/composer.lock`; remove the two `.env` backups.

## Gotchas learned this session
- **Codex stops on "an existing test must change"** even for registry lists and part A placeholder tests. Name every authorised test change in the brief upfront.
- **Serializable closures are read back from their source line.** A `concurrently()` task created inside an arrow function on the same line carries the arrow function instead. Build each task as its own statement (`c95eb514`).
- **CI runs the Feature suite on PostgreSQL**, so varchar limits bite there and not on SQLite (`73e267cd`).
- **Redis returns numbers as strings.** An `is_int()` check on a cached value works on the array store and fails on Redis (H1).

## Active subagent work at handoff
- None: the executor finishing the part B round was stopped before it changed anything.
