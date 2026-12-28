---
updated: 2026-12-28, tenth session, closed by the developer at midday (WP-113: the check of a new listing asks for photos, and the fixes of its review)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The servers' state is in `docs/ai/reports/production-notes.md` §18 and §20; this track does the server work too, production included.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; questions one at a time with options, and never the obvious ones: «Зачем спрашиваешь такие очевидные вещи».
- Merge permission is given per batch of pull requests, after green CI. 2026-12-28: «сливай PR после зелёного CI» (#349) and «второй PR тоже сливай после зелёного CI» (#350), both used. Ask again for the next pull request.
- 2026-12-27: «Никаких долгих тестов, долгих прогонов, гейтов. Только разработка.» The affected suites run locally in parallel; CI runs the whole.
- 2026-12-28: «Действуй как опытный оркестратор раздели грамотно задачи между моделаю Codex — gpt-6.3-astra (сильнейшая) и gpt-6.2-sol (для механики)». When Codex ran out of quota: «жди Codex вернется через 2 часа 30 минут» — the review waited for it.
- Servers: «Всё сам, включая production» (2026-12-24), for HOMI only; a backup before a change of the production database. «на хостинг сейчас не смотри».
- The repository stays public for now: no server detail, address or personal detail in a new document. «Ничего не удалять»: nothing unused is removed from the code.
- Decisions of 2026-12-24 to 2026-12-28: DEC-136 to DEC-160, `docs/migration/decisions/`.

## State at handoff
- `main` = `77dd7c45`. #349 (WP-113) and #350 (the fixes of its review) are merged, each after a green CI with the whole Playwright suite; the CI of `main` after #350 is green too. No pull request was open before the one of this file.
- WP-113 is the intake of legacy `index-DCrcEeq-` with its catch-up, an exception to DEC-154 for this release only (DEC-160). HOMI's server never asks for photos (DEC-73): only the stub scenarios `review_photos` and `review_photos_no_code` show it.
- No server has WP-102 to WP-113. **A deploy that includes WP-111 puts all twelve methods of a server on `native`.**
- The branches of #349 and #350 are deleted, locally and on GitHub.
- Local databases differ by machine: `homi` on 127.0.0.1 here (no pending migration), `homi_db` on another host for the other one. That server is PostgreSQL 19: take `pg_dump` of `postgresql@19`.
- Dependabot offers Radix as one group and no TypeScript 7 (KI-4). Never commit a `minimumReleaseAgeExclude`: pnpm accepts a version 24 hours after its release.
- Next numbers: AM-140, KI-98, DEC-161, ADR-0024, WP-114. In the audits: BR-APP-142, BR-API-204, LB-APP-108, Q-API-099.
- Verify: `gh pr list`; `make dev-check`; `cd frontend && pnpm exec vitest run --config vitest.config.mts --project app app/tests/owner`.

## Done this session
- The checkout brought up to date, five missing keys added to the local `backend/.env`, the git hooks installed: `make dev-check` → OK, 0 warnings, again after the last merge.
- WP-113: `php artisan test --parallel` → 12 487 passed, 199 skipped, PHPStan 0 errors (before #348 was taken in); Playwright owner specs 34 passed with the cabinet on, 6 with it off.
- #350: a photo delete that failed stops «Дальше» and the publish, in ordinary drafts too; files picked while a review starts or ends are no longer lost. Owner and listing tests 1 141 passed, backend owner tests 191, PHPStan 0 errors, the same 34 + 6 Playwright specs. Its last commit fixes the last review's findings and was not reviewed again.

## Waiting for the developer (do NOT start on your own)
1. Whether HOMI checks a listing before its publication (Q-SYS-010); without it nobody sees the request for photos.
2. When `source.reference` goes to `native` (`WP-97-all-regions-data.md`, last section), and the status of Yangi Toshkent.
3. The reading of the Uzbek and English privacy texts of WP-107 (the Russian one is approved, DEC-159); how support checks that the one who asks for a removal is the author or runs the channel (`rollback.md` §3.15 proposes a way).
4. The bot tokens in the servers' `backend/.env`; then B7 to B10 of `docs/infrastructure/deployment.md`. A copy of both files in the password manager.
5. The logo file, the two public PostHog keys, the numeric Telegram id of the person on duty; the Uzbek texts.
6. Whether to correct `CLAUDE.md` (it calls the webhook a stub, says `initData` is not verified, and knows nothing of WP-96 to WP-112); `docs/security/incident.md` §6.
7. `telegram.uz` has to push: `docs/api/intake-telegram-uz-request.md`, `docs/api/intake.md`. Its real data was never seen.

## Gotchas learned this session
- Until 2026-12-28 `make dev-stop` left Horizon running, one more after every restart, and a piped `make dev-start` hung. On a checkout started before the fix, `make dev-stop` ends the leftovers too.
- The owner Playwright specs need port 3001: `make dev-stop` first, then `HOMI_E2E_API_PORT=8090 scripts/dev/e2e-local.sh <specs>`; `owner-off.spec.ts` runs with `E2E_RADARS_OFF=1`. The `e2e` job of CI takes 42 to 44 minutes.
- Codex can lose its quota in the middle of a writing run (exit 76): read the diff, finish and test it. Check a "blocker" against the business rules first: one asked to hold back the autosave, which BR-APP-079 wants independent.
- A page below a layer reads the layer's `?focus=` as its own (KI-43): «Мои объявления» closed the form opened over it.
- A legacy release can lie in the old checkout as an uncommitted working copy: the changelog and `docs/releases/` there name it, `svn log` does not.
- Kept from before: `gpt-6.3-astra` refuses a security review, the `security-reviewer` agent does it; await the render of a component that calls `use()`; a change of `backend/lang` needs `tests/Unit` too (`BrandWordsTest`).
- Kept from before: the lock order of the intake is event, source listing, channel, phone key, channel listing. `artisan test` on PostgreSQL needs a database whose name ends in `_test`, one such suite at a time.

## Active subagent work at handoff
- None.
