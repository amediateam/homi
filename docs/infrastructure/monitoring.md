# Monitoring and alerts (staging and production)

Purpose: what watches HOMI, where the alerts go, and how to check or change it. The production track owns this file; the development track reads it (`docs/handoff/parallel-work.md` §1). HOMI has no monitoring stack of its own. It adds jobs, rule files and one route to two existing stacks that other projects run on the same servers. Every change there is additive, backed up first, validated with `promtool` / `amtool`, and approved by the first developer. History and evidence: `docs/ai/reports/production-notes.md` §12 (CDN probes and MinIO-disk alerts: §14).

## Overview

| Layer | Runs on | Stack | Checks | Alerts go to |
|---|---|---|---|---|
| External | MinIO host `31.220.104.38` | "mars": Prometheus 2.42, Alertmanager 0.25, plus `prometheus-blackbox-exporter` 0.23 (Debian package, added for HOMI, `127.0.0.1:9115` only) | HTTPS probes of the 12 HOMI hosts (200 expected), TLS expiry; free disk of the MinIO host | route `project="homi"` → receiver `homi` → the elmarket ops chat |
| Internal | app host `159.253.19.121` | "elmarket-prod": Prometheus 3.14, Alertmanager 0.34, node_exporter 1.12 | systemd state of the HOMI units, age of the last successful backup; from `homi-metrics` (every minute): shared Redis (up, memory, evictions, RDB), queue lengths, Horizon running/paused, failed jobs, Laravel log errors, and the application's own metrics (scheduler, webhook, bot, owner cabinet, listing intake) | the existing severity routes → the elmarket ops chat (bot @nimaqattabot) |

All alerts go to one chat, the elmarket ops chat, by the developer's decision of 2026-11-13. External probes run from another host, so they also report the whole app host going down. The internal checks cannot do that, because their Prometheus runs on the host they watch.

## Alerts

| Alert | Where | Condition | Severity |
|---|---|---|---|
| `HomiEndpointDown` | external | a production URL is not 200 for 3 min | critical |
| `HomiStagingEndpointDown` | external | a staging URL is not 200 for 10 min | warning |
| `HomiCertExpiringSoon` / `HomiCertExpiryCritical` | external | certificate expires in < 14 days (1 h) / < 3 days (10 min). certbot renews at 30 days, so either one means renewal is failing | warning / critical |
| `HomiProbesMissing` | external | no `probe_success{project="homi"}` for 15 min (blackbox exporter or job gone) | warning |
| `HomiMinioDiskLow` / `HomiMinioDiskCritical` | external | `/` of the MinIO host (MinIO data; the media buckets have no quotas) has < 15 % free for 15 min / < 5 % for 5 min | warning / critical |
| `HomiProductionUnitDown` | internal | `horizon-homi` or `homi-next-{landing,app,arm}` not active for 3 min | critical |
| `HomiStagingUnitDown` | internal | the staging equivalents not active for 10 min | warning |
| `HomiBackupFailed` | internal | `homi-backup.service` in the failed state for 5 min | warning |
| `HomiBackupStale` / `HomiStagingBackupStale` | internal | last successful backup older than 26 h | critical / warning |
| `HomiMonitoringMetricsMissing` | internal | the unit metrics or `homi_backup.prom` are missing for 30 min | warning |
| `HomiRedisDown` | internal | the shared Redis does not answer `PING` for 2 min | critical |
| `HomiRedisMemoryHigh` / `HomiRedisMemoryCritical` | internal | the instance's `used_memory` > 2 GiB for 15 min / > 8 GiB for 5 min (all projects together; nothing caps or evicts it) | warning / critical |
| `HomiRedisEvicting` | internal | any `evicted_keys` in 15 min (the policy was `noeviction`; eviction can drop queued jobs) | critical |
| `HomiRedisSnapshotFailing` | internal | the last RDB snapshot failed, for 10 min (RDB is the only persistence) | warning |
| `HomiHorizonNotRunning` / `HomiStagingHorizonNotRunning` | internal | no live Horizon master, or a paused one (the `horizon:status` logic), for 5 / 15 min | critical / warning |
| `HomiQueueBacklog` / `HomiQueueBacklogCritical` | internal | > 100 / > 1000 ready jobs on one production queue for 10 min | warning / critical |
| `HomiQueueWaiting` | internal | more than 10 ready jobs on `telegram`, `telegram-support`, `notifications` or `radar` at every reading of 3 min (production) | warning |
| `HomiJobsFailing` | internal | Horizon's failed-job set grew in 15 min (production) | warning |
| `HomiLaravelErrors` | internal | ≥ 1 production log entry at ERROR or above in the last 15 min | warning |
| `HomiMetricsStale` | internal | `homi.prom` not rewritten for 5 min, or missing | warning |
| `HomiAppMetricsDown` | internal | `GET /api/internal/metrics` of production not 200 for 5 min, or its token file missing | warning |
| `HomiSchedulerStale` / `HomiStagingSchedulerStale` | internal | the scheduler's heartbeat is older than 5 min, for 2 / 15 min | critical / warning |
| `HomiWebhookPending` | internal | > 100 updates wait at Telegram for 5 min (either bot) | warning |
| `HomiWebhookError` | internal | Telegram reports a delivery error of the last 10 min; a refused secret shows here | warning |
| `HomiWebhookServerErrors` | internal | the webhook answered 5xx in the last 10 min | critical |
| `HomiWebhookMisconfigured` | internal | address or update types at Telegram differ from the configuration for 10 min | warning |
| `HomiTelegramHealthStale` | internal | `telegram:health` has had no answer for 15 min | warning |
| `HomiTelegramUpdatesStuck` | internal | stored updates left unprocessed for 15 min | warning |
| `HomiTelegramSendThrottled` | internal | `429` to more than 20 Bot API calls a minute, over 5 min | warning |
| `HomiTelegramSendFailing` | internal | > 1 % of the calls (and more than 3) fail with neither 403 nor 429, over 10 min | warning |
| `HomiTelegramBreakerOpened` | internal | the send breaker opened in the last 10 min | critical |
| `HomiNoticeUnknown` | internal | a notice with an unknown outcome in the last hour | warning |
| `HomiOwnerCabinetFailures` | internal | one of six counters grew in the last hour (label `counter`): unreachable moderator, redaction given up, failed cover, retention, erasure, erasure answer | warning |
| `HomiTransactionRetries` | internal | conflict retries of erasure or retention in the last day | warning |
| `HomiNativeTakedownUnedited` | internal | cards of taken-down listings not edited for an hour | warning |
| `HomiApi5xx` | internal | > 1 % of the `/api/v1` answers (and more than 5) are 5xx, over 5 min | critical |
| `HomiListingSourceFailing` | internal | > 5 % of the calls to the listing source (and more than 3) fail, over 10 min | critical |
| `HomiLegacyBreakerOpen` | internal | the breaker of the legacy API has been open for more than 5 min | critical |
| `HomiLegacyKeyRefused` | internal | legacy refused the service key in the last 15 min, once is enough | critical |
| `HomiLlmSpendHigh` | internal | ≥ 80 % of the daily cap of the language model is spent | warning |
| `HomiLlmFailing` | internal | > 20 % of the model calls that were sent (and more than 3) fail, over 10 min | warning |
| `HomiRadarOutboxDue` | internal | > 500 radar matches due and not sent for 10 min | warning |
| `HomiDeliveryPaused` | internal | the bot's sends have been paused (`delivery:pause`) for an hour | warning |
| `HomiOwnerPublishFailing` / `HomiContactRequestFailing` | internal | > 5 % of the publishes / > 1 % of the contact requests answer 5xx or 503, over 10 min | warning |
| `HomiContactQuotaExceeded` | internal | an account passed the hard limit of contacts in the last hour (DEC-138); the bot tells the moderators which one | warning |
| `HomiIntakeSilent` | internal | a collector in use has sent nothing for 3 h, for 15 min (label `source`) | warning |
| `HomiIntakeRejected` | internal | > 10 % of the items pushed in an hour (at least 20) are refused | warning |
| `HomiIntakeEventsStuck` | internal | > 100 intake events wait over 5 min, for 15 min; or one has failed, for 30 min (label `gauge`) | warning |
| `HomiChannelPhotosStuck` | internal | > 500 photos of active channel listings without a copy after 30 min, for 1 h | warning |

The thresholds above are starting values, set when Redis held 4.8 MB and every queue was empty. Those of the application's metrics are the ones WP-70 proposes, and WP-108 for the intake; the comment above a rule says why it has a floor. Change them in `app-host/homi.yml` and here. Of staging's `homi-metrics` values only the scheduler and Horizon raise an alert.

Probed URLs:
- production: `https://homi.uz/`, `https://app.homi.uz/ru` (`/` answers a redirect to a locale), `https://arm.homi.uz/`, `https://api.homi.uz/up`, `https://hook.homi.uz/up`, `https://cdn.homi.uz/_probe/ok.txt`;
- staging: the same paths on `staging.homi.uz` and its `app.`, `arm.`, `api.`, `hook.` and `cdn.` subdomains.

The CDN probe fetches `_probe/ok.txt` from the public bucket. The vhost never caches that path, so a 200 means nginx and MinIO on `31.220.104.38` both answer (`docs/infrastructure/cdn.md`).

The probe module is `homi_https`: IPv4, TLS required, no redirects followed, timeout 10 s, every 60 s.

How `homi-metrics` measures. It is read-only, needs no new package and never reads `.env`. Its one secret is the metrics token (below).
- **Redis:** one `INFO` on the instance gives `used_memory`, `maxmemory`, `evicted_keys`, `rdb_last_bgsave_status` and the key counts of DB 3–6.
- **Queues:** `LLEN <prefix>queues:<q>` (ready), plus `ZCARD` of `:delayed` and `:reserved`, for every queue of `config/horizon.php`: `default`, `notifications`, `telegram`, `telegram-support`, `radar`, `media`, `ingest` and `llm`. A new queue must be added to `QUEUES` in the script. The prefix is `homi-production-` (DB 3) or `homi-staging-` (DB 5).
- **Failed jobs:** `ZCARD homi_horizon:failed_jobs`. This is Horizon's 7-day set; the `failed_jobs` table holds the same failures.
- **Horizon status:** live masters are the entries in `homi_horizon:masters` from the last 14 s, and `HGET …:master:<name> status`.
- **Laravel errors:** lines that match `[YYYY-MM-DD HH:MM:SS] <env>.(ERROR|CRITICAL|ALERT|EMERGENCY):` in the last 15 min (UTC, the app timezone) in yesterday's and today's `laravel-<date>.log`, reading at most the last 20 MB of each.
- **Application metrics:** `GET https://api.<domain>/api/internal/metrics` of each environment, over loopback.
  - The bearer token is `METRICS_TOKEN` of that environment, read from `/root/.homi-secrets/metrics-<env>.token` (root, 0600) and passed through curl's standard input. A new token goes into the `.env` and into this file. `METRICS_ALLOWED_IPS` must hold `127.0.0.1`. The endpoint answers every other caller 404.
  - They land in `homi_app.prom`, each name with the prefix `homi_app_` and the label `env`, for example `homi_app_scheduler_heartbeat_timestamp{env="production"}`. Names and meanings: `App\Services\Telegram\Metrics\MetricCatalogue`; the support bot's begin with `homi_app_support_`. Two are histograms without a rule: `homi_app_webhook_ack_seconds` (budget: p95 ≤ 200 ms) and `homi_app_delivery_match_to_push_seconds`, which counts quiet hours too.
  - `homi_app_metrics_up{env}` is 1 for an answer. Without a token file the environment is skipped.
  - Why not a scrape of Prometheus itself: its token would have to be readable by the `prometheus` user, in a configuration shared with other projects.
- **Constants:** the Redis DB numbers and prefixes are constants in the script and must match each `backend/.env` (`environments.md`).

The listing intake (WP-108). For any of its alerts run `php artisan intake:status` first: pushes and items per source, events with the reasons nothing was published, photos, and the feed by city and deal, for today and the last 24 hours. It prints counts only. The gauges come from the scheduled job `metrics:intake`, so they stand still with the scheduler (`HomiSchedulerStale`). Pushes are kept for 7 days: after that the age of a silent source stays at its last value, and the alert stays on.

Not covered yet:
- The size of single MinIO buckets (`homi-backups`, the media buckets). ILM keeps backups and tmp small, and `HomiMinioDisk*` watch the disk they share.
- These signals of the WP-70 table have no metric in the application, so no rule exists: the `401` rate (the API counts status classes only), the relay to legacy (`legacy_relay_blocked_total`, WP-87 is not built), and per person or per operator counts of the owner cabinet (`request_new` to one owner, holds a day, decisions outside working hours). Numbers disclosed to one user are counted only once they pass the hard limit (`HomiContactQuotaExceeded`).
- A method whose driver is not usable at all (stubs refused, no legacy key) is not a call to the source: it shows in `HomiApi5xx`, not in `HomiListingSourceFailing`.
- Job wait times in seconds. `horizon:snapshot` records them every five minutes for Horizon's own dashboard (`/horizon`, Metrics), too rarely for WP-70's 10 seconds. `HomiQueueWaiting` counts waiting jobs every minute instead.
- The state of the scheduler's units. The heartbeat covers it; `node_exporter`'s unit list is in a shared drop-in and stays as it is.

## Files (reviewed copies in `infra/production/monitoring/`)

| Repository | Installed on the server |
|---|---|
| `app-host/homi.yml` | `/etc/prometheus/rules/homi.yml` (root 0644) on `159.253.19.121` |
| `app-host/node_exporter-textfile.conf` | `/etc/systemd/system/node_exporter.service.d/textfile.conf`. The drop-in is **shared**: elmarket added the textfile collector, and HOMI added the systemd collector, limited to the HOMI units. |
| — (written by `homi-backup`) | `/var/lib/prometheus/node-exporter/homi_backup.prom` → `homi_backup_last_success_timestamp_seconds{env}` |
| `../bin/homi-metrics`, `../systemd/homi-metrics.{service,timer}` | `/usr/local/sbin/homi-metrics`, `/etc/systemd/system/homi-metrics.{service,timer}` (every minute) → `/var/lib/prometheus/node-exporter/homi.prom` and `homi_app.prom`. The `homi-deploy` drift check compares all three. |
| `minio-host/homi.rules.yml` | `/etc/prometheus/rules/homi.rules.yml` (root 0644) on `31.220.104.38` |
| `minio-host/prometheus-homi-blackbox.yml` | appended to `scrape_configs` in `/etc/prometheus/prometheus.yml` |
| `minio-host/blackbox-homi-module.yml` | appended to `modules:` in `/etc/prometheus/blackbox.yml`; `ARGS` in `/etc/default/prometheus-blackbox-exporter` adds `--web.listen-address=127.0.0.1:9115` |
| `minio-host/alertmanager-homi.yml` (placeholders) | the first child route and the `homi` receiver in `/etc/alertmanager/alertmanager.yml` (0640 root:prometheus). Alertmanager 0.25 has no `bot_token_file` for Telegram, so the token is inline, like the stack's own receiver. |

The `homi-deploy` drift check does not compare these files. Re-check them by hand after any change.

## Check

App host:

```bash
curl -s localhost:9090/api/v1/rules | python3 -c 'import json,sys; [print(r["name"], r["health"], r["state"]) for g in json.load(sys.stdin)["data"]["groups"] if g["name"].startswith("homi") for r in g["rules"]]'
curl -s localhost:9100/metrics | grep -E '^(node_systemd_unit_state\{name="horizon-homi.service",state="active"|homi_backup_)'
```

MinIO host (the Prometheus API is under `/prom`, Alertmanager under `/am`):

```bash
curl -s 'http://127.0.0.1:9090/prom/api/v1/query' --data-urlencode 'query=probe_success{project="homi"}'
curl -s 'http://127.0.0.1:9115/probe?module=homi_https&target=https://homi.uz/' | grep -E '^probe_(success|http_status_code) '
amtool config routes test --config.file=/etc/alertmanager/alertmanager.yml project=homi severity=critical   # → homi
```

## Change

1. Edit the reviewed copy here and open a PR.
2. On the server, back up the file to `/root/.homi-backups/<date>/`.
3. Validate:
   - `promtool check rules <file>` and `promtool check config /etc/prometheus/prometheus.yml`;
   - `amtool check-config /etc/alertmanager/alertmanager.yml`;
   - `prometheus-blackbox-exporter --config.check --config.file=/etc/prometheus/blackbox.yml`.
4. Reload:
   - Prometheus: `systemctl reload prometheus` on both hosts;
   - Alertmanager: `systemctl reload prometheus-alertmanager` on the MinIO host, `alertmanager` on the app host;
   - node_exporter changes need `systemctl daemon-reload && systemctl restart node_exporter`. elmarket's `ServiceDown` waits 3 min, so a restart does not fire it.
5. Confirm:
   - `reloadConfigSuccess: true` from `/api/v1/status/runtimeinfo`;
   - `alertmanager_config_last_reload_successful 1`.

To silence HOMI during planned work, run on the MinIO host: `amtool silence add --alertmanager.url=http://127.0.0.1:9093/am project=homi --duration=1h --comment="…"`. On the app host the HOMI alerts carry `project="homi"` too, and its Alertmanager has no path prefix: `--alertmanager.url=http://127.0.0.1:9093`.

## Rollback

Each changed file has a backup in `/root/.homi-backups/20261113/` on its host.
1. Restore the file.
2. Validate and reload as above.
3. Remove `/etc/prometheus/rules/homi*.yml`.
4. `apt-get remove prometheus-blackbox-exporter` on the MinIO host. The developer's go is needed, because other projects share the host.
