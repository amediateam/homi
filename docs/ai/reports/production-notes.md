# Production track — notes

Purpose: the running log of the **production track** (first developer; staging and production servers). It replaces `session-handoff.md` for this track (`docs/handoff/parallel-work.md` §5, KI-20): a production-track session reads this file first and extends it; it never rewrites the development track's handoff. Facts only — every claim names the command that proved it or says `unverified`. No secrets: variable names, file paths and host names only.

Reading order for a production-track session: `CLAUDE.md` → `HANDOFF.md` §4 "Production track" → this file → `docs/infrastructure/deployment.md` → `docs/infrastructure/environments.md` → ADR-0011 (hosts), ADR-0013 (Next SSR on the servers) → `docs/ai/reports/phase-3-notes.md` §A (CDN / MinIO items).

Rules that apply here in addition to the mandate: every action on a server, DNS, bucket or bot is approved by the developer **each time** (batches of related steps may be approved together); back up before editing a server file; validate before restarting; record the rollback; the development track owns application code — this track asks for changes instead of making them (`parallel-work.md` §1).

## Status

| Component | State (2026-11-09) | Where |
|---|---|---|
| PostgreSQL databases and roles | **done** — `homi_db` (production) and `homi_staging_db` (staging) on `5.45.127.98`, reachable from the app host | §2 |
| Production code on the app host | **done** — `/var/www/homi.uz` = `main`, read-only deploy key, Node 26 + pnpm, composer, `.env`, migrations (23 tables) | §3 |
| nginx vhosts + TLS: `homi.uz`, `app.`, `arm.`, `api.`, `hook.homi.uz` | **live** — Let's Encrypt to 2027-02-06, HTTP/2, HSTS; verified from outside | §3, §4 |
| Processes: Horizon, three Next SSR servers | **running** under systemd as `www-data` | §3 |
| Staging (`/var/www/staging.homi.uz`, `*.staging.homi.uz`, ports 3200–3202, `homi_staging_db`, Redis 5/6) | **live** — same recipe, all five hosts `noindex`; verified from outside | §3b, §4 |
| Telegram production and staging bots | tokens not on the server yet; webhooks not registered | §5 |
| MinIO buckets, `AWS_*`, `cdn.homi.uz` / `cdn.staging.homi.uz` | **done** 2026-11-13: six `homi-*` buckets, two scoped users, CDN vhosts with TLS on `31.220.104.38`, both environments write media to MinIO; the application path (upload → WebP variants → CDN) tested end to end on both | §14, `docs/infrastructure/cdn.md` |
| Deploy script `homi-deploy` (both environments) | **done** — installed on the app host; staging: full repeat deploy, rollback and forward deploys; production: first real run `--full` on 2026-11-13 | §3c, §9 |
| Backups | **done** 2026-11-13: nightly `homi-backup` of both databases and `storage/app` to MinIO `homi-backups` (14 days); restore drill from the MinIO copy passed on 2026-11-13 | §10, §11, `docs/infrastructure/backup-recovery.md` |
| Monitoring | **done** 2026-11-13: external HTTPS/TLS probes of the 10 hosts (12 with the CDN hosts since §14) from the MinIO host, systemd-unit and backup-age checks on the app host, alerts to the elmarket ops chat; Telegram delivery tested end to end on both paths | §12, `docs/infrastructure/monitoring.md` |
| Dashboards: Telescope, Horizon (both environments) | **done** 2026-11-13: `/telescope` and `/horizon` on `api.*` behind nginx basic auth (user `homi`, a password per environment); Telescope records everything except `/up` (`TELESCOPE_RECORD_ALL=true`), pruned to 24 h every hour | §15, `docs/infrastructure/deployment.md` "Dashboards" |

## Resume here (state at 2026-11-13)

- **2026-11-12/13.**
  - The shared Redis was checked (§8): `noeviction`, no `maxmemory`, RDB only.
  - The development track's PR #9 (kvadro² plan) was reviewed: the production parts, as a PR comment.
  - PRs #10 (infra fixes) and #11 (ADR-0015) were merged on 2026-11-13 at the developer's request, without the second developer's review (§6).
  - The apply batch ran the same day (§9): both environments are at `e654925`, with the reviewed vhosts, units and script installed, and there is no drift.
  - Backups are live (§10). `homi-backup.timer` runs nightly to MinIO `homi-backups`. The first runs for both environments were verified, including a download checked with `sha256sum -c`.
  - Monitoring is live (§12). It is built on two existing stacks: external probes on the MinIO host and internal checks on the app host. Alerts go to the elmarket ops chat. A test alert went through both Alertmanagers, with firing and resolved both delivered (§12 item 6).
  - PR #13 (backups) was merged on 2026-11-13 at the developer's request («смёржи #13 и сделай шаг на сервере»), followed by the post-merge step (§10 item 9): both environments were then at `05a7354`, and the new `homi-deploy` was installed.
  - Runtime monitoring is live (§13): the shared Redis, queues, Horizon, failed jobs and Laravel log errors, through `homi-metrics` every minute.
  - **Media on MinIO is live (§14).**
    - Buckets `homi-{public,private,tmp}` and `homi-staging-*` exist, with users `homi-app` and `homi-staging-app`.
    - `cdn.homi.uz` and `cdn.staging.homi.uz` run on the MinIO host with TLS.
    - Both `backend/.env` files point the media disks at S3.
    - The CDN probes and the MinIO-disk alerts are in the monitoring.
  - **Staging was unreachable from outside on 2026-11-13 from about 13:18 to 15:21 UTC (AM-46), and that is resolved.**
    - The new explicit DNS record `cdn.staging.homi.uz` had shadowed the `*.homi.uz` wildcard for every other `*.staging.homi.uz` name.
    - The developer then added explicit A records for each staging name. `HomiStagingEndpointDown` cleared by 15:21:27 UTC (§14 item 7).
  - **The Telescope and Horizon dashboards are open behind nginx basic auth on both environments (§15).**
    - Telescope records everything while HOMI is in development.
    - **Set `TELESCOPE_RECORD_ALL=false` before real user traffic**, because entries then carry personal data.
  - The kvadro² migration plan is on `main` (PR #9, `docs/migration/`), and the development track owns it.
    - **PostGIS 3.7.0 is installed (DEC-09, §17).** It is enabled in `homi_staging_db`; `homi_db` gets it before the first production deploy with geography columns.
    - The DB host now runs PostgreSQL 18.7. Upgrade PostgreSQL and PostGIS together (AM-48).
  - Open decision: which bot gets `hook.homi.uz` (§8). Since PR #9 this is DEC-05 (bot custody).
- **Repository.** Everything is on `main`. New work on this track branches from `origin/main` and goes through a PR.
- **Servers.** Production and staging are live at `d9a5328` since 2026-11-13. That commit is PR #21, merged and applied at the developer's request («смержи #21 и примени 1–6», §15). `/var/lib/homi-deploy/{production,staging}.sha` = `d9a5328`.
  - The checkouts contain `infra/`, so the drift check compares 10 vhosts, the Horizon, backup, metrics and Telescope-prune units, their timers, `homi-deploy`, `homi-backup` and `homi-metrics`. All are the same: both dry runs show 14 `ok` and 0 `WARNING`.
  - Backups of the replaced files are in `/root/.homi-backups/20261113/` on each host (§9, §12, §13).
- **Check in one command:** `ssh root@159.253.19.121 'homi-deploy staging --dry-run && homi-deploy production --dry-run'`. Each should print "nothing to deploy", 14 checks `ok` and no `WARNING`. That held on 2026-11-13 (§9).
- **Next, in this order.** Each item needs the developer's go.
  0. ~~DNS for the staging names~~ done 2026-11-13. The developer added the records, and `HomiStagingEndpointDown` cleared (AM-46, §14 item 7).
  1. Decide which bot gets `hook.homi.uz` (§5 item 10). Then: the bot tokens, which the developer writes into `.env`, and the webhooks.
  2. ~~Backups~~ done 2026-11-13 (§10). Follow-ups:
     - ~~a restore drill into a scratch database~~ passed 2026-11-13 (§11);
     - ~~encryption~~ not needed: the developer's decision of 2026-11-13 (§6);
     - a second off-host copy. Since §14 it should also cover the media buckets, which `homi-backup` does not copy and which live on MinIO's single disk;
     - ~~an alert when `homi-backup.service` fails~~ done 2026-11-13 (`HomiBackupFailed`, `HomiBackupStale`, §12).
  3. The rest of §5, in the order the developer picks:
     - ~~MinIO and `cdn` DNS~~ done 2026-11-13 (§14);
     - the SVN commit on the app host, which needs the owner's credentials. The MinIO host's commit was done on 2026-11-13 as r76 (§14 item 11);
     - ~~`TELESCOPE_ENABLED`~~ done 2026-11-13: Telescope stays on, behind basic auth (§15);
     - a deploy trigger and atomic releases;
     - release tag vs `main`.
- **Who.** This is the first developer's track. SSH, DNS and server credentials are not handed over to the second developer (`HANDOFF.md` §5), so the developer has to hand over access before the colleague can continue here.
- **Next numbers:** AM-49, KI-27. AM-46 and AM-47 are in §14, and AM-48 is in §17. PR #9 takes AM-44, AM-45, KI-25 and KI-26. Check `main` first; the other track may have taken more.

## 1. Servers as found (survey 2026-11-09, read-only)

Both hosts are shared with other projects; nothing below was changed except what §2–§3 list.

**App host `159.253.19.121`** (`sd420adbb.fastvps-server.com`, Debian 12 bookworm, 8 vCPU, 32 GB RAM, uptime 65 days):
- nginx 1.30.6 on 80/443 serving ~75 vhosts of other projects; `/etc/nginx` is an **SVN working copy** (`svn://159.253.19.121/server`) with its own `CLAUDE.md`: vhosts in `sites-available/<app>/<sub>.conf`, flat symlinks via `add.sh`, `nginx -t` before reload, certbot per host name. php-fpm pools run as `www-data` (`php8.5-fpm.sock` 32 children, `php8.4-fpm.sock`); PHP 8.5.12 CLI with `pdo_pgsql`, `pgsql`, `redis`, `imagick`.
- Other projects are SVN checkouts under `/var/www/<domain>/` (root-owned, `www-data` runtime); Laravel workers run as systemd units (`horizon-appuz.service`, `octane.service`, `pulse-*`). Node 25.2.1 via nvm under `/root`, no pnpm; pm2 installed but never used (no dump) — the survey's `pm2 -v` accidentally spawned its daemon, killed again (`pm2 kill`, verified with `pgrep`).
- A **local** PostgreSQL 18.6 cluster with 13 other databases listens on `127.0.0.1` and `159.253.19.121:5432` — HOMI does not use it (ADR-0011). Redis 8.10.3 on `127.0.0.1:6379`, no password, `databases 16`, DB 0–2 in use by others.
- certbot 2.1.0 with `certbot.timer`, 87 certificates, ACME webroot `/var/www/letsencrypt` served by `acme-default.conf`, global deploy hook `renewal-hooks/deploy/reload-nginx.sh` (`nginx -t && systemctl reload nginx`).
- ufw: default deny incoming; 80/443 open; inbound 5432 open (pre-existing, for the local cluster). `/root/.postgresql/root.crt` from an earlier setup makes libpq's `sslmode=require` verify certificates under `root` (irrelevant since TLS to the DB is off).
- Round trip to the DB host 0.5 ms (`ping`); the route leaves through the gateway — the hosts are **not** on a private network.
- DNS (`dig`, 2026-11-09): `homi.uz`, `www`, `app`, `arm`, `api`, `hook`, `cdn`, `staging` **all** resolve to `159.253.19.121` (NS fastdns24); `cdn` must move to `31.220.104.38` when MinIO is provisioned (developer owns DNS).

**DB host `5.45.127.98`** (`s59a6108d.fastvps-server.com`, Debian 13 trixie, 8 vCPU, 32 GB RAM, 251 GB disk at 17 %):
- PostgreSQL 18.6 (pgdg), cluster `18/main`, config `/etc/postgresql/18/main/` with `include_dir = 'conf.d'`; other database `kc_db`. `max_connections 100`, `shared_buffers 128 MB` (default), `password_encryption scram-sha-256`, `ssl on` (self-signed snakeoil cert), `log_statement none`, server timezone `Asia/Tashkent`.
- Extensions available, none installed: `pg_trgm 1.6`, `citext 1.8`, `unaccent 1.1`, `btree_gist 1.8`. **PostGIS not installed**; `postgresql-18-postgis-3` 3.7.0 available from pgdg — input for the T7 gate.
- Two firewall layers: ufw (IP whitelist incl. `159.253.19.121` and `31.220.104.38`) **and** an nftables `inet filter` table (`/etc/nftables.conf`, policy drop). `nftables.service` is disabled yet the ruleset is loaded — what loads it at boot is `unverified`. fail2ban active.

**MinIO host `31.220.104.38`** (`srv740740`): reachable over SSH; `minio` active, `mcli RELEASE.2025-08-13`, vhosts `s3.hc`, `cdn.proagent`, `cdn.smartagent`, `cmd.hc`, `p.hc`, `img.elbozor` — matches `phase-3-notes.md` §A. Nothing done there yet.

## 2. Done 2026-11-09 — PostgreSQL for HOMI (DB host)

1. **Roles and databases** (`sudo -u postgres psql`, `ON_ERROR_STOP`): `homi_db` and `homi_staging_db`, each `LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION`, owning the same-named database (`UTF8`, `en_US.UTF-8`), `REVOKE CONNECT, TEMPORARY … FROM PUBLIC`, `GRANT … TO <owner>`, `ALTER DATABASE … SET timezone TO 'UTC'`. Proof: `pg_database.datacl = {homi_db=CTc/homi_db}` / `{homi_staging_db=CTc/homi_staging_db}`; `has_database_privilege('kc_db','homi_db','CONNECT')` → `false`.
   - Passwords: no plaintext reached the DB host. The production password (from the developer) was hashed locally into a SCRAM-SHA-256 verifier (`pbkdf2 4096`); the staging password was generated **on the app host** (`openssl rand -hex 20`) into `/root/.homi-secrets/staging-db.password` (0600) and hashed there. `pg_authid.rolpassword` starts with `SCRAM-SHA-256$` for both.
2. **Listen on the public interface**: `/etc/postgresql/18/main/conf.d/homi.conf` with `listen_addresses = 'localhost,5.45.127.98'`; validated via `pg_file_settings`; `systemctl restart postgresql@18-main` (approved; `kc_db` reconnected). `ss -ltn` shows `5.45.127.98:5432`.
3. **pg_hba** (`pg_hba.conf` lines 135–136, backups `pg_hba.conf.bak-*-homi*`): `host homi_db homi_db 159.253.19.121/32 scram-sha-256`, `host homi_staging_db homi_staging_db 159.253.19.121/32 scram-sha-256`; `pg_reload_conf()`, 0 errors in `pg_hba_file_rules`. First written as `hostssl`, changed to `host` after the no-TLS decision (§6).
4. **nftables**: `nft add rule inet filter input tcp dport 5432 ip saddr 159.253.19.121 accept` (handle 15) and the same line in `/etc/nftables.conf` (backup `*.bak-*-homi`, `nft -c -f` OK, file not reloaded). ufw already allowed the app host.

Verified from the app host: `psql … sslmode=disable` as `homi_db` → `ssl=false`, `TimeZone=UTC`; PHP PDO as `www-data` → OK; wrong password → `FATAL: password authentication failed`; cross-database logins (`homi_db`→`postgres`, staging→production, production→staging) → `no pg_hba.conf entry`; before the nftables rule → `timeout expired`, after → connected.

Rollback: remove `conf.d/homi.conf`, restore `pg_hba.conf` from the oldest `*-homi` backup, restart; `nft delete rule inet filter input handle 15` + restore `/etc/nftables.conf`; `DROP DATABASE` / `DROP ROLE` (destructive — developer's approval).

## 3. Done 2026-11-09 — production bring-up on the app host

Approved in four batches (database access, code + env + migrations, Horizon + api/hook vhosts + assets, Next builds + units + vhosts).

1. **Code**: deploy key `/root/.ssh/homi_deploy_ed25519` (ed25519, generated on the server), public half registered via `gh repo deploy-key add` as **read-only** key id 169208854; GitHub's host key pinned by fingerprint (`SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU`) in `/root/.ssh/known_hosts`; SSH alias `github.com-homi`. `git clone --branch main` → `/var/www/homi.uz` at `591ceb4` (7.6 MB). `git push --dry-run` is refused (read-only key).
2. **Toolchain**: `nvm install 26` → Node 26.13.0 (npm 11.20.0) beside 25.2.1, default alias unchanged; `npm i -g pnpm@11.24.0` into that Node's `bin/`. Copy `/opt/node-v26.13.0` → symlink `/opt/node26` so systemd units running as `www-data` can execute it (`/root` is 0700). `composer install --no-dev --prefer-dist --optimize-autoloader` → Laravel 13.40.0 (`check-platform-reqs` all `success`). Backend starter UI built once (`npm ci && npm run build`, 10 assets, `public/build/manifest.json`) so `api.homi.uz/` renders instead of failing on the Vite manifest.
3. **`backend/.env`** from `.env.example` (`root:www-data`, 0640): `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.homi.uz`, `LOG_STACK=daily`, `LOG_LEVEL=info`, `DB_HOST=5.45.127.98`, `DB_DATABASE=homi_db`, `DB_USERNAME=homi_db`, `DB_PASSWORD` (set), `DB_SSLMODE=disable`, `REDIS_DB=3`, `REDIS_CACHE_DB=4`, `REDIS_PREFIX=homi-production-`, `BROADCAST_CONNECTION=log`, `MEDIA_PUBLIC_URL=https://cdn.homi.uz`, `TELEGRAM_WEBHOOK_URL=https://hook.homi.uz/telegram/webhook`, `TELEGRAM_WEBHOOK_SECRET` (generated), `CORS_ALLOWED_ORIGINS=https://homi.uz,https://app.homi.uz,https://arm.homi.uz`, `REVERB_*` random, `APP_KEY` via `key:generate`. **Empty on purpose:** `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, all `AWS_*` and `MEDIA_*_BUCKET`. `storage/` and `bootstrap/cache` → `www-data:www-data`.
4. **Migrations** as `www-data`: `php artisan migrate --force` → 13 migrations, `db:show` → 23 tables on `homi_db`; `php artisan about` → production, debug OFF, cache/queue redis, session database, logs stack/daily.
5. **Horizon**: `/etc/systemd/system/horizon-homi.service` (copy in `infra/production/systemd/`, modelled on `horizon-appuz.service`), `enable --now` → `active`; `horizon:status` → `Horizon is running.`; Redis DB 3 holds its keys, DB 0 untouched (790 keys before and after).
6. **Next.js**: `frontend/*/.env.local` with the public production URLs (`NEXT_PUBLIC_API_URL=https://api.homi.uz/api/v1`, `NEXT_PUBLIC_CDN_URL=https://cdn.homi.uz`, `NEXT_PUBLIC_APP_URL=https://app.homi.uz` for landing, `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME` empty); `pnpm install --frozen-lockfile` (345 packages), `pnpm -r build` → three `BUILD_ID`s; `.next` dirs → `www-data`. Units `homi-next-{landing,app,arm}.service` → `active`, `ss -ltn` shows `127.0.0.1:3100–3102`, `curl 127.0.0.1:310x/` → 200; RSS ≈ 125 MB each.
7. **nginx**: `sites-available/homi/{homi,app.homi,arm.homi,api.homi,hook.homi}.conf` + flat symlinks (copies in `infra/production/nginx/`), logs `/var/log/nginx/homi/`. Two-phase: port-80 servers first (`nginx -t`, reload), `certbot certonly --webroot -w /var/www/letsencrypt` for five lineages (`homi.uz` + `www.homi.uz`, `app.homi.uz`, `arm.homi.uz`, `api.homi.uz`, `hook.homi.uz`; all `notAfter` 2027-02-06), then the TLS servers (`nginx -t`, reload). `svn add sites-available/homi` done; **`svn commit` failed** (`E170001: Can't get username or password`) — the files are in the working copy, uncommitted.

Assumption mismatches found while doing it:
- **AM-39** — `next start` ignores the `HOSTNAME` environment variable (that is for the standalone `server.js`): the first unit version listened on `*:310x`. ufw's default deny kept the ports closed externally (probed from outside: timeout), and the units were fixed within minutes to `next start -H 127.0.0.1 -p <port>`; `ss -ltn` now shows `127.0.0.1` only.
- **AM-40** — the host's `nginx.conf` sets a global `fastcgi_temp_file_write_size` smaller than the `64k`/`32×32k` buffers copied from the house API vhost; `nginx -t` failed (`[emerg] "fastcgi_temp_file_write_size" must be equal to or greater than …`) until `fastcgi_temp_file_write_size 256k;` was added to the php location as the house file does. Because `-t` failed, the reload did not happen — nginx kept the port-80 bootstrap config, nothing broke.

## 3b. Done 2026-11-09 — staging bring-up on the same host

Approved as one batch («Дальше по очереди: staging»). DNS checked first: `staging.homi.uz`, `app.`, `arm.`, `api.`, `hook.`, `cdn.staging.homi.uz` all resolve to `159.253.19.121` (`dig`).

1. **Code and backend**: `git clone --branch main` through the same deploy key → `/var/www/staging.homi.uz` at `591ceb4`; `composer install --no-dev`; `backend/.env` from `.env.example` with `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL=https://api.staging.homi.uz`, `DB_DATABASE=homi_staging_db`, `DB_USERNAME=homi_staging_db`, `DB_PASSWORD` read from `/root/.homi-secrets/staging-db.password` on the host (never displayed), `DB_SSLMODE=disable`, `REDIS_DB=5`, `REDIS_CACHE_DB=6`, `REDIS_PREFIX=homi-staging-`, `BROADCAST_CONNECTION=log`, `MEDIA_PUBLIC_URL=https://cdn.staging.homi.uz`, `TELEGRAM_WEBHOOK_URL=https://hook.staging.homi.uz/telegram/webhook`, generated `TELEGRAM_WEBHOOK_SECRET` / `REVERB_*` / `APP_KEY`, staging `CORS_ALLOWED_ORIGINS`; bot token and `AWS_*` empty. `migrate --force` as `www-data` → `db:show`: `homi_staging_db`, 23 tables; `about` → `staging`, debug OFF. Backend assets built (`manifest.json`).
2. **Horizon**: `horizon-homi-staging.service` (production unit with the staging path) → `active`, `horizon:status` → `Horizon is running.`; Redis DB 5 holds its keys, DB 3 (production) unchanged at 8 keys.
3. **Next.js**: `frontend/*/.env.local` with the staging public URLs (`NEXT_PUBLIC_APP_ENV=staging`), `pnpm install --frozen-lockfile` (store reused, 1.7 s), `pnpm -r build` → three `BUILD_ID`s, `.next` → `www-data`; units `homi-staging-next-{landing,app,arm}.service` (`next start -H 127.0.0.1 -p 320x`) → `active`, `ss -ltn` shows `127.0.0.1:3200–3202`, loopback `curl` → 200 ×3.
4. **nginx**: `sites-available/homi/{staging,app.staging,arm.staging,api.staging,hook.staging}.homi.conf` (copies in `infra/staging/nginx/`) derived from the production files by `sed` (names, ports, paths, upstream and unit names, log names `staging-*`); `X-Robots-Tag: noindex, nofollow` added to all five; the `www` blocks dropped (no `www.staging` DNS). Two-phase as before: port-80 bootstrap → `certbot certonly --webroot` for five lineages (all `notAfter` 2027-02-06) → TLS servers; `nginx -t` OK both times. `svn add` done for the whole `sites-available/homi` (10 files `A`), still uncommitted (credentials).

Assumption mismatch:
- **AM-41** — the staging backend script set `umask 027` for the `.env` and never reset it, so `npm ci`, the asset build and the Wayfinder output were created without world-read bits; `https://api.staging.homi.uz/` answered **500** (`Vite manifest not found` — the file existed but `www-data` could not read `public/build`). Found by the external check, fixed with `chmod -R o+rX public/build resources/js node_modules`; afterwards `find -not -perm -o=r` lists only `.env` (intentional) and `www-data`'s own compiled views, same as production. The production tree had been unaffected because its `.env` step ran in a separate shell.

Rollback (staging only): `systemctl disable --now horizon-homi-staging homi-staging-next-{landing,app,arm}`, remove the five `*.staging.homi.conf` symlinks, `nginx -t`, reload; `/var/www/staging.homi.uz` may stay.

## 3c. Done 2026-11-09 — deploy script `homi-deploy`

Approved as the next step («Дальше по очереди — deploy-скрипт по описанной последовательности»). `infra/production/bin/homi-deploy` (bash) implements the runbook sequence for both environments. How it works and its flags: `docs/infrastructure/deployment.md` "Deploy".

Design choices (this track's, not ADR material):
- **Only changed steps run.** The script runs a step only when that step's inputs changed since the last *successful* deploy (`/var/lib/homi-deploy/<env>.sha`, written only after the health checks pass), so a failed run is retried against the last good commit. `--full` runs everything.
- **Production migration gate.** On production, migrations new in the deploy need `--migrate`; staging runs them automatically.
- **One lock for the host**, because builds share the CPU with the other projects; the builds also run under `nice`.
- **`umask 022`** (AM-41).
- **`chown` of `storage/` and `bootstrap/cache/`** after the root-run steps (AM-42).
- **Health checks through nginx on 127.0.0.1** (`curl --resolve`).
- **Drift warnings** when a server copy differs from the checkout's `infra/` file.
- **No php-fpm reload.** The pool is shared with other projects, and `opcache.validate_timestamps=On` with `revalidate_freq=2` (`php-fpm8.5 -i`) picks up changed files on its own.
- **No `php artisan optimize` yet.** It would make the developer's coming `.env` edits for the bot tokens need a `config:cache`.

Installed:
- the script → `/usr/local/sbin/homi-deploy`: uploaded, `bash -n` OK (bash 5.2.15), `sha256` equal to the repository file. `shellcheck` is not installed on the host or on the developer machine, so it was not run.
- state files: `/var/lib/homi-deploy/{production,staging}.sha` set by hand to `591ceb4`. The bring-up deployed that commit, the external checks passed, and `migrate:status --pending` printed `No pending migrations` in both environments.

Checked before installing: all 18 repository copies in `infra/production/` and `infra/staging/` (nginx, systemd) match the server files (`sha256sum -c` → 18 × `OK`).

Tests on the host, 2026-11-09:

| Test | Result |
|---|---|
| `homi-deploy staging --dry-run` | plan "nothing to deploy", 14 checks `ok`, exit 0 |
| `homi-deploy staging --full` — **first repeat deploy** | composer 3 s, migrate (nothing pending), `npm ci` + build 7 s, Horizon restarted (new PID), pnpm install 6 s, `pnpm -r build` 7 s (three new `BUILD_ID`s owned by `www-data`), three units restarted, 14 checks `ok`; 32 s in total. Afterwards no file under `storage/` or `bootstrap/cache/` is owned by anyone but `www-data`, and none under `public/build` or `.next` lacks world-read. |
| Production during all staging runs | `MainPID` of `horizon-homi` and the three Next units unchanged (`117282 122057 122059 122060` before and after) — the staging `horizon:terminate` does not reach the production master |
| Rollback `homi-deploy staging --ref 591ceb4^1` (= `aa8149e`) | plan `checkout pnpm-build next-restart` (PR #7 touched only `frontend/` among the deployed trees), detached HEAD, checks `ok`, recorded `aa8149e` |
| Forward `homi-deploy staging` | back on `main` (`## main...origin/main`); the first run failed one check (AM-43), recorded nothing, printed nothing about a rollback (fixed); after the fix: forward, rollback, forward again → exit 0 each; then "nothing to deploy" |
| Lock: `flock /run/lock/homi-deploy.lock homi-deploy staging --dry-run` | `ERROR: another homi-deploy is running`, exit 1 |
| Production gate: `HOMI_DEPLOY_STATE_DIR=<temp dir with 8ddeacf> homi-deploy production --dry-run` | lists the six Phase 3 migrations, `ERROR: production runs new migrations only with --migrate`, exit 1; with `--migrate` the plan is complete, `no changes made`, exit 0 (dry runs record nothing; the temp dir was removed) |
| `homi-deploy prod`, `--ref nosuchref` | exit 2 (usage), `ERROR: unknown ref`, exit 1 |
| `homi-deploy production --dry-run` | "nothing to deploy", 14 checks `ok` |
| From outside afterwards | `https://staging.homi.uz/`, `app.`, `arm.` → 200; `api.staging…/up` → 200; `hook.staging…/` → 404; production `homi.uz`, `app.`, `arm.`, `api…/up`, `hook…/up` → 200 (HTTP/2) |

Assumption mismatches:
- **AM-42** — "root-run deploy steps leave no runtime files behind" was wrong. The survey for the script found compiled Blade views owned by `root:root` in `storage/framework/views` (three files in each environment) from artisan commands run as root at bring-up. Which command created them is unknown (`unverified`). php-fpm (`www-data`) could not have rewritten them once a view changed. `homi-deploy` now `chown`s `storage/` and `bootstrap/cache/` after composer and after the asset build. Staging is fixed by the deploys above. **Production still has the three files until its first `homi-deploy` run.** Harmless until then: a view is recompiled only when its source changes, which only a deploy does.
- **AM-43** — "a Next unit is listening once `systemctl restart` returns" was wrong (`Type=simple` units are `active` before the port is bound). The loopback-binding check ran right after the restart and saw no listener on `:3200`, while the HTTP check a moment later got 200. The check now retries for up to 60 s, like the HTTP checks. A failed check now also prints the rollback command.

## 4. Verification (from outside, 2026-11-09)

| Check | Result |
|---|---|
| `http://api.homi.uz/up`, `http://homi.uz/` | `301` → `https://…` |
| `https://api.homi.uz/up`, `https://api.homi.uz/` | `200`, HTTP/2 |
| `https://api.homi.uz/api/v1/nope` | `404` JSON envelope |
| `https://hook.homi.uz/` → `404`; `/up` → `200`; `POST /telegram/webhook` with `{}` → `403` | fail-closed stub without the secret, as designed |
| `https://www.homi.uz/` | `301` → `https://homi.uz/` |
| `https://homi.uz/`, `https://app.homi.uz/`, `https://arm.homi.uz/` | `200`, HTTP/2 |
| Headers | `strict-transport-security: max-age=31536000; includeSubDomains`, `x-content-type-options: nosniff`, `x-frame-options` (`DENY` on api/hook, `SAMEORIGIN` on the web apps), `x-robots-tag: noindex, nofollow` on arm only |
| Certificates (`openssl s_client`) | Let's Encrypt, SANs as listed above, `notAfter` 2027-02-06 |
| `159.253.19.121:3100–3102` from outside | closed (ufw) and bound to loopback |
| `systemctl is-active` for the four units; `horizon:status` | `active` ×4; `Horizon is running.` |
| `php artisan schedule:list` | no scheduled tasks → no cron yet |
| `config:show telescope` / `pulse` | `enabled true` for both in production (defaults) — see §5 |
| **Staging** `http://staging.homi.uz/`, `http://api.staging.homi.uz/up` | `301` → `https://…` |
| `https://staging.homi.uz/`, `app.staging`, `arm.staging` | `200`, HTTP/2 |
| `https://api.staging.homi.uz/up` → `200`; `/` → `200` after AM-41 (was `500`) | |
| `https://hook.staging.homi.uz/` → `404`; `/up` → `200`; `POST /telegram/webhook` → `403` | fail-closed, as production |
| Headers on all five staging hosts | HSTS + `x-robots-tag: noindex, nofollow` |
| Staging certificates | Let's Encrypt, `notAfter` 2027-02-06 |
| Production re-checked after the staging reloads | `https://homi.uz/` 200, `https://api.homi.uz/up` 200 |
| Host memory after both environments | `free -h`: 12 GB used, 19 GB available (32 GB) |

## 5. Open items (need the developer's go — do not start alone)

1. **SVN**: `cd /etc/nginx && svn commit -m "homi: production vhosts" sites-available/homi` with the owner's credentials (the files are added, not committed).
2. **Telegram production bot**: the developer writes `TELEGRAM_BOT_TOKEN` and `TELEGRAM_BOT_USERNAME` into `/var/www/homi.uz/backend/.env` (not via chat) and `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME` into `frontend/{landing,app}/.env.local` (then rebuild those two apps); registering the webhook (`setWebhook` to `https://hook.homi.uz/telegram/webhook` with the secret from `.env`) is a separate approved action — T1 of the development track decides what the handler does first.
3. ~~**MinIO**~~ done 2026-11-13 (§14, `docs/infrastructure/cdn.md`). The original plan: (ADR-0011) buckets `homi-public`, `homi-private`, `homi-tmp` (+ staging), user `homi-app`, anonymous `GetObject` on the public bucket, `cdn.homi.uz` edge-cache vhost on `31.220.104.38` (`phase-3-notes.md` §A), then `AWS_*` / `MEDIA_*_BUCKET` / disk names in `.env`, and **DNS `cdn.homi.uz` → `31.220.104.38`** (developer). Until then `MEDIA_PUBLIC_URL` points at a name that resolves to the app host and serves nothing.
4. **Staging follow-ups**: the staging bot's `TELEGRAM_BOT_TOKEN` / `TELEGRAM_BOT_USERNAME` in `/var/www/staging.homi.uz/backend/.env` (+ rebuild of landing/app) and its webhook (separate approval); ~~`homi-staging-*` buckets and `cdn.staging.homi.uz` DNS together with item 3~~ done 2026-11-13 (§14); decide whether production keeps following `main` or moves to a release tag (both checkouts are on `main` today).
5. **Deploy follow-ups** (the script itself is done, §3c):
   - ~~the first production run of `homi-deploy production`~~ done 2026-11-13 (`--full`, AM-42 fixed there, §9);
   - a trigger — GitHub Actions over SSH, or manual only — decide;
   - atomic releases (release directories plus a `current` symlink) so that `next build` and `composer install` no longer run under the live servers (`deployment.md` "Deploy" limits);
   - ~~the drift check starts reporting once `infra/` is in the checkouts~~ done 2026-11-13: it compares 10 vhosts, both Horizon units and the script, and all were the same after the apply batch (§9).
6. ~~**Telescope in production**~~ done 2026-11-13 (§15). The developer kept Telescope on during development, with basic auth, full recording and pruning to 24 h. Before real traffic, `TELESCOPE_RECORD_ALL=false`. (This item had said "records every request". In fact the filter outside `local` recorded only failures.) Pulse: enabled; its `pulse:check` worker is not running (the house runs one per project).
7. Scheduler cron for `www-data` once `schedule:list` is non-empty; `php artisan optimize` in the deploy; log rotation of `storage/logs` (daily driver, no retention set).
8. DB host follow-ups with the cluster owner: `shared_buffers` (128 MB default on 32 GB), who loads `/etc/nftables.conf` at boot, ~~PostGIS install~~ done 2026-11-13: DEC-09, PostgreSQL 18.7 with PostGIS 3.7.0 (§17).
9. ~~Backups (database dumps off-host; `storage/`)~~ done 2026-11-13 (§10). ~~Monitoring~~ done 2026-11-13 (§12). ADR amendments: ADR-0011 (Redis = DB indexes on the shared instance; `homi_db` naming), ADR-0013 (process manager = systemd, `/opt/node26`). **Done for the ADRs:** ADR-0015 records both amendments (PR #11, merged 2026-11-13). ADRs are shared files, so they never go into an infra PR (`parallel-work.md` §1).
10. **Decision: which bot gets `hook.homi.uz`.** Item 2 plans the existing HOMI production bot there. The kvadro² plan (PR #9, `18` T0.4) puts `@KvadroAppBot` on the same URL at the cut-over. One URL with one secret serves one bot.

Decision already taken on the password question: the developer accepted that the production DB password passed through chat («ничего страшного»); no rotation planned.

## 6. Developer decisions

| Date | Decision | Consequence recorded |
|---|---|---|
| 2026-11-09 | **No TLS between app and database** («ssl mode не нужен, это тормозит потом работу приложения»). `pg_hba` uses `host`, the app sets `DB_SSLMODE=disable` | Traffic between the hosts crosses the public network unencrypted; SCRAM keeps the password off the wire. Certificate pinning (`verify-ca`) was tested and works if ever wanted (needs `sslrootcert` support in `config/database.php`). |
| 2026-11-09 | `homi_db` is **production**; staging gets `homi_staging_db` on the same cluster | placeholder names `homi_staging` / `homi_production` replaced in `environments.md` |
| 2026-11-09 | Media in production on **MinIO `31.220.104.38`** per ADR-0011 (not on the app host's disk) | `cdn.homi.uz` has no vhost on the app host; DNS change pending |
| 2026-11-09 | Code delivery by **git with a read-only deploy key** (not the host's SVN, not rsync) | `/var/www/homi.uz` is a git checkout; deploy = `git pull --ff-only` |
| 2026-11-09 | Redis: **DB indexes on the shared instance** (production 3/4, staging 5/6) | closes the "Redis per environment" question of `environments.md` |
| 2026-11-09 | Process manager: **systemd** (pm2 unused on the host; its stray daemon removed) | ADR-0013's open choice settled for production |
| 2026-11-09 | Batches 3 and 4 approved together ("продолжать без паузы") | recorded here; the per-action rule still applies to new work |
| 2026-11-13 | **DEC-09: adopt PostGIS** («PostGIS ставим»). The DB host's PostgreSQL went **18.6 → 18.7** («Обновить PostgreSQL до 18.7»), which restarted the shared cluster for about 3 s, rather than staying on the older `+1` PostGIS build | §17. PostgreSQL and PostGIS are upgraded together from now on. `homi_db` gets the extension with its own go |
| 2026-11-13 | PR #9, the kvadro² audit and migration plan (~72k lines, docs only), was merged as one PR («смержи #9 и проверь PostGIS»). The development track writes the development plan («план разработки будет писать коллега») | §16. `docs/migration/` and `HANDOFF.md` §4 belong to the development track |
| 2026-11-13 | **Telescope on the servers while HOMI is in development** («пока идет разработка включать на проде Telescope»). Access: **basic auth in nginx**. Recording: **everything except `/up`**. Retention: **24 h**. **Horizon** is behind the same auth. PR #21 merged and applied on request («смержи #21 и примени 1–6») without the second developer's review | §15. PR #21 changed development-track files (`backend/app`, `config/telescope.php`, tests) at the developer's request. `TELESCOPE_RECORD_ALL=false` before real traffic |
| 2026-11-13 | Monitoring: **alerts to the elmarket ops chat** (bot @nimaqattabot), not a new HOMI chat. **External + internal checks**, built on the existing stacks | §12; the MinIO host's Alertmanager got a `homi` receiver with that bot and chat |
| 2026-11-13 | MinIO + CDN: packages 1–6 approved together («1-6»); **no quotas** on the media buckets; **versioning** on public and private with noncurrent versions kept **30 days** | §14; the disk is the limit, so `HomiMinioDiskLow` / `HomiMinioDiskCritical` were added |
| 2026-11-13 | **Backup encryption is not needed** («шифрование бэкапов не нужно!»), with no condition attached (it supersedes «пока без шифрования» from the same day) | `docs/infrastructure/backup-recovery.md` updated; the follow-up was removed from "Resume here" |
| 2026-11-13 | Backups per the plan in §10 («да, запускай»), not encrypted («пока без шифрования») | `docs/infrastructure/backup-recovery.md` |
| 2026-11-13 | PRs #10 and #11 merged without the second developer's review («смёржи #10 и #11») | `parallel-work.md` §2 asks for the other developer's review; the second developer can still comment after the merge |

## 7. Not verified

- A deploy that carries real changes:
  - Staging has only redeployed `591ceb4` (`--full`) and rolled back to `aa8149e` and forward again, with no backend or migration changes in that diff. The composer and migration steps ran but had nothing to do.
  - Production has had one real run, `--full` on 2026-11-13. Every step ran (composer, migrate, backend assets, Horizon restart, `pnpm -r build`, Next restarts), but the diff had no backend or migration changes (§9).
  - Behaviour under live traffic while `next build` runs is unobserved.
- `certbot renew --dry-run` for the new lineages.
- Behaviour after a reboot of either host (units are `enabled`; nginx config is on disk; what loads nftables on the DB host is unknown).
- `/etc/nftables.conf` was syntax-checked but not reloaded.
- Real traffic: no load test, no Horizon jobs processed yet (queues are empty), no media upload through the API on this host — production and staging alike.
- Staging was brought up by the same sequence, not by a script; differences between the two trees are only what §3b lists (`diff -r` of the two checkouts not run).
- `homi-deploy`: not linted (no `shellcheck`). Untested paths:
  - a failure in the middle of a backend step;
  - a Horizon master that takes longer than 360 s to finish its jobs (120 s until 2026-11-12, §8);
  - an `npm ci` triggered by a real lockfile change.

## 8. 2026-11-12 — Redis check, PR #9 review, repository fixes

**Redis on the app host** (developer approved this read-only check; `ssh root@159.253.19.121` with `redis-cli CONFIG GET …` and `INFO memory|stats|persistence|server|keyspace`):
- The server runs Redis 8.10.3 from `/etc/redis/redis.conf`, up 11 days. Among the memory and persistence keys, that file sets only `appendonly no`.
- Memory and eviction:
  - `maxmemory 0` and `maxmemory-policy noeviction` (the default), with `evicted_keys 0`;
  - `used_memory_human 4.63M` on a host with 32 GB.
- Persistence: AOF is off. RDB snapshots run with `save "3600 1 300 100 60 10000"`, and `rdb_last_bgsave_status` is `ok`.
- Keyspace: DB 0–2 belong to other projects (807, 13 and 2 keys). HOMI has DB 3 with 8 keys, DB 5 with 8 and DB 6 with 1. DB 4 is empty.
- What follows from this:
  - Redis never evicts, so eviction cannot drop queue keys.
  - Memory growth has no limit. A memory alert belongs to the monitoring task.
  - A crash loses the jobs queued since the last snapshot. HOMI jobs must be re-dispatchable from PostgreSQL.
- HOMI never runs `CONFIG SET` on this instance (`maxmemory`, policy, `appendonly`, `requirepass`): every setting there applies to every project on the host.

**PR #9 review** (development track's kvadro² plan):
- The review is posted as a comment on PR #9 and covers only the production parts: `17`, `18`, `11b` §3 and §7, the 33 `KV-INF-*` tasks, and the shared-file edits.
- It has seven must-fix items: the deploy steps, a Horizon pause that is lost on restart, pgBackRest on the shared cluster, Redis hardening, the staging reset, truncating production tables, and the `cdn.*` vhost location.
- It also re-scopes KV-INF-023 on top of `homi-deploy`.
- Open decision for the developer: which bot is registered on `hook.homi.uz`. The options are the HOMI production bot (§5 item 2) or `@KvadroAppBot` at the kvadro² cut-over (PR #9, `18` T0.4). One URL with one secret serves one bot.

**Repository fixes** (branch `chore/infra-review-fixes`). Servers are unchanged; the steps to apply them are below.
- **`hook[.staging].homi.conf`.** `location ~ \.php$` became `location = /index.php { internal; … }`. Before, a direct `GET /index.php` reached Laravel's `/` route on the webhook host.
- **Static locations in both environments** (`/_next/static/` for landing, app and arm; the asset regex for api).
  - Their own `add_header Cache-Control` dropped the server-level security headers: nginx does not inherit `add_header` into a location that sets one.
  - The headers are now repeated there.
  - The duplicate `expires 1y` is gone; it produced a second `Cache-Control` header.
- **`horizon-homi[-staging].service`.** `TimeoutStopSec` went from 60 to 330. The `media` supervisor's `timeout` is 300 s, so the `systemctl restart` after an `.env` edit used to SIGKILL running jobs at 60 s.
- **`homi-deploy`.** It now waits up to 360 s instead of 120 s for the new Horizon master, because `horizon:terminate` lets running jobs finish first.
- **`environments.md`.** The Redis row records the decision and the facts above.

Verification:
- **Test harness.** Local Homebrew nginx 1.31.8 ran copies of the vhosts with a throw-away certificate on `127.0.0.1:18443` and no PHP upstream, so a 502 means "reached PHP".
- **`nginx -t` on all 10 vhost copies:** ok.
- **hook, before:** `GET /index.php` → 502.
- **hook, after:**
  - `GET /index.php` → 404, on staging too;
  - `/up` and `/telegram/webhook` (GET and POST) → 502, so they still reach PHP;
  - `/` and `/foo.php` → 404.
- **app `/_next/static/t.js`, before:** two `Cache-Control` headers and no security headers.
- **app `/_next/static/t.js`, after:** one `Cache-Control` plus `nosniff`, `X-Frame-Options`, `Referrer-Policy` and HSTS.
- **api and `arm.staging` static files:** HSTS and `nosniff` present, plus `X-Robots-Tag` on staging.
- **`homi-deploy`:** `bash -n` ok. It is still not linted (no `shellcheck`), and the 360 s path is untested.
- **Stray requests to live hosts.** A typo in one probe (the port was missing from the URL) sent three GET requests to the live hosts: `api.homi.uz/t.css`, `api.staging.homi.uz/t.css` and `arm.staging.homi.uz/_next/static/t.js`. All three returned 404 and changed nothing.

To apply, after the merge. This is one batch and needs the developer's go:
1. Run `homi-deploy staging`, then `homi-deploy production --full`. The checkout brings in the new `infra/`, and the drift check then reports all 10 vhosts, both Horizon units and the script as different from the installed copies.
2. For each environment, install the vhosts:
   - back up `/etc/nginx/sites-available/homi/*.conf` (`*.bak-<date>-homi`);
   - copy the reviewed vhosts;
   - `nginx -t`, then `systemctl reload nginx`.
3. Copy the two Horizon units, then run `systemctl daemon-reload`. No restart is needed: systemd reads `TimeoutStopSec` at the next stop.
4. Install the script: `install -m 0755 /var/www/homi.uz/infra/production/bin/homi-deploy /usr/local/sbin/homi-deploy`.
5. Check from outside:
   - `https://hook.homi.uz/index.php` → 404, and `/up` → 200, on both hosts;
   - `curl -sI` of one `/_next/static/` file on `app.homi.uz` shows HSTS and `nosniff`;
   - `homi-deploy <env> --dry-run` shows no drift warnings.
6. Rollback: restore the `*.bak-*-homi` copies, `nginx -t`, reload; restore the old units, `daemon-reload`.

## 9. Done 2026-11-13 — apply batch (§8)

The developer approved this batch («да, запускай пакет»). All commands ran over `ssh root@159.253.19.121`.

1. **Pre-checks.**
   - Both environments were at `591ceb4` (`/var/lib/homi-deploy/*.sha`, `git log -1`).
   - The `telegram`, `media`, `ingest` and `default` queues were empty in Redis DB 3 and DB 5.
   - `nginx -t` passed.
   - The 10 vhosts, both Horizon units and `/usr/local/sbin/homi-deploy` matched their reviewed copies at `bb844ca` (sha256 compared), so nothing had been edited by hand.
   - Range `591ceb4..e654925`: no file under `backend/` or `frontend/`, and no migration.
2. **`homi-deploy staging`.**
   - Plan: `checkout → health checks`. Result: 14 checks `ok`, deployed `e654925` in 3 s.
   - Drift warnings for the 5 staging vhosts, `horizon-homi-staging.service` and the script, as expected.
3. **`homi-deploy production --full`.**
   - Plan: `checkout composer migrate backend-assets horizon-restart pnpm-build next-restart`. Result: 14 checks `ok`, deployed `e654925` in 31 s.
   - Horizon restarted at 04:43:31 UTC.
   - `migrate:status` shows 13 migrations, all ran. AM-42 is fixed: `find storage bootstrap/cache -user root` finds 0 files.
   - Drift warnings for the 5 production vhosts, `horizon-homi.service` and the script, as expected.
4. **Vhosts, staging first, then production.**
   - The old files were copied to `/root/.homi-backups/20261113/nginx/*.bak-20261113-homi` (10 files). They are kept outside `/etc/nginx`, so the SVN working copy stays clean.
   - The new files were installed with `install -m 0644 -o root -g root` from each checkout's `infra/<env>/nginx/`.
   - `nginx -t` passed, then `systemctl reload nginx`, once per environment.
   - Checked from outside after each reload:
     - `hook[.staging]/index.php` → 404, `/up` → 200, `/` → 404;
     - an unsigned `POST /telegram/webhook` → 403;
     - `api /up` → 200;
     - landing, app and arm → 200, and `www` → 301.
     - On a real `/_next/static/chunks/*.js` (landing, app, arm, both environments): one `Cache-Control` plus `nosniff` and HSTS, and `X-Robots-Tag` on `arm` and on staging.
     - api `/build/assets/*.css`: `nosniff` and HSTS.
5. **Units.**
   - The old units were copied to `/root/.homi-backups/20261113/systemd/`.
   - The new units were installed, then `systemctl daemon-reload` ran.
   - `TimeoutStopUSec=5min 30s` on both. The MainPIDs did not change, so nothing restarted.
   - `systemd-analyze verify` printed one warning, about another project's `memcached.service`.
6. **Script.**
   - The old copy went to `/root/.homi-backups/20261113/bin/`.
   - Installed with `install -m 0755 …/infra/production/bin/homi-deploy /usr/local/sbin/homi-deploy`; `bash -n` passes.
7. **Final check.** `homi-deploy staging --dry-run` and `homi-deploy production --dry-run` each give exit 0, 14 checks `ok`, 0 `WARNING`, "nothing to deploy — e654925 is live". `svn status sites-available/homi` still lists only the HOMI files as `A` (§5 item 1).

Rollback, if ever needed:
- Copy `/root/.homi-backups/20261113/nginx/<file>.bak-20261113-homi` back to `/etc/nginx/sites-available/homi/<file>`, run `nginx -t`, then reload.
- Do the same for the units, followed by `systemctl daemon-reload`, and for the script.
- Code: `homi-deploy <env> --ref 591ceb4`. The range has no backend changes, so only the checkout moves.

## 10. Done 2026-11-13 — backups

The developer approved the plan («да, запускай») and chose no encryption for now («пока без шифрования»). The runbook is `docs/infrastructure/backup-recovery.md`.

1. **Survey** (read-only):
   - App host: `pg_dump` 18.6 in `/usr/lib/postgresql/18/bin`, plus `mcli`, `zstd`, `gpg`, `flock` and `python3`, so no new package was needed. The clock is UTC. 188 GB are free.
   - Sizes: `homi_db` 840 KB and `homi_staging_db` 0.97 MB (`artisan db:show`); `storage/app` is 24 K per environment.
   - MinIO host: alias `s3hc`, 227 GB free. The house pattern comes from `appuz-db-backups` and `elmarket-pgbackrest`: versioning, an ILM rule that expires noncurrent versions after 14 days, and one user with a per-bucket policy.
2. **MinIO** (`31.220.104.38`):
   - `mcli mb --with-versioning s3hc/homi-backups`.
   - ILM rule 1 expires current objects after 14 days and noncurrent versions after 7. Rule 2 removes expired delete markers.
   - Policy `homi-backups-append` (`/root/homi-backups-append.json` on that host): `GetBucketLocation`, `ListBucket` and `ListBucketMultipartUploads` on the bucket; `PutObject`, `AbortMultipartUpload`, `GetObject` and `ListMultipartUploadParts` on its objects. It has no `DeleteObject`.
   - User `homi-backup`, enabled, with that policy.
   - The secret was generated on the app host (`openssl rand -hex 24` into `/root/.homi-secrets/backup-s3.secret`, 0600) and piped from ssh to ssh. It never appeared in output.
3. **Access test** from the app host. The alias comes from `MC_HOST_homibk` in the environment, so nothing is written to `~/.mcli`.
   - `ls` works.
   - A put and get of `_probe/20261113T052443Z.txt` (25 bytes) works. The object stays until ILM removes it.
   - `rm` gets `Access Denied`, and so does `ls` of `appuz-db-backups`.
4. **Install** from the branch `chore/infra-backups`:
   - `/usr/local/sbin/homi-backup` (0755);
   - `/etc/systemd/system/homi-backup.{service,timer}` (0644);
   - then `systemctl daemon-reload`. `systemd-analyze verify` had no remarks on these units; its only warning was about another project's `memcached.service`.
5. **Runs.**
   - `homi-backup staging`: exit 0 in 5 s. Dump 68 K with 23 tables of data; storage 4 K.
   - `systemctl start homi-backup.service`: `Result=success`.
     - production: dump 64 K (62 669 bytes), 23 tables;
     - staging: dump 66 795 bytes;
     - both environments uploaded, and `*.last-success` was written.
   - MinIO side (`mcli ls --recursive`, `mcli du`): 10 objects, 193 KiB.
6. **Round trip.** The latest production prefix was downloaded to a temp directory. `sha256sum -c SHA256SUMS` passed for both files, and `pg_restore --list` lists the 23 tables (`migrations`, `users`, `media_files`, `telegram_updates` and the rest). The storage archive is readable with `zstd -dc | tar -t`.
7. **Timer.** `systemctl enable --now homi-backup.timer`: enabled and active, first run Fri 2026-11-13 21:31:56 UTC.
8. **`homi-deploy` drift check** (repository): it now also compares `infra/<env>/systemd/*.timer` and `/usr/local/sbin/homi-backup`. The installed `homi-deploy` is still the `e654925` version and gets replaced from the checkout after the merge.
9. **After the merge of PR #13** (`05a7354`, the developer's go):
   - `homi-deploy staging` and then `homi-deploy production`: plan `checkout → health checks`, 14 `ok` each, 3 s each. The only drift warning was `/usr/local/sbin/homi-deploy`.
   - The old script was copied to `/root/.homi-backups/20261113/bin/homi-deploy.bak-20261113b-homi`, and the new one was installed from `/var/www/homi.uz/infra/production/bin/homi-deploy` (`bash -n` ok).
   - Both dry runs: exit 0, 14 `ok`, 0 `WARNING`, "nothing to deploy — 05a7354 is live".
   - `cmp` against the checkout shows `homi-backup` and its service and timer are the same.
   - The timer is unchanged: next run Fri 2026-11-13 21:31:56 UTC.

Not verified:
- ~~A restore into a database~~: done on 2026-11-13 (§11);
- a run that fails on purpose (the per-environment subshell and the exit code are reasoned from the script, not tested);
- ILM expiry in practice (first due 2026-11-27).

Rollback:
- `systemctl disable --now homi-backup.timer`, then remove the three installed files and run `systemctl daemon-reload`.
- On MinIO, the bucket and user can only be removed with the developer's go, because removing them deletes backups.

## 11. Done 2026-11-13 — restore drill (production backup)

Approved by the developer («давай, сделай тестовое восстановление бэкапа»). The procedure is in `docs/infrastructure/backup-recovery.md` "Restore" step 2. The live databases were only read.

1. **Access path to the DB host.**
   - From the developer machine, `ssh root@5.45.127.98` timed out, and `nc -z` failed on 22 and 5432. That machine's current IP is not in the DB host's whitelist; whether it ever was is `unverified`.
   - `ssh -J` through the app host failed with `administratively prohibited`: the app host's sshd forbids forwarding.
   - The app host's root key is authorised on the DB host, and its host key is in `known_hosts` (`StrictHostKeyChecking=yes` passed). So every DB-host command ran as `ssh app 'ssh root@5.45.127.98 …'`.
2. **Pre-check** on the DB host: PostgreSQL 18.6 with `pg_restore` 18; databases `homi_db`, `homi_staging_db`, `kc_db` and the system ones, so `homi_restore_drill` was free; 208 GB free; `homi_db` at 9 342 kB with no sessions.
3. **Source: the MinIO copy**, not the local one.
   - On the app host, `mcli cp --recursive` fetched `s3://homi-backups/production/20261113T053043Z/`, and `sha256sum -c SHA256SUMS` passed for both files.
   - `scp` copied the dump (62 669 bytes) to the DB host, where its sha256 `889790b9…0661` matched `SHA256SUMS`.
4. **Restore.**
   - `postgres` got a private copy in `/tmp/homi-restore-drill` (0700 postgres).
   - `createdb homi_restore_drill`, then `pg_restore --no-owner --no-acl --exit-on-error`: exit 0 in 0.19 s.
5. **Comparison with live `homi_db`** (exact `count(*)` per `public` table through `query_to_xml`):
   - 23 tables on both sides, no table with a different row count, 74 rows in total on both;
   - 62 indexes, 155 constraints and 13 sequences on both;
   - the same `md5(string_agg(migration …))`, `2212027a…8122`.
   - The data is tiny (empty queues and almost no users). The drill proves the procedure and the archive, not the timing for a real data volume.
6. **Clean-up.**
   - `dropdb homi_restore_drill`; the database list is back to `homi_db homi_staging_db kc_db postgres template0 template1`.
   - `rm -rf /tmp/homi-restore-drill /root/restore-drill` on the DB host and `/root/restore-drill` on the app host. `ls` confirms all three are gone.

Not done: a staging drill (same format; not needed for this proof), and a restore of `storage/app` (its archive was tested with `zstd -dc | tar -t` in §10).

## 12. Done 2026-11-13 — monitoring

The developer said «давай, настрой мониторинг» and chose two things: alerts **to the elmarket ops chat**, and **external plus internal** checks. The runbook is `docs/infrastructure/monitoring.md`, and the reviewed copies are in `infra/production/monitoring/`.

1. **Survey** (read-only). HOMI had no monitoring.
   - The app host runs the **elmarket-prod** stack:
     - Prometheus 3.14 on `127.0.0.1:9090` with `--web.enable-lifecycle`;
     - Alertmanager 0.34 on `127.0.0.1:9093`, routing by severity to three receivers. All three use one chat and `bot_token_file`, bot @nimaqattabot (from `getMe`; only the username was printed);
     - Grafana;
     - node_exporter 1.12 on `*:9100`, which ufw closes to the outside. Its textfile collector is in `/var/lib/prometheus/node-exporter`, from elmarket's drop-in `textfile.conf`.
     - A `blackbox_exporter` 0.25 binary exists there but does not run.
   - The MinIO host runs the **mars** stack:
     - Prometheus 2.42 under `/prom`;
     - Alertmanager 0.25 under `/am`, with one inline-token receiver for another chat (`chat_id` hashes compared, not printed) and a Watchdog route;
     - node exporter;
     - ufw allows only 22, 80, 443 and 3690.
     - `prometheus-blackbox-exporter` 0.23 was available but not installed.
   - The app host's `ServiceDown` rule waits `for: 3m`, so a node_exporter restart does not fire it.
2. **App host.** Backups of every changed file are in `/root/.homi-backups/20261113/`.
   - **`homi-backup`** now writes `homi_backup.prom` (`homi_backup_last_success_timestamp_seconds{env}`) after every run. The old copy was backed up and the new one installed. A run through `systemctl start homi-backup.service` gave `Result=success`; the metric is exported, with `node_textfile_scrape_error 0`.
   - **node_exporter drop-in `textfile.conf`.** Two comment lines plus `--collector.systemd --collector.systemd.unit-include=(…HOMI units…)[.]service`, inserted with a textual edit; nothing else changed (diff checked).
     - `systemd-analyze verify` had no remarks.
     - `daemon-reload`, then a restart, then active.
     - The 9 HOMI units are exported, and `node_scrape_collector_success` is 1 for both `systemd` and `textfile`.
   - **`/etc/prometheus/rules/homi.yml`**, 6 rules.
     - `promtool check rules` and `promtool check config` passed, then `systemctl reload prometheus`.
     - `reloadConfigSuccess: true`; all 6 rules `ok` and `inactive`.
     - Prometheus sees 8 active HOMI units (the oneshot `homi-backup` is inactive between runs) and a backup age of about 330 s.
3. **MinIO host.** Backups are in `/root/.homi-backups/20261113/`.
   - **Blackbox exporter.** `apt-get install --no-install-recommends prometheus-blackbox-exporter` installed one package, 0.23.0.
     - `ARGS` gained `--web.listen-address=127.0.0.1:9115`, and the `homi_https` module was appended to `/etc/prometheus/blackbox.yml`.
     - `--config.check` ok, restart, active, listening on `127.0.0.1:9115` only.
     - Manual probes of `homi.uz/`, `hook.homi.uz/up` and `api.staging.homi.uz/up`: 200, `probe_success 1`, 86 days left on the certificates.
   - **Prometheus.** The `homi-blackbox` job (10 targets, labels `project=homi`, `env`) was appended to `prometheus.yml`, and `rules/homi.rules.yml` (5 rules) installed.
     - `promtool check config` passed (4 rule files), then reload; `reloadConfigSuccess: true`.
     - After one minute, all 10 targets are `up`, there are 10 `probe_success` series and all are 1. The earliest certificate expiry is 85.6 days away.
     - All 5 rules `ok` and `inactive`.
   - **Alertmanager.** Added a first child route `project = "homi"` → receiver `homi`, plus the receiver itself. The token and `chat_id` were read on the app host, piped from ssh to ssh into a script on the MinIO host, and checked for shape there. They were never printed, and the script was deleted afterwards.
     - The file stays `0640 root:prometheus`. `amtool check-config`: SUCCESS, 2 receivers.
     - `amtool config routes test`: `project=homi` goes to `homi`; another critical alert and `Watchdog` still go to `telegram`.
     - `systemctl reload prometheus-alertmanager`: `alertmanager_config_last_reload_successful 1`, and the API lists the receivers `telegram` and `homi`.
4. **Not verified:**
   - ~~Telegram delivery end to end~~: tested on 2026-11-13 with the developer's go (item 6).
   - **A real rule actually firing**: every rule is `inactive` because everything is healthy.
   - **Coverage gaps**: Redis memory, Laravel errors and queue depth are not covered (runbook "Not covered yet").
5. **Rollback.** Restore the backups in `/root/.homi-backups/20261113/` on each host, then validate and reload (runbook "Rollback"). Removing the blackbox package needs the developer's go.
6. **Delivery test** (the developer's go: «да, отправь тестовые алерты»). One `HomiMonitoringTest` alert went to each Alertmanager through `amtool alert add`, with `severity=warning`, `project=homi`, a "TEST … Please ignore" summary and `--end` = now + 90 s.
   - The routing test on the MinIO host sent it to `homi`. On the app host it took the `warning` severity route.
   - `alertmanager_notifications_total{integration="telegram"}`, firing and resolved: app host 632 → 633 → 634, MinIO host 57 → 58 → 59, rising by exactly 2 each.
   - `alertmanager_notifications_failed_total` stayed 0 on both, and `amtool alert query` afterwards shows no test alert left.
   - The message in the chat itself was not seen by the agent. The developer can confirm it.

## 13. Done 2026-11-13 — Redis, queue, Horizon and Laravel-error monitoring

The developer asked for this («Добавить мониторинг памяти Redis, ошибок Laravel и очередей») and decided the same day that backup encryption is not needed (§6). The runbook is `docs/infrastructure/monitoring.md` ("Alerts", "How homi-metrics measures"). No new package was installed: only `redis-cli`, `gawk`, `tail` and the textfile collector from §12 are used.

1. **Survey** (read-only; `.env` values were not read, because the guard hook blocked a first attempt that would have printed them):
   - `artisan tinker` (production) printed the config:
     - `app.timezone` = UTC; queue connection `redis` on the `default` Redis connection (DB 3); Redis prefix `homi-production-`; Horizon prefix `homi_horizon:`; failed driver `database-uuids`;
     - Horizon queues `default`, `notifications`, `telegram`, `media`, `ingest`; `failed_jobs` = 0.
   - `horizon:status` was "running" in both environments.
   - The key names in DB 3–6 match: `homi_horizon:*` in DB 3 and DB 5, cache keys `homi-<env>-homi-cache-*` in DB 4 and DB 6, and no queue keys, because every queue is empty.
   - Horizon's source (`RedisJobRepository`, `RedisMasterSupervisorRepository`, `StatusCommand`) gives the keys `failed_jobs` and `masters` and the 14 s master window.
   - The staging log `laravel-2026-11-08.log` shows the line format, with 12 old `staging.ERROR: Vite manifest not found` entries. Production has no log file yet.
2. **`homi-metrics`** (`infra/production/bin/homi-metrics` → `/usr/local/sbin/homi-metrics`):
   - It writes `homi.prom` atomically and keeps a value only if it is numeric, because one bad line would make node_exporter drop the whole file.
   - A manual run took 0.21 s, exit 0, and produced 26 samples: Redis up, 4 853 744 bytes, maxmemory 0, 0 evictions, RDB ok; DB keys 8/1/8/1; every queue 0; failed 0/0; Horizon running 1/1; log errors 0/0.
   - node_exporter exports 48 `homi_` series (including backups and the delayed/reserved states), with `node_textfile_scrape_error 0`.
   - The log-error `awk` was tested locally on a synthetic log. It counted 3 of 3 expected entries (ERROR, CRITICAL, ERROR with JSON), and skipped the 20-minute-old ERROR, the INFO, the WARNING and the stack-trace line.
3. **Timer.**
   - `homi-metrics.{service,timer}` installed; `systemd-analyze verify` had no remarks; `daemon-reload`; `enable --now`.
   - It runs every minute (last 09:21:01, next 09:22:00 UTC), and the file stays under 60 s old.
   - The journal shows nothing beyond start and finish.
4. **Rules.** `homi.yml` gained the group `homi-runtime` with 12 rules (the file now holds 18). The old file was kept as `/root/.homi-backups/20261113/homi.yml.bak-20261113b-homi`.
   - `promtool check rules` and `check config` passed, then `systemctl reload prometheus`, with `reloadConfigSuccess: true`.
   - Both groups are `ok`, and nothing is pending or firing.
   - Prometheus queries return `homi_redis_up` 1, `homi_horizon_running` 1/1, log errors 0/0 and a queue sum of 0.
5. **`homi-deploy`** (repository): the drift check also compares `homi-metrics`. Its timer and service are covered by the existing `*.service` / `*.timer` globs.
6. **Not verified:**
   - an alert from these rules actually firing (everything is healthy);
   - a paused Horizon, a real backlog or real failed jobs (none could be produced without touching the environments);
   - the thresholds: 2 / 8 GiB for Redis and 100 / 1000 ready jobs are starting values.
7. **Rollback:**
   - `systemctl disable --now homi-metrics.timer`, then remove the three installed files, `homi.prom` and the `homi-runtime` group (or restore `homi.yml.bak-20261113b-homi`);
   - `promtool check config`, then reload.
8. **After the merge of PR #17** (`fc6e4b6`, the developer's go):
   - `homi-deploy staging` and then `homi-deploy production`: a checkout only, 3 s each. The only drift warning was the outdated installed `homi-deploy`.
   - The old script was copied to `/root/.homi-backups/20261113/bin/homi-deploy.bak-20261113c-homi`, and the new one was installed from the production checkout (`bash -n` ok; it now checks `homi-metrics`).
   - Both dry runs: exit 0, 14 `ok`, 0 `WARNING`, "nothing to deploy — fc6e4b6 is live".
   - `homi.prom` was 58 s old, and all 18 HOMI rules were inactive.

## 14. Done 2026-11-13 — media on MinIO and the CDN (staging and production)

The developer chose this item («MinIO + cdn»), then approved packages 1–6 together («1-6»), with no quotas and versioning for 30 days (§6). The runbook is `docs/infrastructure/cdn.md`; the reviewed copies are in `infra/{production,staging}/minio-host/`.

1. **Survey** (read-only).
   - **MinIO host:**
     - versions: MinIO `RELEASE.2025-09-07`, `mcli` `2025-08-13`, nginx 1.31.2, certbot 2.1.0;
     - 227 GB free on `/`, 41 % used;
     - before this change there were six buckets, including `homi-backups`, with one user per bucket;
     - global CORS `cors_allow_origin=*`.
   - **MinIO host nginx:**
     - `/etc/nginx` is an SVN working copy of `file:///var/repository/server.uz` (last revision r74);
     - snippets `proxy-buffers-minio.conf` and `security-headers.conf` are there, the `s3_cache` zone is in `nginx.conf`, the ACME webroot is `/var/www/certbot`;
     - per-vhost logs are rotated by `/etc/logrotate.d/nginx-vhosts.conf` (`/var/log/nginx/*/*.log`);
     - the host's `HostDiskSpaceLow` / `Critical` rules exist but route to another chat.
   - **App host:**
     - all 11 media and S3 keys exist in both `.env` files (names only, `grep -o`);
     - `artisan tinker` showed the disks `public` / `local` / `tmp` and `media_files` = 0 in both databases;
     - there is no config cache (`bootstrap/cache` holds only `packages.php` and `services.php`);
     - `https://s3.hc.uz/` answers 403 from the app host, so it is reachable.
   - **DNS:** `cdn.homi.uz` and `cdn.staging.homi.uz` already resolved to `31.220.104.38` at the authoritative name server (TTL 3600). The developer had switched them, so plan step 3 was already done.
   - **Repository:**
     - `league/flysystem-aws-s3-v3` is installed and the `s3_*` disks are configured;
     - the three Next apps already allow both CDN hosts in `images.remotePatterns`;
     - no application change was needed.
2. **MinIO** (package 1).
   - **Buckets:**
     - `mcli mb --with-versioning` for `homi-public`, `homi-private`, `homi-staging-public` and `homi-staging-private`;
     - `mcli mb` for `homi-tmp` and `homi-staging-tmp`.
   - **ILM:**
     - the four versioned buckets got `--noncurrent-expire-days 30` and `--expire-delete-marker`;
     - the two tmp buckets got `--expire-days 1`.
   - **Policies:**
     - `homi-app-rw` and `homi-staging-app-rw` were created from the repository files; the sha256 of the copies on the host matched;
     - `mcli anonymous set-json` gives `GetObject` on the two public buckets.
   - **Users:**
     - the secrets were generated on the app host with `openssl rand -hex 24` into `/root/.homi-secrets/s3-app-{production,staging}.secret` (0600);
     - they were piped from ssh to ssh into `mcli admin user add`, checked for length there and never printed;
     - the policies were attached.
   - `_probe/ok.txt` was put in both public buckets.
   - **Access matrix** from the app host (alias through `MC_HOST_*`, nothing written to `~/.mcli`):
     - each user could put, cat and ls in its three buckets, and rm in tmp;
     - the other environment's buckets, `homi-backups`, `telegram-media` and `mb` were refused (`Access Denied` / `Insufficient permissions`, exit 1).
   - **Anonymous access** through `s3.hc.uz`:
     - the probe answered 200;
     - listing the public bucket gave 403, and a missing key in it gave 404 (AM-47);
     - keys in the private and tmp buckets gave 403.
   - The test objects were removed with `mcli rm --versions --force`. The buckets then held only the two probes.
3. **CDN vhosts** (packages 2 and 4) on the MinIO host.
   - **Files:** `sites-available/homi/cdn{,.staging}.homi.conf`, flat symlinks in `sites-enabled/`, and the log directory `/var/log/nginx/homi/`.
   - **Install sequence:**
     - a port-80 bootstrap first, then `nginx -t` and reload;
     - `certbot certonly --webroot -w /var/www/certbot` for both names (ECDSA, `notAfter` 2027-02-11, webroot renewal);
     - then the reviewed files (sha256 equal to the repository), `nginx -t` and reload.
   - **From outside**, both hosts (staging also sends `X-Robots-Tag: noindex, nofollow` everywhere):
     - HTTP/2, `31.220.104.38`;
     - the probe gives 200 with `no-store`;
     - a test object under `originals/` gave 200 `immutable`, `X-Cache-Status` MISS, then HIT, and HIT again with `?versionId=x&acl`;
     - a missing key, `/` and `/homi-private/x` give an nginx 404 without MinIO XML;
     - `POST` gives 404, `/minio/admin/…` gives 403, and HTTP gives a 301 to HTTPS.
   - **Cleanup:**
     - the test object was removed with all its versions, and its cache file was deleted (key `md5("https" + host + uri)`);
     - right after that, one staging request still got a 200, and the next one got a 404 (a worker still had the file open).
   - `svn add sites-available/homi` was run. The commit followed after the merge, as r76 (item 11).
4. **Application** (package 5), staging first, then production.
   - **`.env`:**
     - the 11 keys were each checked to occur exactly once, then set with `sed -i`; the secret came from the file;
     - `.env` stays `640 root:www-data`;
     - `tinker` confirmed the disks `s3_*`, the endpoint, the key name, a secret length of 48 and the buckets.
   - **Horizon:** `horizon:terminate` started a new master (staging pid 140462 → 1455310, production 1314689 → 1460497). `horizon:status` shows it running, with 3 supervisors.
   - **Smoke test.** A scratch script ran through `tinker` as `www-data`, with its state in a 0700 temp directory; signed URLs were not printed.
     - `HashedUploader` stored a public and a private original (PNG 1200×800 in random colours).
     - `GenerateImageVariantsJob` ran through Horizon's `media` queue.
     - A presigned `PUT` went to tmp.
   - **Results, both environments:**
     - the public original through the CDN gave 200 `image/png`;
     - the private `temporaryUrl` gave 200; unsigned, the same object gave 403;
     - the presigned `PUT` gave 200;
     - the variants 320, 640 and 1024 (`image/webp`, immutable) gave 200 through the CDN; 1920 was skipped, because originals are never upscaled;
     - `queue:failed` stayed empty.
   - **Smoke-test cleanup:**
     - rows and objects were deleted through the disks, as `MediaController::destroy` does;
     - then all versions on MinIO and the CDN cache entries were removed;
     - `media_files` = 0 in both databases.
   - **`homi-deploy --dry-run`, both environments:** 14 `ok`, 0 `WARNING`. The plan is "checkout → health checks", because `main` has the docs PR #18 beyond the servers' `fc6e4b6`.
5. **Monitoring** (package 6) on the MinIO host. Backups: `/root/.homi-backups/20261113/{prometheus.yml,homi.rules.yml}.bak-20261113b-homi`.
   - **Targets:** `prometheus.yml` gained `https://cdn.homi.uz/_probe/ok.txt` and `https://cdn.staging.homi.uz/_probe/ok.txt` in the `homi-blackbox` job (12 targets). They were inserted by a script that asserts one anchor each; the diff is 2 lines.
   - **Rules:**
     - `homi.rules.yml` now names the MinIO host in the descriptions for `cdn.*`;
     - it gained the group `homi-storage`: `HomiMinioDiskLow` (< 15 % free for 15 min, warning) and `HomiMinioDiskCritical` (< 5 % for 5 min, critical), with `project=homi`.
   - **Validation:**
     - `promtool check config` found 4 rule files, 7 rules in `homi.rules.yml`;
     - then `systemctl reload prometheus`, with `reloadConfigSuccess: true`.
   - **After the first scrape:**
     - both CDN probes are 1, and their certificates have 90 days left;
     - 12 targets are up, and the disk is 57.5 % free;
     - the new rules are `ok` and inactive.
6. **Assumption mismatches.**
   - **AM-46.** Planning assumed that moving the `cdn` names was independent of the other names.
     - In fact the staging names had no records of their own and resolved only through the `*.homi.uz` wildcard.
     - An explicit `cdn.staging.homi.uz` record makes `staging.homi.uz` an existing, empty node. Under RFC 4592 the wildcard then no longer applies to any name below it.
     - The result: `staging.homi.uz` answers NOERROR with no address, and `app.`, `api.`, `arm.` and `hook.staging.homi.uz` answer NXDOMAIN (authoritative, serial 2026111302).
     - Production is unaffected: `cdn.homi.uz` sits directly below `homi.uz`.
   - **AM-47.** `phase-3-notes.md` §A says that MinIO answers 403 for a missing key when the anonymous policy is `GetObject` only.
     - On 2026-11-13 it answered **404** for `homi-public/_test/missing.txt`, and 403 only where no anonymous policy applies (private, tmp, listing).
     - The CDN vhost maps both to 404, so nothing depends on it.
7. **Staging DNS incident (AM-46).**
   - The first failed external probe was at about 13:18 UTC; the earlier DNS change was hidden by the one-hour record TTL.
   - `HomiStagingEndpointDown` started firing at 13:28:46–13:30:31 UTC for the five staging URLs and went to the elmarket chat. `cdn.staging.homi.uz` stays up.
   - From the app host, `homi-deploy` still sees staging as 200: its health checks do not go through public DNS.
   - **The fix.** The developer added explicit A records → `159.253.19.121`. There is no `*.staging` wildcard, so `x.staging.homi.uz` is still NXDOMAIN.
     - First for `app.`, `api.`, `arm.` and `hook.staging.homi.uz` (serial 2026111306).
     - Then for `staging.homi.uz` itself (serial 2026111307).
   - **Recovery.**
     - The MinIO host's resolver `82.197.81.10` kept the NXDOMAIN with the old serial 2026111302 until its negative cache ran out.
     - The probes came back between 15:18:57 and 15:21:27 UTC, and the alert's last firing sample is at 15:21:27.
     - Afterwards Prometheus and Alertmanager showed no `Homi*` alert, and `alertmanager_notifications_failed_total{integration="telegram"}` was 0 (64 sent since the Alertmanager started).
     - Whether the "resolved" messages reached the chat was not checked.
     - At about 15:24 UTC `1.1.1.1` and `8.8.8.8` resolved the four subdomains but still served a cached empty answer for `staging.homi.uz`. That clears within the 3600 s negative TTL.
8. **Notes for the development track** (not production faults):
   - `temporaryUploadUrl` signs only `Host`, so the presigned `PUT` does not bind `Content-Type`. The first staging test stored `application/x-www-form-urlencoded` (curl's default), and with the header it stored `image/png`. `register` re-reads and re-encodes the bytes.
   - MinIO accepts `PutObject` with `visibility: public` (the `x-amz-acl` header) from `HashedUploader`.
9. **Not verified:**
   - a browser upload from `app.homi.uz` (CORS) — there is no upload UI yet;
   - caching under real traffic;
   - `certbot renew --dry-run` for the two new lineages;
   - ILM expiry in practice (tmp after 1 day, noncurrent after 30);
   - restoring a noncurrent version;
   - `HomiMinioDisk*` actually firing.
10. **Rollback:** `docs/infrastructure/cdn.md` "Rollback". Removing buckets or users needs the developer's go, because it deletes media.
11. **After the merge of PR #19** (`490dab9`). The developer asked for the merge («commit push main») and approved the server steps («1 и 2 да»).
    - **Checkout.** `homi-deploy staging`, then `homi-deploy production`. Each was a checkout only (17 changed files, plan "checkout → health checks") and took 3 s.
      - There was no drift warning: the reviewed copies of the app host's files did not change in PR #19.
      - Both dry runs afterwards: exit 0, 14 `ok`, 0 `WARNING`, "nothing to deploy — 490dab9 is live".
    - **SVN on the MinIO host.** Before the commit, both vhosts' sha256 matched `infra/{production,staging}/minio-host/nginx/`.
      - `svn commit sites-available/homi` gave **r76**.
      - The working copy had been at r74, so r75 came from another working copy.
      - Only that path was committed. The host's other uncommitted changes stay as they were: `M server/scripts/deploy-server-etc.sh` and 35 unversioned paths, which belong to other tenants and their owner.

## 15. Done 2026-11-13 — Telescope and Horizon dashboards (staging and production)

The developer asked: «Надо пока идет разработка включать на проде Telescope на серверах». They chose:
- basic auth in nginx;
- recording everything except `/up`;
- keeping entries for 24 h;
- Telescope and Horizon together.

How it works: `docs/infrastructure/deployment.md` "Dashboards".

1. **Survey (read-only).**
   - **Config.** `enabled true` in both environments, with no `TELESCOPE_*` keys in `.env`. Outside `local` the filter recorded only failures: staging held 24 entries, production 0.
   - **Access.** There was no login route and there were 0 users, and both gates had an empty email list. No one could open `/telescope` or `/horizon`.
   - **Pruning.** There was no Laravel scheduler (`schedule:run`) on the host, so nothing pruned.
   - **Assets.** Telescope and Horizon inline their assets (`Telescope::css()` / `Horizon::css()`), so no `public/vendor` is needed.
2. **PR #21** (`d9a5328`).
   - `App\Http\DashboardAccess`: both gates allow a request only when nginx set `HOMI_DASHBOARD_USER`.
   - `TELESCOPE_RECORD_ALL`; `ignore_paths` gains `up` and `horizon*`; the Telegram secret header is hidden.
   - The basic-auth location in both api vhosts, and `homi-telescope-prune.{service,timer}`.
   - 9 tests. `make ci-backend` exit 0 (56 tests); GitHub CI passed.
3. **Deploy.** `homi-deploy staging`, then `homi-deploy production`.
   - Plan: checkout, composer (nothing to install), migrate (nothing to migrate), Horizon restart. Staging took 12 s, production 13 s.
   - The only warnings were the expected drift lines: the api vhost, plus the prune units on production.
4. **Credentials.**
   - `/etc/homi` (0750, `root:www-data`).
   - Per environment: `/root/.homi-secrets/dashboards-<env>.password` (0600, `openssl rand -hex 16`) and `/etc/homi/dashboards-<env>.htpasswd` (0640, `homi:$6$…`).
   - The passwords differ between the environments, and neither was printed.
5. **`.env`.** `TELESCOPE_RECORD_ALL=true` was appended in both environments: the key was absent before and occurs once after. `.env` stays `640 root:www-data`.
   - `config:show telescope` shows `record_all true`.
   - `horizon:terminate` started new masters: staging 1516165 → 1518207, production 1522809 → 1523347. Both report "Horizon is running".
   - The first staging attempt stopped before touching `.env`: `grep` with no match returns 1 under `set -o pipefail`. The retry used `|| true`.
6. **nginx.** The previous vhosts are in `/root/.homi-backups/20261113/nginx/api{,.staging}.homi.conf.bak-20261113d-homi`.
   - The new copies are byte-identical to the checkout.
   - `nginx -t` passed, then a reload.
7. **Pruning.** Both units were installed from the production checkout (identical bytes), followed by `daemon-reload` and `enable --now homi-telescope-prune.timer`.
   - The first manual run: `Result=success`. Production pruned 0 entries; staging pruned 24, all from 2026-11-08.
   - Next run 18:03 UTC.
8. **Verification**, both environments:
   - from outside, `/telescope` and `/horizon` give 401 `Basic realm="HOMI dashboards"`, and `/index.php/telescope` and `/index.php/horizon` give 403 from the gates;
   - a wrong password gives 401, and the staging password on production gives 401;
   - with the password, `/telescope`, `/horizon` and `/horizon/api/stats` give 200, and `POST /telescope/telescope-api/requests` with the page's CSRF token gives 200 with entries;
   - three `/up` requests added no request entry, while one API request (`/api/v1/telescope-check`, a 404) was recorded, which only full recording does;
   - the tinker calls used for counting are themselves recorded (command and query entries);
   - `homi-deploy --dry-run` for staging and production: exit 0, 14 `ok`, 0 `WARNING`, "nothing to deploy — d9a5328 is live".
9. **Found on the way.** Staging's oldest exceptions (2026-11-08, `GET /` → 500, "Vite manifest not found") came from the bring-up before the backend asset build was part of the deploy. They are gone with the prune.
10. **Not done or not verified:**
    - the SVN commit of the changed api vhosts on the app host, which needs the owner's credentials;
    - the dashboards in a real browser: the check used curl only;
    - Pulse access, which is out of scope;
    - an alert when `homi-telescope-prune.service` fails.
11. **Follow-ups.**
    - Developers add `TELESCOPE_RECORD_ALL=false` to their local `backend/.env`. Until then `make dev-check` fails on the missing key.
    - Before real user traffic, set `TELESCOPE_RECORD_ALL=false` on both servers.

## 16. Done 2026-11-13 — PR #9 merged; PostGIS inventory (read-only)

1. **PR #9 merged** at the developer's request («смержи #9 и проверь PostGIS»).
   - It is the development track's kvadro² audit and migration plan: `docs/migration/`, 383 task files, docs only.
   - It is about 72k lines, far over the PR size guideline. The developer accepted it as one PR.
   - The development plan itself stays with the development track: «план разработки будет писать коллега». This track does not edit `docs/migration/` or `HANDOFF.md` §4.
2. **PostGIS inventory.** This is step 1 of KV-INF-018 and answers the facts behind DEC-09.
   - Access: `ssh app 'ssh root@5.45.127.98 …'`, read-only queries as `postgres`.
   - Commands: `apt-cache policy`, and `apt-get -s` (simulation only).
   - Result: `docs/infrastructure/deployment.md` "PostgreSQL extensions".
     - PostgreSQL 18.6, and no extension other than `plpgsql` in any database.
     - The candidate is PostGIS 3.7.0 from pgdg. Installing it means 50 new packages, with no upgrades or removals and no restart.
     - Locally, Homebrew has PostGIS 3.7.0 for PostgreSQL 18.
     - PostGIS is not a trusted extension, so `postgres` creates it per database.
   - Nothing was installed or changed.
3. **Next.** The developer decides DEC-09.
   - On «adopt»: install `postgresql-18-postgis-3`, then `CREATE EXTENSION postgis` in `homi_staging_db`. `homi_db` follows before the first deploy with geography columns. Each step needs its own go.
   - Then:
     - verify with `postgis_full_version()` under the application role;
     - add the extension check to the deploy checks;
     - make sure the restore drill still passes with the extension.

## 17. Done 2026-11-13 — PostGIS on the DB host (DEC-09); PostgreSQL 18.6 → 18.7

The developer decided DEC-09: «PostGIS ставим». When the first build would not load, they chose «Обновить PostgreSQL до 18.7» over keeping 18.6 with the older `+1` build. The runbook is `docs/infrastructure/deployment.md` "PostgreSQL extensions".

1. **Package.** `apt-get install postgresql-18-postgis-3` installed 50 packages, as the simulation of §16 said, with no upgrade and no removal.
   - PostgreSQL kept running: `pg_postmaster_start_time()` was unchanged.
   - The server reports `trusted = f`, `superuser = t` for `postgis`, `postgis_raster` and `postgis_topology`.
2. **First `CREATE EXTENSION postgis` in `homi_staging_db` failed:** `could not load library "…/postgis-3.so": undefined symbol: heap_datum_check`.
   - It ran in a transaction, so nothing was left behind: still only `plpgsql`, and 0 `postgis*` functions.
   - **AM-48.** §16 assumed that the pgdg candidate builds for the installed server minor. In fact `3.7.0+dfsg-1.pgdg13+2` needs `heap_datum_check`, which the 18.6 binary does not export and 18.7 does.
     - This was checked with `nm -D` on downloaded `.deb`s in a temp dir, which was removed afterwards.
     - The older `+1` build does not need the symbol.
     - The package's `Depends: postgresql-18` carries no minimum version, so apt allowed the mismatch.
   - Automatic upgrades cannot repeat this: `apt-daily-upgrade.timer` is masked, and unattended-upgrades only takes Debian origins.
3. **Pre-check before the upgrade.**
   - Sessions: `kc_db` 1, HOMI 0.
   - Last backups: production and staging at 07:11 UTC that day.
   - Simulation: 3 packages upgraded (`libpq5`, `postgresql-18`, `postgresql-client-18`), nothing installed or removed.
4. **Upgrade** (`apt-get install --only-upgrade postgresql-18 postgresql-client-18`).
   - `apt` ran from 18:01:29 to 18:01:40 UTC with exit 0. The server is now `18.7 (Debian 18.7-1.pgdg13+2)`, restarted at 18:01:36 UTC.
   - `pg_isready` every 0.2 s saw the server down from 18:01:33.5 to 18:01:36.8, about 3.3 s.
   - Afterwards the cluster was online and the `kc_db` session had reconnected.
   - The probe ran `pg_isready` as `root`, so each sample left `FATAL: role "root" does not exist` in the shared server's log: 41 lines between 18:01:28.994 and 18:01:42.026 UTC (`grep -c` on `postgresql-18-main.log`). They are harmless noise. Next time use `pg_isready -U postgres`.
   - Logs on the DB host: `/root/pg-upgrade-20261113.{log,ready.log}`.
5. **`CREATE EXTENSION IF NOT EXISTS postgis` in `homi_staging_db`** as `postgres` succeeded.
   - `homi_db` and `kc_db` still have only `plpgsql`.
   - Checked as the application role through staging Laravel:
     - `postgis 3.7.0` and `postgis_lib_version() 3.7.0`;
     - `spatial_ref_sys` holds 8500 rows;
     - `ST_Distance` between two Tashkent points is 3558 m, and `ST_DWithin(…, 5000)` is true;
     - `postgis_full_version()` shows GEOS 3.15.0 and PROJ 9.9.0.
   - Production Laravel connects to 18.7 normally. Both `homi-deploy --dry-run`: 14 `ok`, 0 `WARNING`.
6. **Backups with the extension.** `homi-backup staging` finished at 18:02 UTC (24 tables with data). The dump contains `EXTENSION postgis`, `COMMENT - EXTENSION postgis` and `TABLE DATA public spatial_ref_sys`.
   - **Restore-drill path** (`postgres`, scratch database): exit 0, `postgis 3.7.0`, 24 tables, the same as live.
   - **In-place path** as the owner role (`pg_restore --role=homi_staging_db --clean --if-exists --single-transaction` into a scratch database with the extension):
     - the plain command fails with `must be owner of extension postgis`;
     - without the two `EXTENSION` entries it fails with `permission denied for table spatial_ref_sys`;
     - without those 3 entries it gives exit 0, 24 tables, and 13 `migrations` rows as on live, and a second run on top also gives exit 0.
   - `backup-recovery.md` now gives that procedure. The scratch databases and temp files were removed (0 `homi_restore%` databases left).
7. **Not done:**
   - `homi_db` gets PostGIS before the first production deploy with geography columns, with its own go;
   - the deploy checks do not yet verify the extension (KV-INF-023);
   - CI (KV-QA-001) and local machines (KV-INF-005) need PostGIS 3.7 to match, which is development-track work;
   - telling the owner of `kc_db` about the restart and the new packages is the developer's job.

## 18. Done 2026-12-24 — first deploy of Wave 1, the steps before the deploy (staging and production)

The developer gave this work to the development track's session, production included («Все делаешь сам», «Всё сам, включая production», 2026-12-24); the first developer agreed. The runbook is `docs/infrastructure/deployment.md` "First deploy of Wave 1"; the times are UTC, 21:30 to 21:56. Both environments still run `d9a5328`: no checkout moved, nothing was migrated, no HOMI service was restarted.

1. **A1, A2.** The answers were the expected ones: PHP 8.6.1 with the five extensions, `validate_timestamps` on, both checkouts clean. The reviewed files of `main` `c3212e57` are in `/root/homi-launch`, what they replace is in `/root/.homi-backups/20261224-wave1`.
2. **A4.** `homi-deploy`, `homi-metrics` and the systemd units are the repository's; `homi-schedule.timer` and `homi-staging-schedule.timer` are installed and disabled. `/etc/logrotate.d/homi-nginx` rotates `/var/log/nginx/homi/*.log` (13 days); no other rule matched these files before. The runbook's check looked for the word `error` and stopped on the names of `*.error.log` files; it now looks for `error:` lines.
3. **AM-139 — the servers run PostgreSQL 19, the repository said 18.** The DB host is on 19.0 since 2026-11-20 (the date in the server's own `homi-backup`, changed there at 23:17 UTC on 2026-11-19 and never committed). A4 put the repository's version back, whose `pg_dump` 18 refuses a 19 server.
   - Found at once by the manual backup of B4 (`server version mismatch`, exit 1, 21:51). The server's version was restored from the backup folder at 21:53, and both backups then ended with `done`. No scheduled backup ran in between: the nightly one had finished at 21:36.
   - Repaired in the repository: `PG_BIN` of `homi-backup`, the restore and `psql` paths of the runbooks, the CI database image (`postgis/postgis:19-3.7`), and a comparison step in A2.
4. **B2, B3 (both environments).** The new names of `backend/.env.example` are in both `backend/.env` files, HOMI's own secrets were generated on the server, the switches stand as DEC-139 … DEC-152 say; `.env.local` of the Mini App and the landing are written. No value was printed. The sites answered `200` afterwards.
   - Still missing in both: `TELEGRAM_BOT_TOKEN`, `LEGACY_API_URL`, `LEGACY_SERVICE_KEY`, `LEGACY_LANDING_URL`, `OWNER_MODERATOR_IDS`.
   - The keys that sign and encrypt personal data now exist only in these two files; the copies in the backup folder are older than they are. Copy both files to the password manager before B6.
5. **B4.** `telegram_updates` is empty and the time zone is UTC in both databases. Backups before the change: `staging/20261224T215343Z`, `production/20261224T215349Z`.
6. **B5.** `CREATE EXTENSION postgis` in `homi_db`, as `postgres` on the DB host. Both HOMI databases now have `postgis 3.7.0`, checked as the application's role; `kc_db` still has `plpgsql` only. Nothing was restarted.
7. **Not done, and why.**
   - **A3, B1:** the PHP-FPM master is shared with `proagent` and `tezsot`, and `process_control_timeout` is 0, so its reload cuts their running requests. It needs the developer's word for the minute.
   - **B6 and later:** the bot tokens are not on the servers.

## 19. Done 2026-12-25 — `homi-deploy` of WP-96

On the developer's word («да сделай»), after #314 was merged: the servers' `homi-deploy` is the version of `main` `63687a54`, which runs `reference:load`. The version before it is in the backup folder `20261225-wp96`.

- Nothing was deployed: both checkouts stay at `d9a5328`.
- `--dry-run` for staging and for production stops in the preflight, because HOMI's PHP-FPM sockets are missing. They come with A3 (§18, 7).

## 20. Done 2026-12-26 — first deploy of Wave 1 (staging and production)

On the developer's word, given after both facts were named: the bots have no tokens, and the reload of the shared PHP-FPM cuts running requests («PHP сейчас, staging и production»). Times are UTC.

1. **A3, 08:52.** HOMI's two PHP 8.6 pools are installed. The shared master was reloaded at a moment when no connection to a neighbour's socket was open. The neighbours' addresses that were compared answered the same codes before and after.
2. **B1.** The vhosts of both environments are those of `main`; nginx reloaded.
3. **B4, 08:53.** A backup of both databases: `staging/20261226T085340Z`, `production/20261226T085345Z`.
4. **B6.** Both environments run `95503e77`: staging since 08:59, production since 09:08, with 61 new migrations and `reference:load`. The first attempt on staging stopped in `composer install`, before the migrations: a unit started with `systemd-run` has no `HOME`. Start it with `--setenv=HOME=/root`.
5. **Checks.** `security:check` names `TELEGRAM_BOT_TOKEN` on both, and on staging `SOURCES_ALLOW_STUB`, which is wanted there. `check-headers.sh`: on staging only the report-only CSP, on production only `/api/v1/reference` with `503`. The landing in three languages, its privacy page and the Mini App's `/ru` answer `200`; the webhook host answers `403` without the secret. In a browser the landing opens on both; the Mini App says to open it from the bot.
6. **What does not work yet, as expected.** No sign-in and no bot on either server. On production every listing method and `/reference` answer `503`, and the landing shows no live numbers. The site is open to search engines and its buttons lead to a bot that is silent.
7. **Not done.** B7 (both scheduler timers stay disabled: without a webhook `telegram:health` would log an error every five minutes), B8, B10, B11, B12 and part C. A silence for `HomiApi5xx` and `HomiLaravelErrors` ends on 2026-12-29 at 09:07.
