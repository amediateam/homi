# Watch log (WP-71)

What a person reads once a day on **production** for 14 days after the announcement, or after [the go record](go-record.md) when there is no announcement yet. Where each number is read was checked in the code on 2026-12-24, not on a server. **No day has been filled in.**

- One person watches (DEC-143). First 72 hours: reachable within 15 minutes for a paging alert. After that one look a day. Nobody stands in: hours when that person sleeps or is away are not covered, so write them down here.
- A day without a look is written down as such.
- Actions are in [the rollback procedure](rollback.md). Write each one here with the time, who and why.
- No personal data and no secret in this file.

## 1. Before day 1

**Many thresholds of the specification cannot be read as written.** The table in section 2 names what to read instead. The table is not ready for use until these are done on the servers. "On `main`" means merged by 2026-12-25, not deployed; the steps are those of "First deploy of Wave 1" in [deployment](../infrastructure/deployment.md):

| Missing | Why it matters | Where it stands | Recorded in |
|---|---|---|---|
| A scheduler (`schedule:run`) on the servers | without it there is no heartbeat, no regular `telegram:health`, no radar search and no landing refresh | the timers are installed and not enabled (step B7) | [deployment](../infrastructure/deployment.md), [monitoring](../infrastructure/monitoring.md) |
| The scrape of `GET /api/internal/metrics` | the metrics below exist in the application, but nobody collects them. Counters need two readings to become a rate | on `main`: `homi-metrics` reads the endpoint over loopback. It needs the deploy and its token files (step C1) | [WP-70](../migration/wave-1/WP-70-hardening.md) |
| The alerts of WP-70 | [monitoring](../infrastructure/monitoring.md) lists the alerts that exist | the new rules are on `main`, not loaded (step C2). They also read the metrics of #290: `5xx`, listing source, breaker, service key, language model, due rows | [WP-70](../migration/wave-1/WP-70-hardening.md) |
| A baseline for the latency of legacy | the threshold is "twice the baseline"; nothing has been measured | needs the service key | [performance](../testing/performance.md) |
| The queues `radar`, `llm` and `telegram-support` in `homi-metrics` | `HomiQueueBacklog` watches every queue that `homi-metrics` reads | on `main` it reads all eight. The three exist on the servers only after the deploy; `telegram-support` matters once the support bot is on | [monitoring](../infrastructure/monitoring.md) |

## 2. Watch

"Exists" answers: can the number of the specification be read today? "New" names what #290 added: it is on `main` and can be read, the metrics at `GET /api/internal/metrics`, once it is deployed. An alert marked "new" works only after the rules are loaded and the metrics collected (steps C1, C2).

| # | Signal | Threshold | Exists | Read | Action |
|---|---|---|---|---|---|
| 1 | API errors per method | `5xx` above 0.5 % of an hour's requests, or one method above 2 % | new alert `HomiApi5xx`: above 1 % over 5 minutes, for all methods together. New: `api_responses_total` by class of status | nginx access log of the API host (status and path); alert `HomiLaravelErrors` | find the method. Native: fix and deploy. From legacy: rows 2 to 4 |
| 2 | Legacy unavailable; its breaker | above 5 % over 10 minutes; breaker open longer than 5 minutes | new alerts `HomiListingSourceFailing`, `HomiLegacyBreakerOpen` and `HomiLegacyKeyRefused`. New: `source_calls_total` by feature and result, `legacy_breaker_open`, `legacy_breaker_open_seconds`, `legacy_key_refused_total` | `php artisan legacy:ping`; `503` in the nginx log; log lines "The legacy breaker opened." and "The legacy breaker closed." | lower `LEGACY_RATE_PER_SECOND` if legacy throttles (RK-25); tell the operator. No switch helps while the source is down |
| 3 | Latency of legacy | p95 above twice the baseline of WP-70 | no: no baseline, no p95. Pulse keeps only slow requests, and its page is closed on servers | the milliseconds of `php artisan legacy:ping`, several times | as row 2; longer cache times only by a pull request |
| 4 | Legacy changed its answers | any | yes | log at `error`: "A legacy answer does not fit its contract." and `landing.legacy_contract_error`; alert `HomiLaravelErrors` | open a release-intake row (`25` §8); fix the translator first |
| 5 | Failed sign-ins | `401` above 5 % | no metric | nginx access log: `POST /api/v1/auth/telegram` with `401` | the bot token, the clock, `php artisan security:check` |
| 6 | Webhook | more than 100 updates waiting; a new last error | yes. The command already fails **at** 100 | `php artisan telegram:health`; `telegram_webhook_pending_updates`, `telegram_webhook_last_error_age_seconds`, `telegram_webhook_url_ok` | the supervisor of `telegram`; the hook host. Never register the webhook from a developer machine |
| 7 | Updates wait too long | above 10 s for 2 minutes | not yet. New: `horizon:snapshot` every five minutes, so `/horizon` shows the wait of each queue; `webhook_ack_seconds` is the time to acknowledge an update, not to handle it | `telegram_updates_stuck`; the length of the queue (`HomiQueueBacklog`); query A | more workers; look for a stuck handler |
| 8 | Failed sends | `429` above 20 a minute; other failures except `403` above 1 % | yes, as counters | `telegram_send_total` by method and result; `telegram_breaker_open_total`; `telegram_send_deferred_total` | the send rate; `delivery:pause on --by=<name> --reason=<text>` if it keeps growing |
| 9 | Chats that blocked the bot | above 5 % of the day's pushes | not a metric: events of the action log. A digest counts once | query B | what was sent the day before: too many cards per radar, a wrong digest hour |
| 10 | Delivery lag | p95 above the poll interval + 5 minutes; more than 500 due rows | rows: yes. p95: no, `delivery_lag_seconds` and `delivery_release_lag_seconds` keep the **last** value only. New: the histogram `delivery_match_to_push_seconds` gives a p95 from two readings; `radar_outbox_due`, with the new alert `HomiRadarOutboxDue` | `php artisan radar:status` (rows due); the two gauges, read several times; `delivery_failed_total` by reason | the supervisors of `radar` and `notifications`; the share of legacy calls |
| 11 | Digest and quiet hours | a digest later than 10 minutes after its hour | not as a number | by hand on the first three digest hours and the first morning; query C | `radar:status`; the scheduler |
| 12 | Cards sent twice | any confirmed duplicate | no. `delivery_unlogged_claims` counts sends **without a stored message**, not duplicates | what users report; that gauge as a hint | `delivery:pause on --by=<name> --reason=<text>`; find the cause before resuming |
| 13 | Language model | spend at 80 % of the day's cap before the evening; failures above 20 % | new alerts `HomiLlmSpendHigh` and `HomiLlmFailing`. New: the log speaks at 80 % too, beside **50 %** and **100 %**; `llm_spend_micro_usd`, `llm_spend_cap_micro_usd`, `llm_calls_total` by result | log "Language model spend alert."; query D | `php artisan llm:feature query-parsing off` |
| 14 | Queues | any failed job | yes | `php artisan queue:failed`; `/horizon`; alert `HomiJobsFailing` | read it the same day |
| 15 | Errors of the Mini App | above 1 % of sessions | rows yes, sessions no: a report carries no session | query E, against the launches; PostHog once its key is set | by client and version; fix forward |
| 16 | Landing | LCP above 2.5 s at p75; blocks without numbers | no: the landing sends no web vitals | a Lighthouse run by hand; the page itself; log `landing.serving_stale` | [rollback 3.9](rollback.md#39-the-landings-numbers); the media proxy |
| 17 | Product numbers | none | no command | query F | the daily note to the product owner |
| 18 | Reports of users | any new `fraud` report | yes: `fraud_reports_total` | `php artisan reports:list --reason=fraud --days=2` once a day; after a missed day a `--days` that covers it | [rollback 3.14](rollback.md#314-a-listing-is-reported-as-a-scam) |
| 19 | Owner listings on hold | one that waits longer than a day | yes: `owner_holds_open` | `php artisan owner:holds` once a day; one of them: `php artisan owner:show <listing>` | `owner:release` or `owner:withdraw`: a hold never ends by itself |
| 20 | Accounts over the hard limit of contacts | any | yes, while `CONTACT_HARD_LIMIT` is set (blank: nothing is counted): `contact_quota_exceeded_total`; alert `HomiContactQuotaExceeded` | the bot's message to the moderators, one per account and day | `access:block` when it collects numbers ([rollback 3.10](rollback.md#310-the-bot-is-silent-or-must-be-silent)) |

Rows 6 to 12 and row 19 need the scheduler: their gauges are written by scheduled commands or by the radars. A gauge that does not move may mean that nothing writes it.

## 3. Queries

Read only, on the production database. B and C group by Tashkent time; the others look back from now. They ran without an error on an empty local test database.

```sql
-- A. Updates of the last hour: how long until they were done
select count(*), percentile_cont(0.95) within group (order by extract(epoch from processed_at - created_at)) as p95_seconds
from telegram_updates where created_at > now() - interval '1 hour' and processed_at is not null;

-- B. Pushes and blocked chats per day
select (created_at at time zone 'Asia/Tashkent')::date as day,
       count(*) filter (where name = 'bot_alert_sent') as sent,
       count(*) filter (where name = 'bot_alert_blocked') as blocked
from user_action_log
where created_at > now() - interval '3 days' and name in ('bot_alert_sent', 'bot_alert_blocked')
group by 1 order by 1;

-- C. Digests per hour of the day
select date_trunc('hour', created_at at time zone 'Asia/Tashkent') as hour, count(*)
from user_action_log
where created_at > now() - interval '1 day' and name = 'bot_alert_sent' and props->>'kind' = 'digest'
group by 1 order by 1;

-- D. Language model today (its day is a UTC day)
select status, error_code, count(*), sum(cost_micro_usd) / 1e6 as usd
from llm_calls where created_at >= date_trunc('day', now() at time zone 'UTC') at time zone 'UTC'
group by 1, 2 order by 3 desc;

-- E. Mini App: error reports and launches of a day, then the errors by kind
select count(*) filter (where name = 'app_error') as errors, count(*) filter (where name = 'app_launch') as launches
from user_action_log where created_at > now() - interval '1 day' and name in ('app_error', 'app_launch');
select error_fingerprint, props->>'v' as version, count(*)
from user_action_log where created_at > now() - interval '1 day' and name = 'app_error'
group by 1, 2 order by 3 desc limit 20;

-- F. Product numbers of the last 24 hours
select (select count(*) from users where created_at > now() - interval '1 day') as new_users,
       (select count(*) from radars where created_at > now() - interval '1 day') as radars_created,
       (select count(*) from favorites where created_at > now() - interval '1 day') as favourites,
       (select count(*) from user_action_log where created_at > now() - interval '1 day' and name = 'bot_alert_sent') as pushes;
```

Limits: in `llm_calls` a call that the provider failed has the status `unavailable`. Query F counts radars and favourites that still exist. "Pushes" counts a digest once, however many cards it holds.

## 4. Technical signals, day by day

Write the number, or `ok`, or `not read`. The columns are the rows of section 2.

| Day | Date | Who | 1 `5xx` | 2–4 Legacy | 5 `401` | 6–7 Webhook | 8 Sends | 9 Blocked | 10–12 Delivery | 13 Model | 14 Failed jobs | 15 App | 16 Landing | 18 Reports | 19 Holds | 20 Contacts |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | | | | | | | | | | | | | | | | |
| 2 | | | | | | | | | | | | | | | | |
| 3 | | | | | | | | | | | | | | | | |
| 4 | | | | | | | | | | | | | | | | |
| 5 | | | | | | | | | | | | | | | | |
| 6 | | | | | | | | | | | | | | | | |
| 7 | | | | | | | | | | | | | | | | |
| 8 | | | | | | | | | | | | | | | | |
| 9 | | | | | | | | | | | | | | | | |
| 10 | | | | | | | | | | | | | | | | |
| 11 | | | | | | | | | | | | | | | | |
| 12 | | | | | | | | | | | | | | | | |
| 13 | | | | | | | | | | | | | | | | |
| 14 | | | | | | | | | | | | | | | | |

## 5. Product numbers, day by day

`oldbot` is the query of [the announcement](announcement.md#5-how-arrivals-are-counted).

| Day | New users | From `oldbot`, total | Radars created | Pushes | Favourites | Note |
|---|---|---|---|---|---|---|
| 1 | | | | | | |
| 2 | | | | | | |
| 3 | | | | | | |
| 4 | | | | | | |
| 5 | | | | | | |
| 6 | | | | | | |
| 7 | | | | | | |
| 8 | | | | | | |
| 9 | | | | | | |
| 10 | | | | | | |
| 11 | | | | | | |
| 12 | | | | | | |
| 13 | | | | | | |
| 14 | | | | | | |

## 6. Switches used

`sources:*` writes its own audit row. For every other switch this table is the only record.

| Date and time (UTC) | Command or key | From → to | Who | Why | Undone on |
|---|---|---|---|---|---|
| | | | | | |

## 7. Review after 14 days

| Question | Answer |
|---|---|
| Incidents | |
| Numbers against the thresholds; thresholds to change | |
| Open questions the numbers close (for example `Q-API-059`, from the measured load) | |
| What moves into Wave 2 | |
| Who took part, date | |
