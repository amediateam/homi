---
updated: 2026-12-27, ninth session (WP-102 to WP-105: listings of Telegram channels)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The servers' state is in `docs/ai/reports/production-notes.md` §18 and §20; this track does the server work too, production included.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; questions one at a time with options, and never the obvious ones: «Зачем спрашиваешь такие очевидные вещи».
- Merge permission is given per batch of pull requests, after green CI. #321 to #324: «сливай все PR после зелёного CI»; #325: «да, сливай и #325 после зелёного CI».
- 2026-12-27: «Никаких долгих тестов, долгих прогонов, гейтов. Только разработка.» The affected suites run locally in parallel; CI runs the whole.
- 2026-12-27: the main session leads external models, strongest for complex code and a smaller one for mechanical work. Then «Codex закончился лимиты! Есть Gemini agy»: until Codex has quota again use `scripts/ai/run.py exec … --provider gemini`.
- Servers: «Всё сам, включая production» (2026-12-24), for HOMI only; a backup before a change of the production database. «на хостинг сейчас не смотри».
- The repository stays public for now: no server detail, address or personal detail in a new document. «Ничего не удалять»: nothing unused is removed from the code.
- Decisions of 2026-12-24 and 2026-12-25: DEC-136 to DEC-157, `docs/migration/decisions/`.

## State at handoff
- `main` at `558c26d8`: #321 (WP-102), #322 (leftovers of WP-97), #323 (WP-103), #324 (WP-104) merged on 2026-12-27, each after a green CI.
- #325 (WP-105, `feat/wp-105-channel-safety`) carries this file; merged when its CI is green (`gh pr view 325`).
- **No server may set `source.listings.*` to `native` without WP-105**: findings 1 to 4 of the security review are closed only there.
- #5 (Dependabot, TypeScript 7) is open with a red `ci`; not to be merged.
- The local stack's `homi_db` is a development database on another host. It has the migrations up to `2026_12_27_140000`; `…150000` and `…160000` are applied after #325.
- Next numbers: AM-140, KI-97, DEC-158, ADR-0024, WP-106.
- Verify: `gh pr list`; `cd backend && php artisan test --compact --parallel --processes=4`; `scripts/security/scan-secrets.sh tree`.

## Done this session
- WP-102 to WP-105, specifications in `docs/migration/wave-1/`. Local checks: the affected suites on SQLite and PostgreSQL and PHPStan on the whole backend, 0 errors.
- A push over HTTP reached the feed, the count and the card on the local stack; the contact was checked at service level only, because the local stub switch answers it with 503.
- The security review (agent `security-reviewer`) of #321, #323, #324 and a Gemini review of #325; all findings of the second and findings 1 to 11 of the first are fixed or listed as open in `WP-105-channel-safety.md`.
- `tests/Pgsql/IntakeRemovalRaceTest.php`: seven deadlocks in two runs on the previous lock order, none in four on the present one.

## Waiting for the developer (do NOT start on your own)
1. When `source.reference` goes to `native` (`WP-97-all-regions-data.md`, last section), and the status of Yangi Toshkent.
2. Whether HOMI launches with the owners' listings alone or waits for the channels (the lead recommends to wait). The new launch plan depends on it.
3. The bot tokens in the servers' `backend/.env`; then B7 to B10 of `docs/infrastructure/deployment.md`. A copy of both files in the password manager.
4. The logo file, the two public PostHog keys, the numeric Telegram id of the person on duty; the Uzbek texts.
5. Whether to correct `CLAUDE.md` (it calls the webhook a stub, says `initData` is not verified, and knows nothing of WP-96 to WP-105); `docs/security/incident.md` §6.
6. `telegram.uz` has to push: `docs/api/intake-telegram-uz-request.md`, `docs/api/intake.md`. Its real data was never seen.

## Gotchas learned this session
- Lock order of the intake: event, source listing, channel, phone key, channel listing. An operator command commits its flag first and then erases listing by listing.
- A test's child process (`concurrently()`) has the application's classes and not the functions of the test file.
- `(int)` of a float beyond 64 bits raises a warning in PHP 8.6, which Laravel turns into a 500: compare first.
- An author key without a phone names the channel (`source:<username>`), not a person.
- `DB_CONNECTION=pgsql … artisan test` needs a database whose name ends in `_test`; run one such suite at a time.
- CI runs the Feature suites on PostgreSQL, local runs use SQLite. A synthetic secret in a test is built at run time, or gets a row in `scripts/security/secret-allowlist.txt`.
- A worktree needs an `APP_KEY` in the environment and its own `LARAVEL_STORAGE_PATH` for every parallel test process.
- `gpt-6.3-astra` refuses a security review; the `security-reviewer` agent does it.

## Active subagent work at handoff
- None.
