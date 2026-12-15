---
updated: 2026-12-15 (WP-60 merged as #237, env keys #236; WP-60 WAITING; next buildable package WP-62)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-13/15: «грамотно оркеструй Codex»; «начинай WP-60, действуй как оркестратор и передай Codex». Codex researches and builds, Claude agents review, the lead decides, gates, mutates and opens the PR. «сливай … после зелёного CI» is given per PR (2026-12-15: #236, #237).

## State at handoff
- `main` = `d1a061a6` (#237 merged 2026-12-15T08:11:29Z; `gh pr view 237` → `ci` SUCCESS twice, `e2e` SUCCESS on head `0a8a8507`). #236 (`de543466`) added `LEGACY_LANDING_URL` and `LEGACY_LANDING_MEDIA_PUBLIC_URL`.
- WP-60 is **WAITING** (spec status line and README row); both landing features stay `stub` until the production track switches them.
- This save-session is branch `chore/save-session-1215` (worktree `.worktrees/save1215`). The WP-60 worktrees and branches are removed.
- Main checkout: at `ceddfd51` (behind `main`), with the developer's own `backend/composer.lock`, `frontend/*/AGENTS.md`, `prompt.md`, `writing-block.md` and `backend/.env.bak-20261212-045239` (**not gitignored**, never `git add -A`). Run `git pull --ff-only` there.
- Next numbers: DEC-135, AM-139, KI-80, ADR-0023, WP-91.
- Queue: WP-66 waits for Q-BOT-046. The next buildable package is **WP-62** (Mini App launch with a search filter; WP-25 and WP-36 are merged). WP-61 needs WP-62. Start with a Codex read-only check of the spec against the code.
- Verify: from a worktree's `backend/`, `APP_KEY=base64:… php artisan test --compact --parallel`; `make test-pgsql` alone; `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`; `npm run check`; after a contract change `composer openapi:export`, `pnpm types:generate` and `make ci-frontend`.

## Done this session
- **WP-60, the legacy driver of `/landing/live` and `/landing/pins`.** Four rounds:
  - Codex compared the spec with the code, and the lead decided L1–L20 (`04948f1a`); Codex built it (`b66e2431`).
  - Two Claude reviews (spec and security) found no High; the lead decided F1–F15 and Codex built them.
  - A security re-review found no High and no Medium; the lead decided G1–G9 and Codex built them.
  - Lead fixes:
    - the nginx example failed `nginx -t` (`499`); it was fixed and run on a local nginx;
    - nine negated multi-value contains were split (`33add016`).
- **Final gate on `33add016`:**
  - full suite 10 338 tests, 0 failed;
  - `make test-pgsql` 131/131;
  - phpstan 0, Pint, `npm run check`, `openapi:check`;
  - 60 of 61 lead mutations caught on the final code, 4 of them on PostgreSQL, plus 1 equivalent (`lastGood()`'s 24 h limit equals the cache TTL).
- Spec sections: "Decided by the lead", "Fix round", "Re-review round", the two "As built" and status WAITING.

## Waiting for the developer (do NOT start on your own)
1. **Production track:**
   - deploy #203–#237;
   - WP-60: set the two env keys (https only: anything else stops the application at boot outside local and testing), add the `/ls/` photo proxy from the spec's "Photos" (repeat HSTS in the location), check the scheduler runs `landing:refresh`, then `sources:set source.landing.live|pins legacy` on staging first; alerts in the PR body of #237. Step 12's defaults PR follows;
   - WP-59: the migration, the `telegram-support` queue, BotFather and env ("Support bot" in `docs/infrastructure/telegram-webhook.md`);
   - earlier items: `docs/ai/reports/production-notes.md`.
2. **Product owner and legal, before the switch-ons:**
   - WP-60 (L18): a withdrawn listing's photo keeps answering at `/ls/<id>.webp` while legacy keeps the file. Accept, or use a deny list or signed addresses;
   - WP-59 R7, S14 and the bot texts (unchanged).
3. **Developer:**
   - the local `backend/composer.lock`;
   - remove the two `.env` backups;
   - drop the empty local database `homi_nonexistent_test`, which a test run created by mistake: `dropdb homi_nonexistent_test`.

## Gotchas learned this session
- **Pest:** `expect($x)->not->toContain(a, b)` passes when only one of them is absent. Assert one value per `not->toContain()`.
- **A missing database name proves nothing:** `migrate` (through `RefreshDatabase`) creates it on PostgreSQL. To prove a run used PostgreSQL, print `current_database()` from a probe test.
- **Run Codex's nginx with `nginx -t`** (scratch prefix and config). `error_page` rejects `499`, and a `^~` prefix location hides a regex location.
- Unchanged:
  - remove the worktree's `backend/.env` symlink before a Codex `--write` run;
  - run mutation batches from scripts (the session scratchpad `mut60.py`);
  - re-run every mutation on the final code.

## Active subagent work at handoff
- None.
