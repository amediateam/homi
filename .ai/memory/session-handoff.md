---
updated: 2026-12-24 (legacy releases `index-iUBzVnPW` and `index-BQ21TiYL`, all dependency updates and the PHP 8.6 pin in `main`; local e2e runner and radar link tests)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24: «Да надо перенести все! Чтобы в main было все акутальное и последное и еще чтобы не слитые ветки не было»; «Слить в main» (`chore/php-8.6`); «Оставить открытым» (PR #5).
- Merge permission is given per PR; on 2026-12-24 it covered #264, #265 and #267 … #273. The `.env` edit of that day was one approval for one edit.

## State at handoff
- `main` = `94e00a4f` (#273). Merged on 2026-12-24 after green `ci` and `e2e`: #264 `9035a706`, #267 `e29afdd9` (WP-93), #268 `d345bcf6`, #269 `bcaf6fc2` (WP-94), #265 `58a72fbe` (PHP 8.6), #270 `ab9b31e0`, #273 `94e00a4f`. #271 `985c093f` and #272 `e11c6b91` had no CI checks: no workflow covers `scripts/dev`, `docs` or `.ai/memory`.
- **`main` is not deployable since #265 until staging and production run PHP 8.6** (`docs/infrastructure/deployment.md`). The last commit for PHP 8.5 is `bcaf6fc2`.
- **#274 (`fix/leave-warm-after-teardown`, KI-77) was left open for a colleague**: its checks had not finished when the session ended. If it is still open: merge it once `ci` and `e2e` are green, delete the branch, then look at the `frontend` run on `main`.
- Besides it only Dependabot #5 (TypeScript 7, KI-4) is open; no worktree but the main checkout.
- The legacy pin is `index-BQ21TiYL` (r54). SVN HEAD is r60; r55 … r60 are repairs of legacy's recovered source and its parity tools, not releases.
- On top of `94e00a4f` stands the commit of this handoff, pushed to `main` directly by the developer's word («commit push main») for these memory files only; the rule of one PR per package stays.
- Next `TODO` in the queue: WP-63 (Meta ads; depends on WP-61, which is `WAITING`). Next numbers: DEC-135, AM-139 (the last used is AM-138; earlier handoffs said 140), KI-83, ADR-0024, WP-95.
- Verify: `make dev-check` → `dev:check OK (0 warning(s))` on 2026-12-24; `git ls-remote --heads origin`; `gh pr list`.

## Done this session
- WP-93 (#267) and WP-94 (#269) with their intakes. `main` at `58a72fbe` on PHP 8.6.1: Pest 10 255 passed, 163 skipped; PHPStan, Pint, `openapi:check`, `registry-check` exit 0. The items of legacy's two newest changelog entries were looked up in `main` afterwards; no gap found.
- #271: `scripts/dev/e2e-local.sh` sets the media and API addresses itself (KI-82 resolved) and gives the `E2E_RADARS_OFF=1` run the next API port. Local runs: `map.spec.ts` 22, `listing-contact.spec.ts` 16, `@analytics` share strip 4, radars off 28, all passed.
- #272: `baseline.md` rows 78–83 closed. Open there: row 36 (the bot packages WP-52, WP-57).
- #273: `radar-launch.spec.ts` also covers an unknown radar and `@radars-off`; both fail on deliberately broken launch code.
- #274: the stylesheet warm-up of `packages/ui/src/lib/leave.ts` does nothing once the page is gone; its timer had failed the `frontend` run on `main` after #270 (run 51474033785) with every test passed. Local: `pnpm test`, `pnpm -r lint`, `pnpm -r typecheck` exit 0.
- Local `.env` files: the missing template keys were added (developer's approval); the landing's bot name is the stand-in `homi_local_bot`.

## Waiting for the developer (do NOT start on your own)
1. Production track: PHP 8.6 on the hosts (CLI, FPM with `pdo_pgsql`, `gd`, `intl`, `redis`, `imagick`, the sockets in `infra/*/nginx`, Horizon's unit), or a deploy of `bcaf6fc2` before it. The backend goes out together with the Mini App.
2. Product owner: the words of «Разместил хозяин» and its sheet in ru, uz and en; whether HOMI ever wants the video check before publication (the screen exists, HOMI's server never asks for it, DEC-73).
3. The bot's owner: `ListingCardKeyboard::agentShown` reads `owner_verified` only, so a legacy listing with `owner_self` alone keeps «Это риелтор».
4. Legal (WP-70): the landing's privacy page still speaks of the mark of a verified owner.
5. Staging, once WP-52 and WP-57 are deployed with radars on: tap the overflow button of a real digest of one radar. The link `?radar=<id>` was never opened from Telegram itself.
6. Unchanged from 2026-12-19: the landing's hosts, env keys and Lighthouse (WP-61 steps 16, 17), DEV-070, `faq.a8`, WP-92's two picker questions, WP-60 L18, WP-59 R7 and S14.

## Gotchas learned this session
- Never read the legacy working copy: it may hold unfinished edits. Use `svn cat` and `svn diff` with a revision.
- The production CSS build writes the `font` shorthand last in its rule and resets `font-variant-*`: keep them in separate rules.
- An event the Mini App sends must also stand in `backend/config/analytics.php`; an unknown name answers `204` and is lost silently.
- Local e2e: stop `next-app` and `next-landing` first (ports 3001, 3000) and set `HOMI_E2E_API_PORT=8090` (8080 is taken here); a worktree without `backend/.env` also needs an `APP_KEY`. The app's build deletes `public/__dev/telegram-emulator.js`: run `node boot/build.mjs && node dev/build.mjs` in `frontend/app` before `make dev-start`, and never lint during a build.
- `make dev-start` piped into another command never returns, because the servers hold the pipe: send its output to a file.
- Specs build addresses with `routes.*`, so a text search for `?radar=` misses them: look through the file names in `frontend/app/e2e` too.
- A merge starts another run on `main`: look at it too. The red one after #270 went unnoticed for hours.
- CI's `e2e` takes 35 to 45 minutes. Codex was out of credits, Gemini out of quota until 2026-12-27.

## Active subagent work at handoff
- None.
