---
updated: 2026-12-25, sixth session (#283 to #302 merged, the servers prepared up to the deploy, seven more branches)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The servers' state is in `docs/ai/reports/production-notes.md` §18; since 2026-12-24 the same session does the server work too, production included (the developer's word, the first developer agreed).

## State at handoff, 2026-12-25
- **Merged:** #283 to #302. `main` was `17f35020` when this was written; the pin of the legacy release is `index-cC-e-lty`.
- **A stack of eight branches, #303 to #309 and the last one, each on top of the one before, base `main`, merge in this order with a merge commit:**
  | # | Branch | What |
  |---|---|---|
  | 1 | `fix/privacy-owner-fingerprint` | the privacy sentence of DEC-153; only an `agent` report stores the author's fingerprint |
  | 2 | `fix/owner-parts-phones-links` | a published owner listing keeps its city and rooms; `998 901 234 567` is masked; `/privacy` in the reader's language |
  | 3 | `feat/operator-tools` | `reports:list`, `owner:holds`, `owner:show`, `owner:allow-phone`, `user:find`, `access:team`, the notice about a passed contact limit |
  | 4 | `fix/operator-guards` | `delivery:withdraw`, `delivery:pause` and `sources:reset` refuse what has no way back; the queue connection `redis-long` |
  | 5 | `fix/app-swipe-and-focus` | KI-41, KI-60, KI-67 |
  | 6 | `test/landing-browser-proofs` | the landing with a PostHog key, and in WebKit |
  | 7 | `docs/after-the-night` | the documents after #283 to #302 |
  | 8 | `fix/locale-move-on-layers` | KI-92: a layer under another language than the saved one; this file rides in it |
- **Merge word: not given for these eight.** The words of 2026-12-24 and 2026-12-25 covered #283 to #302 only. See `gh pr list` for the numbers and the checks.
- `feat/wp-48-server-defaults` is written and **not to be merged** before the soak on production (WP-48 part B).
- Next numbers: AM-140, KI-95, DEC-154, ADR-0024, WP-96.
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
1. The merge word for the stack above.
2. The reload of the PHP 8.6 service that HOMI shares with other projects (step A3; it cuts their running requests), then nginx (B1). Asked on 2026-12-25, not answered.
3. The bot tokens in the servers' `backend/.env`; the deploy (B6) waits for them. Better new ones, by `/revoke`.
4. A copy of both servers' `backend/.env` in the password manager: the keys made on 2026-12-24 exist nowhere else.
5. The logo file, the two public PostHog keys, the numeric Telegram id of the person on duty.
6. The Uzbek texts, which the developer reads in a page made for it.
7. Whether to correct `CLAUDE.md`: it still calls the webhook a stub and says that `initData` is not verified.
8. `docs/security/incident.md` §6: whether and how soon the law wants users and authorities told after a leak.

**Waiting for the operator of the old product** (an answer was promised for 2026-12-25): the service key, the answers for WP-87, the hosts of `/lm/` and `/ls/`, the city codes.

## What to build next
Nothing in the queue is free to start without an outside answer, except the gaps left open on purpose: KI-80 (the bare form without `998`), KI-86 to KI-91.

## Gotchas learned this session
- A worktree needs its own `backend/.env` with an `APP_KEY`, and `npm run build`, or `ExampleTest` fails with "Vite manifest not found". The parallel suite needs `php -d memory_limit=3G`.
- jsdom sets `inert` and does not enforce it: a unit test about the focus has to ask whether the element was usable at that moment (`watchFocus` in `tests/shell/covering-layers.test.tsx`). Only a browser proves the rest (`e2e/layer-focus.spec.ts`).
- Compare a server's own scripts with the repository's before you install over them (AM-139: the backup script).
- CI runs the Feature suites on PostgreSQL, local runs use SQLite: a test that names the `sqlite` connection is green here and red there.
- A new synthetic secret in a test fails the secret scan of the pull request, which reads every commit: build it at run time, or add a reviewed row to `scripts/security/secret-allowlist.txt`.
- `docs/migration/data/ids.csv` has CRLF line ends: `git diff --check` reports every changed row of it.

## Active subagent work at handoff
- None.
