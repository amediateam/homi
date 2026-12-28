---
updated: 2026-12-27, ninth session, closed by the developer in the evening (WP-102 to WP-112: listings of Telegram channels and the launch plan)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The servers' state is in `docs/ai/reports/production-notes.md` §18 and §20; this track does the server work too, production included.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; questions one at a time with options, and never the obvious ones: «Зачем спрашиваешь такие очевидные вещи».
- Merge permission is given per batch of pull requests, after green CI. #321 to #324: «сливай все PR после зелёного CI»; #325 to #332: the same, asked for each batch. No word is left over: ask again for the next pull request.
- 2026-12-27: «Никаких долгих тестов, долгих прогонов, гейтов. Только разработка.» The affected suites run locally in parallel; CI runs the whole.
- 2026-12-27: the main session leads external models, strongest for complex code and a smaller one for mechanical work. Then «Codex закончился лимиты! Есть Gemini agy»: until Codex has quota again use `scripts/ai/run.py exec … --provider gemini`.
- Servers: «Всё сам, включая production» (2026-12-24), for HOMI only; a backup before a change of the production database. «на хостинг сейчас не смотри».
- The repository stays public for now: no server detail, address or personal detail in a new document. «Ничего не удалять»: nothing unused is removed from the code.
- Decisions of 2026-12-24 and 2026-12-25: DEC-136 to DEC-157, `docs/migration/decisions/`.

## State at handoff
- #321 to #332 (WP-102 to WP-112, the leftovers of WP-97) merged on 2026-12-27, each after a green CI; #332 carries this file. All code of `docs/launch/plan.md` §4 is on `main`; no server has it.
- The branches and worktrees of this work are deleted. #333 and #338 (dependencies) followed; `gh pr list` shows what is open.
- The Russian text of WP-107 is approved (DEC-159); the Uzbek and English ones wait for a reading.
- **A deploy that includes WP-111 puts all twelve methods of a server on `native`.** WP-105 is in it, as the security review asked.
- Dependabot, 2026-12-28: #333 merged, #334 to #337 closed; it now offers Radix as one group and no TypeScript 7 (`.github/dependabot.yml`, KI-4). All eight `@radix-ui/*` packages of `@homi/ui` move together, to the release of 2026-12-25: `gh pr list`. Never commit a `minimumReleaseAgeExclude`: pnpm accepts a version 24 hours after its release.
- The local stack's `homi_db` is a development database on another host. All migrations up to `2026_12_27_160000` are applied and `…170000` follows with #331: `php artisan migrate:status --pending` tells. Its server is PostgreSQL 19: `pg_dump` 18 of the `PATH` refuses it, take the one of `postgresql@19`.
- WP-113 (#349, 2026-12-28, branch `feat/wp-113-review-photos`): the intake of legacy `index-DCrcEeq-`, an exception to DEC-154 (DEC-160), with its catch-up; #350 carries the fixes of its review. The next release of the old product needs a word of its own.
- Next numbers: AM-140, KI-98, DEC-161, ADR-0024, WP-114. In the audits: BR-APP-142, BR-API-204, LB-APP-108, Q-API-099.
- Verify: `gh pr list`; `cd backend && php artisan test --compact --parallel --processes=4`; `scripts/security/scan-secrets.sh tree`.

## Done this session
- WP-102 to WP-105, specifications in `docs/migration/wave-1/`. Local checks: the affected suites on SQLite and PostgreSQL and PHPStan on the whole backend, 0 errors.
- WP-106 to WP-112, specifications in `docs/migration/wave-1/`; the affected suites and PHPStan locally, the Mini App's listing and reference tests for WP-111. Not run: `promtool` over the new alert rules, query plans with real volumes, a card edited in a real Telegram chat.
- A push over HTTP reached the feed, the count and the card on the local stack; the contact was checked at service level only, because the local stub switch answers it with 503.
- The security review (agent `security-reviewer`) of #321, #323, #324 and a Gemini review of #325; all findings of the second and findings 1 to 11 of the first are fixed or listed as open in `WP-105-channel-safety.md`.
- `tests/Pgsql/IntakeRemovalRaceTest.php`: seven deadlocks in two runs on the previous lock order, none in four on the present one.

## Waiting for the developer (do NOT start on your own)
1. When `source.reference` goes to `native` (`WP-97-all-regions-data.md`, last section), and the status of Yangi Toshkent.
2. The reading of the Uzbek privacy text; how support checks that the one who asks for a removal is the author or runs the channel (`rollback.md` §3.15 proposes a way).
3. The bot tokens in the servers' `backend/.env`; then B7 to B10 of `docs/infrastructure/deployment.md`. A copy of both files in the password manager.
4. The logo file, the two public PostHog keys, the numeric Telegram id of the person on duty; the Uzbek texts.
5. Whether to correct `CLAUDE.md` (it calls the webhook a stub, says `initData` is not verified, and knows nothing of WP-96 to WP-105); `docs/security/incident.md` §6.
6. `telegram.uz` has to push: `docs/api/intake-telegram-uz-request.md`, `docs/api/intake.md`. Its real data was never seen.

## Gotchas learned this session
- A change of `backend/lang` needs `tests/Unit` too, not only Bot and I18n: `BrandWordsTest` keeps a closed list of `@` words.
- A test that fakes an event proves only that it was sent: WP-109 merged with a removal that edited nothing (WP-112).
- Await the render of a component that calls `use()` (`await act(async () => render(…))`): a synchronous `act` drops the work left in its queue, and the root never renders again. One such call left without `await` fails every later test of the file.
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
