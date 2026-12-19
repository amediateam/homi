---
updated: 2026-12-19 (WP-61 parts B2 #255 and C #256 and the `codex-astra` provider #254 merged; end of the day)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff
Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md`; questions «по одному и с вариантами ответа».
- 2026-12-10: «Ты мой CTO, ты должен сам все сделать. Я только прошу тебя что-то делать». Ask only for sudo, staging/production, destructive or paid actions, dependency changes.
- 2026-12-12: ADR-0022: HOMI's own local `.env*` are readable, an edit asks first. Values never go into a commit, doc, PR or external brief.
- 2026-12-19: «давай действуй как опытный оркестратор, у тебя есть все модели Codex, передай задачи и запусти параллельную разработку Модели Codex — gpt-6.3-astra (сильнейшая) и gpt-6.2-sol (для механики), нам сегодня все задачи закончить завтра запускаемся!»
- Merge permission is given per PR: on 2026-12-19 «Да, все три» covered #254, #255 and #256 only. This memory PR needs its own.

## State at handoff
- `main` = `913a6e4a`. Merged today, each after `ci` and `e2e` passed: #254 `2a25b5fd` (`codex-astra` provider), #255 `78f76d94` (WP-61 B2, the live map), #256 `913a6e4a` (WP-61 C). Their branches are deleted on GitHub and locally.
- `git worktree list` → the main checkout and `.worktrees/wp61` (`feat/wp-61-landing-a2`, merged as #245; another session's, left alone).
- WP-61 is `WAITING` in the queue and its spec: production track, product owner, WP-70. D1–D58 and "As built A1 … C" are in `docs/migration/wave-1/WP-61-landing-pages.md`.
- Next `TODO` in the queue: WP-63 (Meta ads; depends on WP-61, which is `WAITING`). Ask the developer before starting it: tomorrow's launch needs the production track first.
- Next numbers: DEC-135, AM-140, KI-82, ADR-0024, WP-93 (none used today; WP-61 numbers its decisions D-nn).
- Verify: `make ci-frontend` → exit 0 (run on the C branch before its PR).

## Done this session
- #254: `scripts/ai/routing.json` provider `codex-astra` (`gpt-6.3-astra`, `--provider codex-astra`); smoke `run.py exec --role review --provider codex-astra` → OK; CI green.
- #255 (B2): the 7 failing unit tests, `e2e/live-map.spec.ts`, review R1 (Codex Astra: 2 high, 10 medium, 5 low) fixed. Local: `vitest --project landing --project @homi/i18n` → 481 passed; landing e2e → 165 passed, 1 skipped. CI `e2e` 31m51s pass.
- #256 (C): four parallel Codex Astra streams (showcase, sections, pages, analytics), the count-up and the 47 parity scenarios by Codex Sol; reviews R1 (3/6/4) and R2 (2/4/2) fixed; a focus defect of the showcase sheet found by e2e and fixed. Local: `vitest` landing, i18n, app, config → 5 358 passed; landing e2e → 296 passed, 28 skipped; `@owner-off` → 6 passed; `make ci-frontend` → exit 0. CI `e2e` 35m9s pass.
- `posthog-js` 1.457.5 added to `frontend/landing/package.json` with the developer's approval (the Mini App's version, no new lockfile package).

## Waiting for the developer (do NOT start on your own)
1. Production track, for tomorrow's launch: the deploy of #203 and later, now with #250, #255, #256; the landing at `https://homi.uz` and `https://staging.homi.uz` (vhost, TLS, the Node process); landing env `NEXT_PUBLIC_SITE_URL`, `NEXT_PUBLIC_SUPPORT_USERNAME`, `NEXT_PUBLIC_LLM_VENDOR`, `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`, `NEXT_PUBLIC_POSTHOG_KEY`/`HOST` (cookieless mode on in HOMI's project), `API_URL`; the Mini App's `NEXT_PUBLIC_SITE_URL`; `limit_req` on the landing's `/api/`; then Lighthouse and the checklist with screenshots (WP-61 steps 16, 17).
2. Product owner: the owners' page texts (DEV-070), `faq.a8`; the privacy texts' legal review (WP-70); unchanged items of WP-92, WP-60 L18, WP-59 R7, S14.
3. Local `.env.local` files lack the new template keys (landing `NEXT_PUBLIC_LLM_VENDOR`, `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`; app `NEXT_PUBLIC_SITE_URL`); files not changed.
4. The merge of this memory PR.

## Gotchas learned this session
- Codex in a linked worktree: the lead runs `pnpm install --frozen-lockfile --offline` per worktree; Codex runs `node_modules/.bin/*` only (KI-81), cannot read `.env.example` or the worktree's git metadata. One writer per worktree.
- Both Codex models share the account's quota. A run cut by quota exits 76 with its edits in place: continue with a brief that says so. After an account switch, `run.py provider codex reset` and `provider codex-astra reset`.
- Landing e2e on this machine: two stub APIs (cabinet on and off), as `frontend/landing/README.md` says; `toBeInViewport({ ratio: 1 })` fails on sub-pixel rounding (0.99).
- With a fragment in the address, Next's handling of a `popstate` moves the focus: give it back after that (`ShowcaseSearch`).
- Merge the final earlier part before a later part writes its docs, or its decisions land out of order.
- A background Bash with `&` inside returns at once: wait with an `until` loop on the log instead.

## Active subagent work at handoff
- None. The stub APIs of the session are stopped; no Codex run is active.
