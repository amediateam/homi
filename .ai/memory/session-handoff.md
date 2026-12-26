---
updated: 2026-12-26, eighth session (#318 merged, WP-101 in review)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The servers' state is in `docs/ai/reports/production-notes.md` §18; since 2026-12-24 the same session does the server work too, production included (the developer's word, the first developer agreed).

## State at handoff, 2026-12-26
- **Merged:** #283 to #318 (`main` `2be3e675`). The pin of the legacy release is `index-cC-e-lty` and stays.
- **DEC-154 (2026-12-25):** nothing more is taken from the old product; `telegram.uz` pushes the listings and a colleague maintains it. Record: `docs/migration/decisions/2026-12-25-own-data.md`; what the collector has to send: `docs/api/intake-telegram-uz-request.md`.
- **DEC-155 (2026-12-25):** HOMI launches with every region of Uzbekistan (WP-96 to WP-98; #313 merged).
- **WP-97 is merged (#315).** 15 cities and regions, 206 towns and districts, Yangi Toshkent among them on the developer's word; source and naming rules in `backend/resources/reference/README.md`.
- **WP-98 is merged (#316):** the boundaries of the whole country and the location row by region outlines (KI-96 resolved). The boundary file loads only where the reference is on `native`, so the owner cabinet of a server waits for that switch.
- **WP-99 is merged (#317):** a search of the whole Andijan region takes in the city of Andijan (DEC-156, `SearchCities`).
- **WP-100 is merged (#318):** the `native` listing driver over the owner listings; no default changed.
- **WP-101 is #319** (`feat/wp-101-native-landing`): the landing's `native` driver, the note beside the publish button and the sentence in both privacy texts (DEC-157). **Its merge is not allowed yet.** Two answers are owed: whether the guessable addresses of a listing's other photos are acceptable, and the bot's sentence, which is shorter than the one the developer read.
- Codex is back since 2026-12-26: `gpt-6.3-astra` for complex code and reviews, `gpt-6.2-sol` for mechanical work; the lead specifies, runs the gates and commits. Give every run of `scripts/ai/run.py` its own `--label`: two runs of one second share a task folder.
- #311 (WP-48 part B) is closed without a merge, its branch kept. #5 (dependabot, TypeScript 7) is open: a conflict and a failed check.
- `integration/2026-12-24` exists only locally and is not merged: it conflicts with `main`, and its lines were not compared one by one. Do not push it blindly: the repository is public.
- Next numbers: AM-140, KI-97, DEC-158, ADR-0024, WP-102.
- Verify: `gh pr list`; `cd backend && php artisan test --compact --parallel --processes=4`; `cd frontend && pnpm test`; `scripts/security/scan-secrets.sh tree`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions one at a time with options, and never the obvious ones: «Зачем спрашиваешь такие очевидные вещи».
- Merge permission is given per batch of pull requests, after green CI.
- Servers: «Всё сам, включая production» (2026-12-24), for HOMI only. Files and services of other projects are never touched; a backup comes before a change of the production database.
- 2026-12-24: «на хостинг сейчас не смотри»: no work on hosting or on where the data is stored.
- 2026-12-24: the repository stays public for now and is closed later (line 14a of `docs/launch/checklist.md`). So no server detail, address or personal detail goes into a new document.
- Nothing unused is removed («Ничего не удалять»).
- All decisions of 2026-12-24 and 2026-12-25: DEC-136 to DEC-153, `docs/migration/decisions/2026-12-24-developer-answers.md`.

## Waiting for the developer (do NOT start on your own)
1. When `source.reference` goes to `native` (what is left before it: `WP-97-all-regions-data.md`, last section).
2. The reload of the PHP 8.6 service that HOMI shares with other projects (step A3; it cuts their running requests), then nginx (B1). Asked on 2026-12-25, not answered.
3. The bot tokens in the servers' `backend/.env`; the deploy (B6) waits for them. Better new ones, by `/revoke`.
4. A copy of both servers' `backend/.env` in the password manager: the keys made on 2026-12-24 exist nowhere else.
5. The logo file, the two public PostHog keys, the numeric Telegram id of the person on duty.
6. The Uzbek texts, which the developer reads in a page made for it.
7. Whether to correct `CLAUDE.md`: it still calls the webhook a stub and says that `initData` is not verified.
8. `docs/security/incident.md` §6: whether and how soon the law wants users and authorities told after a leak.

## What to build next
1. What is left before `source.reference` goes to `native`: `docs/migration/wave-1/WP-97-all-regions-data.md`, last section.
2. The merge of WP-101 (#319), see above.
3. The intake of `docs/api/intake-telegram-uz-request.md`.
4. Photo copies, districts, deduplication, own medians, the owner or realtor tag.

A new launch plan is owed: the Wave 1 one assumes the old product.

## Gotchas learned this session
- CI's first backend step is `composer ci:check`: it formats-checks every file under `backend/resources` (`vp check`), committed JSON included. Run it whole before a push.
- Laravel's `between()` of a schedule reads the clock when the schedule is defined: use a cron expression to test the hours.
- Guzzle's `stream => true` leaves curl, and `timeout` no longer bounds the whole transfer.
- A check against today's date in code that loads committed data breaks the tests that freeze the clock.
- A worktree needs its own `backend/.env` with an `APP_KEY`, and `npm run build`, or `ExampleTest` fails with "Vite manifest not found". The parallel suite needs `php -d memory_limit=3G`.
- jsdom sets `inert` and does not enforce it: a unit test about the focus has to ask whether the element was usable at that moment (`watchFocus` in `tests/shell/covering-layers.test.tsx`). Only a browser proves the rest (`e2e/layer-focus.spec.ts`).
- Compare a server's own scripts with the repository's before you install over them (AM-139: the backup script).
- CI runs the Feature suites on PostgreSQL, local runs use SQLite: a test that names the `sqlite` connection is green here and red there.
- A new synthetic secret in a test fails the secret scan of the pull request, which reads every commit: build it at run time, or add a reviewed row to `scripts/security/secret-allowlist.txt`.
- `e2e-local.sh` reads `frontend/app/.env.local`: with a bot name or a site address there, `owner-entry.spec.ts` fails (CI has neither). Prefix the run with `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME= NEXT_PUBLIC_SITE_URL=`.
- A Pest test keeps what it puts on `$this` until the whole suite ends: a large file goes through a generator, not into a property.
- `docs/migration/data/ids.csv` has CRLF line ends: `git diff --check` reports every changed row of it.

## Active subagent work at handoff
- None.
