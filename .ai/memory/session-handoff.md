---
updated: 2026-12-14 (WP-59 part B merged as #233; WP-59 WAITING; next buildable package WP-60)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-13/14: «грамотно оркеструй Codex»; «У тебя есть и Сodex и Gemini все модели»; 2026-12-14: «продолжай WP-59 часть B действуй как оркестратор и передай Codex». Codex/Gemini research and build, Claude agents review, the lead decides, gates, mutates and opens the PR. «хорошо, сливай после зелёного CI» is given per PR (2026-12-14: #233).

## State at handoff
- `main` = `b6c2b7b9` (#233 merged 2026-12-14T13:14:50Z; `gh pr view 233` → `ci` SUCCESS, `e2e` SUCCESS on head `c2420383`).
- WP-59 is **WAITING** (spec status line and README row): parts A (#232) and B (#233) merged; the production track owns the migration, the bot, the env, the `telegram-support` queue and the switch-on.
- This save-session is branch `chore/save-session-1214b` (worktree `.worktrees/save1214b`). The part B worktree `.worktrees/wp59b` is removed; its branch is merged.
- Main checkout: at `6a350d09` (behind `main`), with the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md` and `backend/.env.bak-20261212-045239` (**not gitignored**, never `git add -A`). Run `git pull --ff-only` there; none of those files is touched by the incoming commits.
- Codex and Gemini both answered `ok` (`python3 scripts/ai/run.py status`, 2026-12-14). Next numbers: DEC-135, AM-139, KI-80, ADR-0023, WP-91.
- Queue: WP-66 waits for Q-BOT-046; the next buildable package is **WP-60** (landing data; WP-41 merged). Start it with a Codex/Gemini read-only check of the spec against the code.
- Verify: from a worktree's `backend/`, `APP_KEY=base64:… php artisan test --compact --parallel`; `make test-pgsql` alone; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`.

## Done this session
- **WP-59 part B fix round (Y1–Y20).**
  - Codex audited each Y against the code and finished the round (`0ecad6cd`; brief and run in the session scratchpad).
  - Lead gate fix G1 (`af8d3fbd`): a mutation of the fan-out's thread check had survived, so the erasure test gained the `unreachable` and `refused` cases.
- **Security re-review** (Claude `security-reviewer`): no High. H1, M1, M2, L3, L5–L7 closed. M-1, L-A, L-B, I-1 and I-2 became R1–R7 (`b13f822b`); Codex built R1–R6 (`32fc5107`). A follow-up check found them closed; its Low became R7, accepted.
- **Final gate** on code `32fc5107`:
  - full suite 10 195 tests (10 033 passed, 162 skipped);
  - `make test-pgsql` 130/130;
  - Support and Privacy on PostgreSQL 300/300;
  - phpstan 0, Pint, `npm run check`;
  - 27 of 27 lead mutations caught on the final code (3 of them on PostgreSQL).
- Spec: "Part B fix round", "Part B re-review round", "As built (part B)" and status WAITING (`1a4b8b11`, `c2420383`).

## Waiting for the developer (do NOT start on your own)
1. **Production track:**
   - deploy #203–#233;
   - WP-59 part B: one additive migration (`support_threads`, `support_relays`, `support_operators` with CHECK constraints), daily `telegram:support-prune`;
   - before support is switched on: a `telegram-support` queue and Horizon supervisor (Y15), the BotFather steps and env per environment, operators press Start;
   - the steps are in the "Support bot" section of `docs/infrastructure/telegram-webhook.md` and the PR body of #233;
   - earlier items: `docs/ai/reports/production-notes.md`, the PR bodies of #224, #225, #229 and #232.
2. **Product owner and legal:**
   - bot text drafts in ru/uz/en, `bot.support.*` included;
   - S14 (staff on both the support and moderator lists);
   - **R7, decide before the switch-on:**
     - must operators' copies be deleted exactly after an erasure? Relay ids are deleted at erasure, so exact `deleteMessage` cannot be added later for threads already erased;
     - WP-70 names Telegram and the operators' accounts as processors (Y16).
3. **Developer:** the local `backend/composer.lock`; remove the two `.env` backups.

## Gotchas learned this session
- **Remove the worktree's `backend/.env` symlink** before a Codex `--write` run, so Laravel boots in its sandbox. Restore it with `ln -s` for the lead's gate.
- **zsh does not split `$M` into words:** run mutation batches from a `bash` script (session scratchpad `mut59b.py`: `name path old new sqlite|pgsql tests…`, restores the file after each run).
- **Re-run the mutations on the final code** after any later round that touches the same files; earlier catches do not carry over.
- `gh pr merge --match-head-commit` needs the full 40-character SHA.

## Active subagent work at handoff
- None.
