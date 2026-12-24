---
updated: 2026-12-24 (legacy releases `index-iUBzVnPW` and `index-BQ21TiYL` in `main` with WP-93 and WP-94, all dependency updates, the PHP 8.6 pin)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-24: «Да надо перенести все! Чтобы в main было все акутальное и последное и еще чтобы не слитые ветки не было»; «Слить в main» (`chore/php-8.6`); «Оставить открытым» (PR #5).
- Merge permission is given per PR: on 2026-12-24 it covered #264, #265, #267, #268, #269 and the closing PR of the session.

## State at handoff
- `main` = the closing PR of 2026-12-24 on top of #265 `58a72fbe`. Merged that day, each after `ci` and `e2e` passed: #264 `9035a706` (Dependabot's #258 … #263 in one), #267 `e29afdd9` (WP-93, with #266), #268 `d345bcf6` (the developer's `composer update`), #269 `bcaf6fc2` (WP-94), #265 `58a72fbe` (PHP 8.6).
- **`main` is not deployable since #265 until staging and production run PHP 8.6** (`docs/infrastructure/deployment.md`). The last commit for PHP 8.5 is `bcaf6fc2`.
- The only open pull request is Dependabot #5 (TypeScript 7, KI-4); no other branch is left on GitHub.
- The legacy pin is `index-BQ21TiYL` (r54). r55 … r58 are repairs of legacy's recovered source and its parity tools, not releases (checked with `svn log -v -r 55:HEAD` on 2026-12-24 04:00).
- Next `TODO` in the queue: WP-63 (Meta ads; depends on WP-61, which is `WAITING`). Next numbers: DEC-135, AM-140, KI-83, ADR-0024, WP-95.
- Verify: `git branch -r`, `gh pr list`, `make ci-backend`, `make ci-frontend`.

## Done this session
- WP-93 (#267): the share strip, `share_bot`, the greeting launch; three review rounds. CI `e2e` pass.
- WP-94 (#269): owner labels, the deposit note, the review state, the news launch, the nine owner events in the action log, `tabular-nums` in the built CSS. Local: `php artisan test --parallel` → 10 255 passed, 163 skipped; `vitest` app, i18n, ui → 5 227 passed. One review, one High fixed, re-check "mergeable".
- #268: `composer audit` clean (the update cleared 14 advisories). #265: Pest on PHP 8.6.1 → 10 220 passed, 163 skipped; `openapi:check` exit 0.
- The closing PR: a done step whose review ended in a refusal shows no celebration (`vitest` tests/owner → 240 passed), and this memory.

## Waiting for the developer (do NOT start on your own)
1. Production track: PHP 8.6 on the hosts (CLI, FPM with `pdo_pgsql`, `gd`, `intl`, `redis`, `imagick`, the sockets in `infra/*/nginx`, Horizon's unit), or a deploy of `bcaf6fc2` before it. The backend goes out together with the Mini App.
2. Product owner: the words of «Разместил хозяин» and its sheet in ru, uz and en; whether HOMI ever wants the video check before publication (the screen exists, HOMI's server never asks for it, DEC-73).
3. The bot's owner: `ListingCardKeyboard::agentShown` reads `owner_verified` only, so a legacy listing with `owner_self` alone keeps «Это риелтор».
4. Legal (WP-70): the landing's privacy page still speaks of the mark of a verified owner.
5. Unchanged from 2026-12-19: the landing's hosts, env keys and Lighthouse (WP-61 steps 16, 17), DEV-070, `faq.a8`, WP-92's two picker questions, WP-60 L18, WP-59 R7 and S14; the new template keys missing in the local `.env.local` files.

## Gotchas learned this session
- Never read the legacy working copy: it may hold unfinished edits. Use `svn cat` and `svn diff` with a revision.
- The production CSS build writes the `font` shorthand last in its rule and resets `font-variant-*`: keep them in separate rules.
- An event the Mini App sends must also stand in `backend/config/analytics.php`; an unknown name answers `204` and is lost silently.
- `e2e` takes about 35 minutes, so batch the review fixes into one push. `make registry` settles conflicts in the package registry.
- Codex was out of credits, Gemini out of quota until 2026-12-27. A worktree without `backend/.env` needs an `APP_KEY` for `scripts/dev/e2e-local.sh`; the media address is set by the script (KI-82).

## Active subagent work at handoff
- None.
