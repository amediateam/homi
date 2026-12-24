# Performance budgets (WP-70)

The budgets come from `docs/migration/wave-1/WP-70-hardening.md` ("Performance budgets"). Written on 2026-12-24. **Nothing was measured yet**: the column "Measured" stays "not measured" until a run on staging writes a number, its date and its commit.

A missed budget is a finding. It is fixed in the owning package, or accepted in writing with the measured number.

## Budgets

| Measure | Budget | How it is measured | Can it be measured today? | Measured |
|---|---|---|---|---|
| Native API methods: me, settings, personal lists, radars, events | p95 ≤ 300 ms on staging | `php artisan perf:burst`: 200 requests at concurrency 1 and at 10 | `GET` methods: the command is new, has no test and measures one `GET` method a run. `POST /events` and other writes: no tool | not measured |
| Methods on legacy, HOMI's own share | p95 ≤ 150 ms above the source's time | a Pest benchmark with the fake legacy answering at once | No: the benchmark is not written | not measured |
| Methods on legacy, end to end | the first run is the baseline; alert at twice the baseline; never above 15 s | `php artisan perf:burst` on staging through the real driver | After the service key and the switch to `legacy`. The driver allows 5 calls a second for all of HOMI, so a burst at concurrency 10 measures the limiter | not measured |
| Webhook acknowledgement | p95 ≤ 200 ms, never above 1 s | the "request timing metric of WP-50" | **No: this metric does not exist.** The bot's metrics are counters and gauges (`backend/app/Services/Telegram/Metrics/MetricCatalogue.php`) | not measured |
| Handling of an update without the language model | p95 ≤ 1 s from receipt to the first Bot API call | timestamps of the ledger | Only near it: `telegram_updates` has `created_at` and `processed_at`, so the time to the **end** of the handling, not to the first call | not measured |
| From a match to the push | poll interval (5 min) + 60 s at p95 | `delivery_lag_seconds` (WP-57) | **No p95:** it is a gauge that keeps the last value, and it counts from the publication of the listing. `delivery_release_lag_seconds` counts from the due time and keeps the last value too | not measured |
| Digest fan-out | 10 000 users in 10 minutes | the run of WP-57 on the fake Bot API | No: no run of this size was found in the tests. By arithmetic, 10 000 messages at the pacer's 25 a second take at least 400 s; 25 a second is the limit for all sends together | not measured |
| Mini App, LCP | ≤ 2.5 s at p75 on a mobile profile | Lighthouse by hand on staging, in a viewport of Telegram's size | After the deploy to staging | not measured |
| Mini App, CLS | ≤ 0.1 | the same | the same | not measured |
| Mini App, JavaScript per route | recorded; CI fails on growth above 10 % | `scripts/perf/bundle-size.mjs` over the build output | The CI step prints the sizes and does not fail yet: no baseline is committed (`--write-baseline` after a fresh build) | not measured |
| Landing, `/`, LCP | ≤ 2.5 s | Lighthouse on staging | After the deploy to staging | not measured |
| Landing, `/`, CLS | ≤ 0.1 | the same | the same | not measured |

The hard ceiling of 15 s is the timeout of a legacy call (`backend/config/legacy.php`).

## What exists already

- The Mini App has a budget of its own since WP-33: the specs `startup.spec.ts`, `chunks.spec.ts` and `scroll.spec.ts` in `frontend/app/e2e/perf/`, the limits in `perf-budgets.json` and the check `frontend/app/scripts/check-budgets.mjs`. A part runs in every PR (step "Performance budget" of `.github/workflows/frontend-e2e.yml`), the rest by hand. It runs on stubs on a CI machine, so it finds regressions; it does not replace the staging numbers above.
- `php artisan telegram:health` and `GET /api/internal/metrics` (new) show the state of the queues and of the sends, not percentiles.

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

1. The webhook acknowledgement and the time from a match to the push need a timing metric with buckets, or a measurement at nginx. Without it two budgets cannot be checked.
2. The digest run with 10 000 users is owed. The same run would close row 29 of `docs/security/checklist.md`.
3. The benchmark of HOMI's own share on legacy methods is owed.
