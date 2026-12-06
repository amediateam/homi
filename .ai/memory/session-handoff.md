---
updated: 2026-12-06 (WP-52 merged as #176/#177, WP-53 as #179/#180; DEC-126, DEC-127; WP-54 part A built on `feat/wp-54a-radar-wizard-engine`, in review)
source-of-truth: this session; overwritten every session — owned by the development track (KI-20)
---

# Session handoff

Written for whoever continues the **development track**. The production track's state is in `docs/ai/reports/production-notes.md`.

## Developer's standing instruction
- In force: «Один пакет = одна ветка = один PR в main. В main напрямую не пушить.»; rule 8 of `docs/migration/wave-1/README.md` (2026-11-21, work the plan without waiting, stop only for questions); questions «по одному и с вариантами ответа».
- 2026-12-03: «не забивай advisor fable 5.4 у тебя для механических задач есть sonnet 5.5 сложные делай сам».
- 2026-12-06: DEC-126 «Общий лимит (Рекомендуется)» (bot card opens count toward the Mini App's daily cap); DEC-127 «Общий лимит (Рекомендуется)» (the bot's rented and realtor marks count toward the Mini App's daily report cap). Every merge went through the `gh pr merge` prompt.

## State at handoff
- `main` = `7184285` (#180). This memory PR: branch `chore/session-save-wp53`, worktree `.worktrees/session53`; remove both after its merge. The WP-52 and WP-53 worktrees and branches are removed, locally and on GitHub.
- **WAITING** (queue rows): WP-52 (two additive migrations, `TELEGRAM_ADMIN_USER_IDS`, the real `TELEGRAM_MINIAPP_URL` and support contact, `my_chat_member` in `allowed_updates`, group joins off in BotFather); WP-53 (the migration `create_bot_listing_messages_table`, the media host reachable by Telegram, `TELEGRAM_MEDIA_UPLOAD` unset; hide rules need `listing_refs`, which the stub files none of). Both then need the acceptance checklist inside Telegram.
- **WP-54 part A** (steps 1–9, the radar wizard's engine and steps 1–8; `new` stays interim): commit `52a456e5` plus a merge of `main` (`219c6f83`) on `feat/wp-54a-radar-wizard-engine`, worktree `.worktrees/wp54a`, **not pushed, no PR**. A specification review was running at handoff. Then: fix round, As built (part A) with the step-1 name differences (below), PR, CI, merge; then part B (steps 10–16).
- Step-1 name differences of WP-54, for its Handoff: `RadarLimit` (not `RadarLimitReached`), plus `NoChat`, `RadarsDisabled`; `RadarMutationKind` in `App\Enums\Radar` (a duplicate in `App\Enums`); two source features `source.reference` and `source.cities`; `CityStats` camelCase; the stub's relax options are `price` and `districts`; `DeliveryLedger::claim(User, ListingPointer, ?Radar, DeliveryOrigin)`; `RadarSaved(radarId, userId, kind, starterNumbers)`; `RadarCreateContext(entry, relaxed, locale, currency)`; edited radar from `Conversation::editRadar` (reported by the builder, not re-checked).
- The main checkout is still at `e28d8d8` with the developer's own uncommitted edits; not fast-forwarded.
- Verify (from a worktree's `backend/`, `vendor` copied with `ditto`): `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --parallel --processes=8` and once without `--parallel`, as CI (KI-75); `vendor/bin/phpstan analyse --memory-limit=2G`; `vendor/bin/pint --test`. On `wp54a` (`219c6f83`'s tree before the merge): 8 145 tests, 8 019 passed, 125 skipped, `ExampleTest` red (no Vite manifest); one process passes, max RSS 492 MB; PHPStan 0; Pint passed.

## Done this session (since the WP-51 save #174)
- **WP-52:** env #175, part A #176, part B #177. Two review rounds per part; the menu sync became a queued unique job after a row lock across an HTTP call was found.
- **WP-53:** env #178, part A #179, part B #180. Per part: security and specification reviews with probes, fix rounds test first, a narrow re-review; mutations reported red by the builder. #179's CI once failed on WP-86's `ShownPointLeakTest` (a shown point sharing four decimals with the true one for about 109 of 3 000 owner ids), fixed in `4f5d9400`; #180 froze the clock in WP-52's `TelegramHealthTest`. Both merged on green `ci` and `e2e`.
- DEC-126 and DEC-127 recorded (`docs/migration/decisions/2026-12-06-developer-answers.md`, the strategy table, the index); Q-BOT-009, Q-BOT-028, Q-BOT-038 closed by specification.

## Waiting for the developer (do NOT start on your own)
1. **`php artisan migrate` on the local `homi_db`** (WP-46/47, WP-50, WP-52, WP-53, WP-84, WP-85 migrations; PostGIS first) and the local `backend/.env` keys of #140 … #178 (blank works locally); hand a `! printf … >> backend/.env` line.
2. **The main checkout:** settle the local edits against `main` before `git pull`.
3. **Product owner:** `TELEGRAM_SUPPORT_USERNAME`, the privacy e-mail, attribution retention (WP-52 Handoff); WP-53 card style (DEC-57 open point) and whether «Скрыть похожие» shows while radars are off. The proofreader: uz/en drafts in `translation-status.json`.
4. Earlier points unchanged: legacy's owners' page before WP-61; one real `initData` check; WP-86 Handoff "Open"; `config/votes.php` (DEC-112); the privacy lines of DEC-116/125.
5. **Shared-file PRs proposed, not opened:** raise `phpunit.xml`'s `memory_limit` (KI-75: about 45 MiB of headroom left at 512M); CLAUDE.md sentences for WP-40 … WP-53 and WP-84 … WP-90; P-N3 (`supervisor-radar` timeout).
6. Dependabot and `chore/php-8.6`: only with the first developer.

## Gotchas learned this session
- A shell `cd` into a worktree removed later breaks the next command; `git -C <absolute path>` always.
- `collect_ids.py` does not track DEC ids of three digits (KI-74); its `--check` rewrites `ids.csv` line numbers.
- A redraw handler must be listed in the redraw gate even when it redraws only on an edge (`map` without a point).
- Next numbers: DEC-128, AM-139, KI-76, ADR-0022, WP-64.

## Active subagent work at handoff
- A specification review of WP-54 part A (`.worktrees/wp54a`), read-only.
