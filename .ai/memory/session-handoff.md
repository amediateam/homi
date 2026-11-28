---
updated: 2026-11-28 (WP-45 radars merged as #136 `77a2e97`, env #135 `7d83353`; DEC-113; next WP-46)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- 2026-11-09 … 2026-11-23 (verbatim in earlier handoffs and `docs/migration/decisions/`): «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 6; no new dependencies, staging or production without the first developer; «задай все свои вопросы по одному и с вариантами ответа».
- 2026-11-21, **in force** (rule 8 of `docs/migration/wave-1/README.md`): «мы достаточно детальный план разработки сделали! так что не нужно ждатьь моего одоброение надо без останоки по плану делать! Ели только вопросы не возникнуть!».
- 2026-11-26 … 2026-11-28: «тебе самом сложно проверить .env делай сам не срашивай» (`php artisan config:show <key>`); DEC-104 … DEC-112 (`docs/migration/decisions/2026-11-2{6,7,8}-developer-answers.md`).
- 2026-11-28 (this session): «где мы остоновилис», then «продолжай по плану»; on the total radar cap «Потолок 50 всего (Рекомендуется)» = DEC-113; «чего мы ждем ?»; on #135/#136 «Сливай оба после e2e (Рекомендуется)».

## State at handoff
- `main` = `77a2e97` (#136 WP-45, #135 its env keys `7d83353`); the main checkout is fast-forwarded to it. This session's last branch: `chore/session-save-wp45` (worktree `.worktrees/session-wp45`, this memory PR); `gh pr merge --delete-branch -R …` leaves the local worktree and branch — remove them by hand.
- Not this session's: PR #137 `chore/ai-model-tiers` and the worktrees `.worktrees/ai-dispatcher`, `.worktrees/ai-model-tiers` (`git worktree list`). Do not touch them.
- **Next package: WP-46** (radar matching and delivery planning) in queue order; the second session (DEC-109) has WP-62 — no PR of it was open on 2026-11-28 (`gh pr list`).
- **Waiting for the production track:** WP-42 (two migrations, `AUTHOR_KEY_SECRET`, the photo location), WP-43 (the call page's nginx location before the deploy, `CALL_LINK_SIGNING_KEY`, the bot's token and username), WP-44 (eight migrations), WP-45 (two migrations `2026_11_28_013015`/`013016`; `RADAR_REQUIRE_CHAT=false`, `RADAR_STARTER_ENABLED=false`, `RADAR_MAX` blank, `RADAR_CREATION_ENABLED` unset until WP-57). No flag changes.
- Verify (from a worktree's `backend/`, no `.env` there): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (3 977 tests, 3 947 passed, 30 skipped) **and** with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD=` (3 977 passed), `--testsuite=Pgsql --fail-on-skipped` (30 passed); `vendor/bin/phpstan analyse` (0 errors); `APP_ENV=testing APP_NAME=HOMI` + the pgsql variables: `migrate:fresh --force`, `composer openapi:check` (exit 0). All four run on `206a5d5` by this session.

## Done this session
- WP-45 steps 6–9 on top of the 8 commits of the previous session: relax options and hints, `RadarPolicy`, the controllers' real bodies, `RadarPreviews` (with `ListingSummary::toArray()`, round-trip-tested over the stub catalogue), the IDOR rows, the 429 test; AM-132 (the previews' key needs `posted_days`).
- Two reviews on a snapshot with probes (security: 3 medium, 4 low, 5 info; specification: 1 bug, 5 gaps, 3 nits), a fix round (13 commits), a narrow re-review (10 closed, 3 partly, 4 low + 1 info new), a second round (6 commits incl. a pgsql race of the total cap); fixes made by a subagent, each with a test that failed before (reported); the integrator re-ran the four checks above on `206a5d5` and mutation-checked two preview tests.
- DEC-113 recorded (`decisions/2026-11-28-developer-answers.md`, the strategy table, the index); As built and Handoff of WP-45; the API README's radar rules; queue row WAITING.
- #135 and #136 merged after green CI (`gh pr checks`); #136's e2e failed once on KI-63 (both modes) and passed on rerun (run 46154061308 attempt 2).

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local dev database** (`homi_db`): 16 pending after WP-45 (14 before + 2; not re-run) — the developer's database, not migrated by an agent.
2. **Env keys in the local `backend/.env`** (blank = defaults): WP-42/43's line from the previous handoff (`LEGACY_MEDIA_PUBLIC_URL` … `CONTACT_HARD_LIMIT`), plus `! printf '\nRADAR_MAX=\nRADAR_REQUIRE_CHAT=\nRADAR_STARTER_ENABLED=\n' >> backend/.env`.
3. **One real `initData` of the dev bot** checked with `php <scratchpad>/wp40/check-initdata.php <file>` (pass/fail only).
4. **Production track:** the needs listed under "State at handoff".
5. **Product owner:** `config/votes.php` (DEC-112 proposals); before WP-57 the WP-45 Handoff item 4 (a per-user limiter of preview misses and relax-option source calls; drop `X-Stub-Scenario` in production).
6. **Forwarding** `docs/handoff/second-developer-prompt.md`; **CLAUDE.md** (tests on PostgreSQL in CI, the WP-40 … 45 sentences) and a pointer in `HANDOFF.md` §7 / `setup.md`: shared-file PRs, proposed, not opened.
7. **Dependabot #5, #57 … #60** and **`chore/php-8.6`**: only with the first developer.

## Gotchas learned this session
- The OpenAPI summary of a method is the first paragraph of its controller docblock: a longer docblock changed `docs/api/openapi.json` (`openapi:check` failed); keep details in the class docblock.
- A fake listing source ignores the context's user, so a "no leak" test cannot catch a user context in a shared fetch — pin the context itself (`callsOf()[..][2]->user`) and mutation-check such tests.
- Editing a file by string index after a `replace()` that changed its length splits a line (it cut `DEC-113.` in the phase notes): recompute positions after every change.
- Other sessions create worktrees under `.worktrees/` too: remove only your own.
- Next numbers: AM-133, KI-73, ADR 0021, DEC-114 (grep the other session's open PRs before a push, DEC-109).

## Active subagent work at handoff
- None running.
