# Performance budgets (WP-70)

The budgets come from `docs/migration/wave-1/WP-70-hardening.md` ("Performance budgets"). Written on 2026-12-24. **Nothing was measured yet**: the column "Measured" stays "not measured" until a run on staging writes a number, its date and its commit.

A missed budget is a finding. It is fixed in the owning package, or accepted in writing with the measured number.

## Budgets

| Measure | Budget | How it is measured | Can it be measured today? | Measured |
|---|---|---|---|---|
| Native API methods: me, settings, personal lists, radars, events | p95 ≤ 300 ms on staging | `php artisan perf:burst`: 200 requests at concurrency 1 and at 10 | `GET` methods: the command measures one `GET` method a run (its test: `backend/tests/Feature/Security/PerfBurstCommandTest.php`). `POST /events` and other writes: no tool | not measured |
| Methods on legacy, HOMI's own share | p95 ≤ 150 ms above the source's time | a Pest benchmark with the fake legacy answering at once | No: the benchmark is not written | not measured |
| Methods on legacy, end to end | the first run is the baseline; alert at twice the baseline; never above 15 s | `php artisan perf:burst` on staging through the real driver | After the service key and the switch to `legacy`. The driver allows 5 calls a second for all of HOMI, so a burst at concurrency 10 measures the limiter | not measured |
| Webhook acknowledgement | p95 ≤ 200 ms, never above 1 s | `webhook_ack_seconds` of `GET /api/internal/metrics` (WP-70), a histogram with a bucket at 0.2 s and at 1 s; `support_webhook_ack_seconds` for the support bot | Yes, once the endpoint is scraped. It counts from the moment nginx hands the request to PHP until the answer is sent, so a wait for a free PHP worker is not in it | not measured |
| Handling of an update without the language model | p95 ≤ 1 s from receipt to the first Bot API call | timestamps of the ledger | Only near it: `telegram_updates` has `created_at` and `processed_at`, so the time to the **end** of the handling, not to the first call | not measured |
| From a match to the push | poll interval (5 min) + 60 s at p95 | `delivery_match_to_push_seconds{type="instant"}` (WP-70), a histogram | Partly: it counts from the match, so the poll interval before it is not in it, and quiet hours are. `delivery_lag_seconds` (from the publication) and `delivery_release_lag_seconds` (from the due time) are gauges that keep the last value only | not measured |
| Digest fan-out | 10 000 users in 10 minutes | the run of WP-57 on the fake Bot API | No: no run of this size was found in the tests. By arithmetic, 10 000 messages at the pacer's 25 a second take at least 400 s; 25 a second is the limit for all sends together | not measured |
| Mini App, LCP | ≤ 2.5 s at p75 on a mobile profile | Lighthouse by hand on staging, in a viewport of Telegram's size | After the deploy to staging | not measured |
| Mini App, CLS | ≤ 0.1 | the same | the same | not measured |
| Mini App, JavaScript per route | recorded; CI fails on growth above 10 % | `scripts/perf/bundle-size.mjs` over the build output | The CI step prints the sizes and does not fail yet: no baseline is committed (`--write-baseline` after a fresh build) | not measured |
| Landing, `/`, LCP | ≤ 2.5 s | Lighthouse on staging | After the deploy to staging | not measured |
| Landing, `/`, CLS | ≤ 0.1 | the same | the same | not measured |

The hard ceiling of 15 s is the timeout of a legacy call (`backend/config/legacy.php`).

## What exists already

- The Mini App has a budget of its own since WP-33: the specs `startup.spec.ts`, `chunks.spec.ts` and `scroll.spec.ts` in `frontend/app/e2e/perf/`, the limits in `perf-budgets.json` and the check `frontend/app/scripts/check-budgets.mjs`. A part runs in every PR (step "Performance budget" of `.github/workflows/frontend-e2e.yml`), the rest by hand. It runs on stubs on a CI machine, so it finds regressions; it does not replace the staging numbers above.
- `php artisan telegram:health` and `GET /api/internal/metrics` (new) show the state of the queues and of the sends; percentiles come only from the two histograms above.

## Rules for a run

1. Staging only. Never load production, legacy or Telegram.
2. Write down the date, the commit, the source driver of the method (`php artisan sources:list`), the size of the database and the state of the cache.
3. The command counts like any user, and its times cover the `2xx` answers only. Where the method's limit is low, most of a run is `429`: `GET /me` allows 30 a minute (`docs/security/rate-limits.md`). A `429` is not a measurement. How to measure 200 requests of such a method is open.
4. While `TELESCOPE_RECORD_ALL=true` on staging, every request is recorded, which adds time. Note it with the number, or switch it off for the run.
5. Lighthouse runs on the developer's machine. Adding it or a load generator to the repository needs approval.

## Results

| Date | Commit | Measure | Conditions | p50 | p95 | Verdict |
|---|---|---|---|---|---|---|
| — | — | no run yet | — | — | — | — |

## To decide

1. The time from a match to the push includes the quiet hours of the user (`delivery_match_to_push_seconds`), so its p95 is above the budget at night. Read it for the day hours, or decide to leave the held cards out.
2. The digest run with 10 000 users is owed. The same run would close row 29 of `docs/security/checklist.md`.
3. The benchmark of HOMI's own share on legacy methods is owed.
