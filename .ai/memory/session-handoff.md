---
updated: 2026-11-29 (WP-46 radar matching merged as #142 `c58b956`; DEC-114, DEC-115; AM-133 … AM-136; next WP-47)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- 2026-11-09 … 2026-11-23 (verbatim in earlier handoffs and `docs/migration/decisions/`): «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 6; no new dependencies, staging or production without the first developer; «задай все свои вопросы по одному и с вариантами ответа».
- 2026-11-21, **in force** (rule 8 of `docs/migration/wave-1/README.md`): «мы достаточно детальный план разработки сделали! так что не нужно ждатьь моего одоброение надо без останоки по плану делать! Ели только вопросы не возникнуть!».
- 2026-11-26 … 2026-11-28: «тебе самом сложно проверить .env делай сам не срашивай» (`php artisan config:show <key>`); DEC-104 … DEC-113.
- 2026-11-28 … 29 (this session): «продолжай WP-46», «продолжай по плану» (repeatedly); «сливай #140 и #141»; DEC-114 «Не больше одного раза (Рекомендуется)»; DEC-115 «Как Mini App (Рекомендуется)»; on #142 «Сливай #142 (Рекомендуется)».

## State at handoff
- `main` = `c58b956` (#142 WP-46; #141 `supervisor-radar`, #140 env keys; #137 model tiers and #139 external dispatcher of another session, ADR-0021). The main checkout is fast-forwarded to it.
- This session's last branch: `chore/session-save-wp46` (worktree `.worktrees/session-wp46`, this memory PR). Remove the worktree and the local branch by hand after its merge (`gh pr merge --delete-branch` leaves both).
- **Next package: WP-47** in queue order; the second session (DEC-109) has WP-62 — check `gh pr list` and grep its PRs for DEC/AM numbers before a push.
- **Waiting for the production track:** WP-42 … WP-45 as before (migrations, `AUTHOR_KEY_SECRET`, the call page's nginx location, `CALL_LINK_SIGNING_KEY`, the bot's token, `RADAR_REQUIRE_CHAT=false`, `RADAR_STARTER_ENABLED=false`); **WP-46:** four migrations (`2026_11_28_194641/43/44`, `2026_11_29_000335_add_activated_at_to_radars_table`), Horizon restart, the scheduler every minute, `RADAR_MATCHING_ENABLED=false` until WP-57. No flag changes.
- Verify (from a worktree's `backend/`, no `.env` there): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (4 395 tests, 4 359 passed, 36 skipped) **and** with `DB_CONNECTION=pgsql DB_DATABASE=homi_test DB_HOST=127.0.0.1 DB_USERNAME=$USER DB_PASSWORD=` (4 395 passed), `--testsuite=Pgsql --fail-on-skipped` (36 passed); `vendor/bin/phpstan analyse` (0 errors); `APP_ENV=testing APP_NAME=HOMI` + the pgsql variables: `migrate:fresh --force`, `composer openapi:check` (exit 0). All run on `607f635d` by this session.

## Done this session
- WP-46 built in two stages by subagents, then a security review (6 medium, 8 low, 3 info) and a specification review (4 bugs, 5 gaps, 4 nits) on a snapshot with probes; fix round 1 (18 items); a narrow re-review with 35 probes (0 high, 8 medium, 10 low, 9 info — one a double send under a blocked claim); fix round 2 (15 items + 2 follow-ups). Every fix test-first (reported, not re-run on the old code).
- Integrator's own checks on `607f635d`: the four runs above; the re-review's race probes copied in → 13 passed, F3b/F4/two seat cases flipped; a mutation of the at-most-once token → 2 tests red; `collect_ids.py --check` exit 0; two PostgreSQL tests fixed that depended on the time of day (`08cc38af`).
- DEC-114, DEC-115 recorded (`decisions/2026-11-29-developer-answers.md`, the strategy table, the index); AM-133 … AM-136; the spec's As built and Handoff; queue row WAITING.
- #140, #141, #142 merged after green CI (`gh pr checks`; #142 e2e passed on the first attempt).

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local dev database** (`homi_db`): 20 pending after WP-46 (16 before + 4; not re-run) — the developer's database, not migrated by an agent.
2. **Env keys in the local `backend/.env`** (blank = defaults): the WP-42/43/45 lines of the previous handoffs, plus `! printf '\nRADAR_MATCHING_ENABLED=\nRADAR_POLL_INTERVAL=\nRADAR_POLL_BUDGET_PER_MINUTE=\n' >> backend/.env`.
3. **One real `initData` of the dev bot** checked with `php <scratchpad>/wp40/check-initdata.php <file>` (pass/fail only).
4. **Production track:** the needs under "State at handoff"; the WP-46 staging test needs a real legacy key (AM-136).
5. **Product owner / legacy owner:** `config/votes.php` (DEC-112); WP-45 Handoff item 4; WP-46 Handoff item 7 (what `posted_at` means and how `sort=new` orders; the watermark tolerance is 30 minutes).
6. **Shared-file PRs, proposed, not opened:** P-N3 (`supervisor-radar` timeout 120 s vs `retry_after` 90 s in `config/horizon.php`); CLAUDE.md sentences for WP-40 … 46; a pointer in `HANDOFF.md` §7 / `setup.md`.
7. **Dependabot #5, #57 … #60** and **`chore/php-8.6`**: only with the first developer.

## Gotchas learned this session
- PostgreSQL children of `concurrently()` run on the real clock: a claim test must give its user no quiet hours (default 23–08 Tashkent), or it fails at night only.
- A test that reads SQL text must allow PostgreSQL's trailing `for update`.
- A subagent's "every fix had a failing test" is a report: re-run the reviewer's probes on the new head and mutation-check the key invariant yourself.
- Since #137 (`CLAUDE.md`, `.ai/agents/README.md`): delegate to `executor` (decisions) or `mechanic` (mechanical), not `general-purpose`; external reviews through `scripts/ai/run.py` (ADR-0021).
- Next numbers: AM-137, KI-73, ADR-0022, DEC-116.

## Active subagent work at handoff
- None running.
