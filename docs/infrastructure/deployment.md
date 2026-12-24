# Deployment (production web host)

Purpose: how HOMI is laid out and operated on `159.253.19.121`, and the exact sequence a deploy runs. Owned by the production track; the development track reads it (`docs/handoff/parallel-work.md` §1). Every command below is run on the server as `root` (the host's convention — deploys are root, runtime is `www-data`), and every change on the server is approved by the first developer first. History and evidence: `docs/ai/reports/production-notes.md`.

## Layout

| What | Where |
|---|---|
| Checkout | `/var/www/homi.uz` — `git clone` of `github.com/amediateam/homi`, branch `main`, through a **read-only deploy key** (`/root/.ssh/homi_deploy_ed25519`, SSH alias `github.com-homi` in `/root/.ssh/config`). The server cannot push. |
| Backend env | `/var/www/homi.uz/backend/.env` (`root:www-data`, `0640`). Key names: `docs/infrastructure/environments.md`. `DB_SSLMODE=disable`, `REDIS_DB=3`, `REDIS_CACHE_DB=4`, `REDIS_PREFIX=homi-production-`, `BROADCAST_CONNECTION=log` (Reverb is not deployed). |
| Frontend env | `/var/www/homi.uz/frontend/{landing,app,arm}/.env.local` — no secret: the build-time `NEXT_PUBLIC_*`, and `API_URL` and `CSP_*`, which the servers read at start. Changing a `NEXT_PUBLIC_*` means rebuilding that app. `frontend/app/.env.production.local` belongs to `homi-deploy` (deployment id and version, below): do not edit it. |
| PHP | system PHP 8.6 (`main` requires it since 2026-12-24, ADR-0004), CLI `/usr/bin/php` and `php8.6-fpm`. HOMI has two pools of its own, both `www-data`, `ondemand`: `homi` (20 workers, `/run/php/php8.6-fpm-homi.sock`) and `homi-staging` (6, `…-homi-staging.sock`); files `infra/{production,staging}/php-fpm/` → `/etc/php/8.6/fpm/pool.d/`. **The FPM master is shared with the other projects:** `php-fpm8.6 -t` before every `systemctl reload php8.6-fpm`. |
| Node | `/opt/node26` → `/opt/node-v26.13.0` (copy of the nvm install so `www-data` can run it); `pnpm 11.24.0` in the same `bin/`. `nvm` under `/root` keeps its default on Node 25 for the other projects. |
| Processes | `horizon-homi.service`; `homi-next-landing.service` (:3100), `homi-next-app.service` (:3101), `homi-next-arm.service` (:3102) — all `www-data`, `Restart=always`, logs in `journalctl -u <unit>` |
| Scheduler | `homi-schedule.timer` (staging: `homi-staging-schedule.timer`) starts `php artisan schedule:run` as `www-data` every minute (section "Scheduler") |
| nginx | `/etc/nginx/sites-available/homi/*.conf` (copies: `infra/production/nginx/`), logs `/var/log/nginx/homi/`, without query strings, kept 14 days (`infra/production/logrotate/homi-nginx` → `/etc/logrotate.d/`); the directory is an SVN working copy (`svn://159.253.19.121/server`) — commit new files there too |
| TLS | Let's Encrypt, one lineage per host name (`homi.uz` + `www.homi.uz` share one), webroot `/var/www/letsencrypt`, renewal by `certbot.timer`, deploy hook reloads nginx |
| Database | `homi_db` on `5.45.127.98` (`docs/infrastructure/environments.md`) |
| Media | MinIO buckets `homi-{public,private,tmp}` on `31.220.104.38` since 2026-11-13; `cdn.homi.uz` is served by that host, not this one (`docs/infrastructure/cdn.md`) |
| Deploy script | `/usr/local/sbin/homi-deploy` (reviewed source `infra/production/bin/homi-deploy`, both environments); state `/var/lib/homi-deploy/<env>.{sha,history}`, log `/var/log/homi-deploy/<env>.log` |

## Staging on the same host

Same layout under `/var/www/staging.homi.uz` with staging names: hosts `staging.homi.uz`, `app.`, `arm.`, `api.`, `hook.staging.homi.uz` (all `noindex`), Next on `127.0.0.1:3200–3202`, units `horizon-homi-staging.service`, `homi-staging-next-{landing,app,arm}.service` and `homi-staging-schedule.{service,timer}`, database `homi_staging_db`, `REDIS_DB=5` / `REDIS_CACHE_DB=6`, `APP_ENV=staging`, logs `/var/log/nginx/homi/staging-*.log`. Files: `infra/staging/`. `homi-deploy staging` deploys it (no migration gate on staging). Both checkouts follow `main` today; a release branch or tag for production is an open decision.

## Deploy

As `root` on the host, once the change is merged into `main`:

```bash
homi-deploy staging                # staging first
homi-deploy production --dry-run   # read the plan: new commits, changed files, new migrations
homi-deploy production             # add --migrate when the plan lists new migrations
```

`homi-deploy <production|staging> [--dry-run] [--full] [--migrate] [--ref <commit|tag>]` (`--help`) compares the commit it is about to deploy with the last commit it deployed successfully (`/var/lib/homi-deploy/<env>.sha`) and runs a step only when that step's inputs changed. `--full` runs every step. So does a run that finds the checkout at another commit than the recorded one, which is what a failed deploy leaves.

| Step | Runs when |
|---|---|
| `git fetch`; the plan (commits, changed files, new migrations) | always |
| stop the scheduler's timer and wait for its run to end (up to 300 s); it starts again after the Horizon restart. Only if the timer is enabled | anything under `backend/` changed |
| checkout — fast-forward `main` to `origin/main`, or `--ref` as a detached HEAD | the target differs from the checkout |
| `composer install --no-dev --optimize-autoloader`, `chown -R www-data` on `storage/` and `bootstrap/cache/`, `php artisan migrate --force` as `www-data` | anything under `backend/` changed |
| `npm ci && npm run build` (the frozen starter UI) | `backend/resources/`, `package*.json`, `vite.config.ts` or `tsconfig.json` changed, or `public/build/manifest.json` is missing |
| `horizon:terminate`, then wait until systemd has started a new Horizon master | anything under `backend/` changed |
| write `frontend/app/.env.production.local`, `pnpm install --frozen-lockfile`, `pnpm -r build`, `chown` the three `.next`, restart the three Next units | anything under `frontend/` changed, or a `.next/BUILD_ID` is missing |
| health checks — the table below | always, also on `--dry-run` and when nothing changed |
| record the commit in `<env>.sha` and `<env>.history` | only after the checks pass |
| `php artisan security:check` — names of settings to correct; reported, never fails the deploy | after the commit is recorded |
| drift warnings — the checkout's `infra/<env>/` files and the script against the copies on the server | always |

The script stops before it changes anything in these cases:
- `php` is older than 8.6, or the environment's FPM socket is missing;
- `frontend/app/.env.production.local` was not written by the script;
- a run of the scheduler does not end within 300 s;
- tracked files in the checkout are modified;
- another deploy holds `/run/lock/homi-deploy.lock` (one deploy at a time on the host);
- on production, the target adds migrations and `--migrate` is not given. Read their PRs for downtime or backfill notes first (`docs/handoff/parallel-work.md` §3).

Builds run under `nice` with `umask 022` (AM-41). Output goes to the terminal and to `/var/log/homi-deploy/<env>.log`. If a step fails, the script names it and prints the rollback command. It records nothing, so the next run compares against the last good commit again. After a failure the scheduler stays stopped, because code and schema may not match; the next successful deploy starts it.

**The Mini App's deployment id** (WP-90) and version (WP-32) are the commit, `NEXT_DEPLOYMENT_ID` and `NEXT_PUBLIC_BUILD_VERSION`. A page of an older build sees another id on its next navigation and reloads itself. `next build` and `next start` must have the same id, so the script writes a file that Next reads in both, and the unit names it as `EnvironmentFile`. landing and arm have no id.

This is an in-place deploy, not an atomic one. Release directories behind a `current` symlink would fix that (open item in `production-notes.md` §5). Until then:
- PHP serves the new files from the checkout onward, before `composer install` and the migrations finish (a few seconds).
- `next build` rewrites the `.next` directory the running servers read from, so pages can fail until the restart (minutes). If the build fails, the servers keep running on a half-rebuilt `.next`; roll back with `--ref`.
- Migrations are never rolled back.
- `.env` edits: php-fpm reads `backend/.env` on every request (there is no config cache). Horizon needs `systemctl restart horizon-homi` (staging: `horizon-homi-staging`). `frontend/*/.env.local` edits need a rebuild: `homi-deploy <env> --full`.
- Not in the script yet: `php artisan optimize`. It would turn every `.env` edit into a `config:cache` step.

The commands the script runs, for a manual deploy if the script is ever unusable:

```bash
export PATH=/opt/node26/bin:$PATH COMPOSER_ALLOW_SUPERUSER=1
umask 022
systemctl stop homi-schedule.timer                           # and wait until homi-schedule.service is inactive
cd /var/www/homi.uz
git pull --ff-only origin main

# backend
cd backend
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
chown -R www-data:www-data storage bootstrap/cache          # root-run composer/artisan create files there (AM-42)
runuser -u www-data -- php artisan migrate --force
npm ci && npm run build                                      # only when the frozen starter UI's inputs changed
runuser -u www-data -- php artisan horizon:terminate         # systemd restarts Horizon on the new code
systemctl start homi-schedule.timer

# frontend (Next.js SSR, ADR-0013)
cd ../frontend
CI=true pnpm install --frozen-lockfile
printf '%s\n' '# Written by homi-deploy at every Mini App build — do not edit.' "NEXT_DEPLOYMENT_ID=$(git rev-parse HEAD)" "NEXT_PUBLIC_BUILD_VERSION=$(git rev-parse HEAD)" > app/.env.production.local
pnpm -r build                                                # never a bare `next build`: the app's prebuild copies the map worker
chown -R www-data:www-data landing/.next app/.next arm/.next # next start writes its cache there
systemctl restart homi-next-landing homi-next-app homi-next-arm
```

## First deploy of Wave 1

From `d9a5328` (2026-11-13) to `main`: PHP 8.6, every migration after the first 13, the first scheduler, the first real bot webhook. The `infra/` files must be on `main` first. Part A once for the host, part B for **staging**, its checks, then part B again for **production**, then part C. Written on 2026-12-24 and not executed yet: correct it here as you go.

- **[SHARED]** marks a step that touches something other projects use: the FPM master, nginx, Prometheus, the MinIO host, the PostgreSQL cluster. Run its test command first, and stop if the test fails.
- Everything runs as `root` on `159.253.19.121` in one `bash` session, unless the step names another host. No command prints a secret. Do not add `set -x`, and do not `cat` an `.env`.
- **Decide before starting** (nobody can decide these at the keyboard):
  1. **Stubs.** Without `LEGACY_API_URL` and `LEGACY_SERVICE_KEY` every listing method can only answer from stubs. `SOURCES_ALLOW_STUB=true` shows demo data, `false` answers `503`. `security:check` demands `false` on both servers and stays red until then.
  2. **The legacy hosts** for `/lm/` and `/ls/` (B11). Without them the photos of legacy listings do not load.
  3. `TELESCOPE_ENABLED` and `TELESCOPE_RECORD_ALL` must be `false` on production before real users.

### A. The host, once

**A1. Read-only look.** Stop at an unexpected answer.

```bash
php -v | head -1                                         # PHP 8.6.x
php -m | grep -ciE '^(pdo_pgsql|gd|intl|redis|imagick)$' # 5
php-fpm8.6 -i 2>/dev/null | grep -E '^opcache.validate_timestamps|^opcache.enable ' # validate_timestamps => On
ls /etc/php/8.6/fpm/pool.d/ /run/php/                    # no homi.conf yet
php -r 'echo ini_get("memory_limit"), PHP_EOL;'             # -1 or 512M and more: Horizon's media workers decode photos too
nproc; free -g                                           # room for 20 + 6 more workers (pool comments)
grep -rn '/var/log/nginx' /etc/logrotate.conf /etc/logrotate.d/ # no pattern may match /var/log/nginx/homi/*.log
grep -rnE 'log_format|limit_req_zone' /etc/nginx | grep -i homi # empty: the names of the new vhosts are free
systemctl list-timers 'homi-*'                           # backup, metrics, telescope-prune
```

With `opcache.validate_timestamps` off, every deploy would need a reload of the shared FPM: stop and decide that first.

**A2. The reviewed files, before any checkout moves.** Back up what they replace.

```bash
git -C /var/www/staging.homi.uz fetch origin main
W=/root/homi-launch; B=/root/.homi-backups/$(date +%Y%m%d)-wave1
rm -rf "$W"; mkdir -p "$W" "$B"; chmod 700 "$B"
git -C /var/www/staging.homi.uz archive origin/main infra scripts/security docs/security | tar -x -C "$W"
cp -a /etc/nginx/sites-available/homi "$B/nginx-homi"
cp -a /usr/local/sbin/homi-{deploy,metrics,backup} "$B/"
cp -a /etc/systemd/system/{horizon-homi,homi-}* "$B/"
cp -a /var/www/homi.uz/backend/.env "$B/production.env"; cp -a /var/www/staging.homi.uz/backend/.env "$B/staging.env"
```

**A3. [SHARED] PHP-FPM pools.** A reload can cut requests of the other projects that are still running, so choose a quiet minute.

```bash
install -m 0644 "$W/infra/staging/php-fpm/homi-staging.conf" "$W/infra/production/php-fpm/homi.conf" /etc/php/8.6/fpm/pool.d/
php-fpm8.6 -t && systemctl reload php8.6-fpm
ls -l /run/php/php8.6-fpm-homi.sock /run/php/php8.6-fpm-homi-staging.sock # two sockets, www-data
systemctl is-active php8.6-fpm                                            # active
```

*Back:* `rm /etc/php/8.6/fpm/pool.d/homi{,-staging}.conf`, `php-fpm8.6 -t`, reload. Only while no vhost uses the sockets.

**A4. Scripts, units, log rotation.** The scheduler timers are installed and **not enabled**.

```bash
for f in homi-deploy homi-metrics homi-backup; do install -m 0755 "$W/infra/production/bin/$f" "/usr/local/sbin/$f"; done
install -m 0644 "$W"/infra/{production,staging}/systemd/* /etc/systemd/system/
systemctl daemon-reload                                   # restarts nothing
systemctl is-enabled homi-schedule.timer homi-staging-schedule.timer # disabled, twice
install -m 0644 "$W/infra/production/logrotate/homi-nginx" /etc/logrotate.d/homi-nginx
logrotate --debug /etc/logrotate.conf 2>&1 | grep -iE 'error|duplicate' # empty
```

*Back:* copy the files from `$B`, `systemctl daemon-reload`, `rm /etc/logrotate.d/homi-nginx`.

**A5. Helpers for the environment files.** Values travel through pipes and shell builtins only, so none is in an argument list, in the history or on the screen.

```bash
umask 077
env_put() { # env_put <file> <KEY>  — the value comes on standard input; owner and mode of the file stay
    local file=$1 key=$2 value= line tmp
    IFS= read -r value || [[ -n $value ]] || { echo "$key: empty, nothing written"; return 1; }
    [[ $value != *\'* ]] || { echo "$key: a quote in the value, nothing written"; return 1; }
    tmp=$(mktemp "$file.XXXXXX") && chown --reference="$file" "$tmp" && chmod --reference="$file" "$tmp" || return 1
    while IFS= read -r line || [[ -n $line ]]; do
        [[ $line == "$key="* ]] || printf '%s\n' "$line"
    done <"$file" >"$tmp"
    printf "%s='%s'\n" "$key" "$value" >>"$tmp"
    mv -f "$tmp" "$file" && echo "$key: written"
}
env_set() { printf '%s\n' "$3" | env_put "$1" "$2"; }            # a value that is not secret
env_ask() { local v; IFS= read -rsp "$2: " v; echo; printf '%s\n' "$v" | env_put "$1" "$2"; } # pasted, not echoed
env_new() { # env_new <file> <KEY> [base64]  — generates a secret, never over an existing one
    if grep -qE "^$2=['\"]?[^'\"]" "$1"; then echo "$2: exists, kept"; return 0; fi
    if [[ ${3:-} == base64 ]]; then { printf 'base64:'; openssl rand -base64 32; } | env_put "$1" "$2"
    else openssl rand -hex 32 | env_put "$1" "$2"; fi
}
db() { # db <backend dir> <psql arguments>  — psql as the application's role
    local f=$1/.env; shift
    v() { grep -m1 "^$1=" "$f" | cut -d= -f2- | tr -d "\"'\r"; }
    PGPASSWORD=$(v DB_PASSWORD) PGSSLMODE=disable /usr/lib/postgresql/18/bin/psql -At \
        -h "$(v DB_HOST)" -p "$(v DB_PORT)" -U "$(v DB_USERNAME)" -d "$(v DB_DATABASE)" "$@"
}
```

### B. One environment: staging, then production

**B0. Names.** Run one of the two lines; every step below uses them.

```bash
E=staging    D=staging.homi.uz R=/var/www/staging.homi.uz Q=horizon-homi-staging S=homi-staging-schedule N=homi-staging-next C=cdn.staging.homi.uz
E=production D=homi.uz         R=/var/www/homi.uz         Q=horizon-homi         S=homi-schedule         N=homi-next         C=cdn.homi.uz
F=$R/backend/.env; FA=$R/frontend/app/.env.local; FL=$R/frontend/landing/.env.local
```

**B1. [SHARED] nginx.** The old code runs on PHP 8.6 too, so the vhosts can move first.

```bash
cp "$W/infra/$E"/nginx/*.conf /etc/nginx/sites-available/homi/
nginx -t && systemctl reload nginx
curl -s -o /dev/null -w '%{http_code}\n' "https://api.$D/up"   # 200: the old code answers through the new pool
curl -sI "https://app.$D/" | grep -ci x-frame-options          # 0
```

A `502` means the pool: `journalctl -u php8.6-fpm`. *Back:* `cp "$B"/nginx-homi/*.conf /etc/nginx/sites-available/homi/`, `nginx -t`, reload.

**B2. Backend keys.** First the list of names the server does not have yet, then the values.

```bash
comm -13 <(grep -oE '^[A-Z0-9_]+=' "$F" | sort -u) <(git -C "$R" show origin/main:backend/.env.example | grep -oE '^[A-Z0-9_]+=' | sort -u)

# Generated here, different in every environment
for k in TELEGRAM_WEBHOOK_SECRET PHONE_HMAC_PEPPER ERASURE_SUBJECT_KEY AUTHOR_KEY_SECRET CALL_LINK_SIGNING_KEY SHOWN_POINT_SECRET METRICS_TOKEN; do env_new "$F" "$k"; done
env_new "$F" TELEGRAM_UPDATES_ENCRYPTION_KEY base64            # never APP_KEY

# Not secret
env_set "$F" ACCESS_MODE open                                  # a missing key refuses every user
env_set "$F" SANCTUM_TOKEN_PREFIX homi_
env_set "$F" TRUSTED_PROXIES 127.0.0.1,::1,159.253.19.121      # where the Next servers call the API from; checked in B9
env_set "$F" METRICS_ALLOWED_IPS 127.0.0.1                     # homi-metrics reads over loopback
env_set "$F" TELEGRAM_WEBHOOK_URL "https://hook.$D/telegram/webhook"
env_set "$F" TELEGRAM_MINIAPP_URL "https://app.$D/"
env_set "$F" BRAND_SITE_URL "https://$D"
env_set "$F" LEGACY_MEDIA_PUBLIC_URL "https://$C/lm"
env_set "$F" LEGACY_LANDING_MEDIA_PUBLIC_URL "https://$C/ls"
for k in RADAR_CREATION_ENABLED RADAR_MATCHING_ENABLED RADAR_REQUIRE_CHAT RADAR_STARTER_ENABLED OWNER_CABINET_ENABLED META_ADS_ENABLED TELEGRAM_BROADCAST_ENABLED TELESCOPE_RECORD_ALL; do env_set "$F" "$k" false; done
[[ $E == production ]] && env_set "$F" TELESCOPE_ENABLED false
env_ask "$F" SOURCES_ALLOW_STUB                                # decision 1: type true or false; this prompt shows nothing either

# From the operator or the password manager, only those that exist: paste at the prompt
for k in TELEGRAM_BOT_TOKEN TELEGRAM_BOT_USERNAME TELEGRAM_SUPPORT_USERNAME LEGACY_API_URL LEGACY_SERVICE_KEY LEGACY_LANDING_URL; do env_ask "$F" "$k"; done

stat -c '%U:%G %a' "$F"                                        # root:www-data 640
```

- `TELEGRAM_BOT_TOKEN` must be the token of **this** environment's bot. An empty answer leaves the key as it was.
- Leave blank: `ACCESS_PAUSED`, `ACCESS_MAX_SEATS`, `TELEGRAM_INITDATA_MAX_AGE`, `RATE_LIMIT_LISTING_OPENS_PER_DAY`, `CONTACT_SOFT_LIMIT`, `CONTACT_HARD_LIMIT`, `POSTHOG_*`, `META_*`, `*_PREVIOUS`, `*_ROTATED_AT`, `TELEGRAM_SUPPORT_BOT_TOKEN` and its webhook keys (the support bot comes later), `OWNER_*`.
- **The application does not boot at all** with `SOURCES_NATIVE_STUBS=true`, with `LEGACY_FAKE=true` on production, with a `LEGACY_LANDING_URL` that is not `https`, or with a malformed `TELEGRAM_SUPPORT_BOT_TOKEN`.
- **Copy for the password manager.** `ERASURE_SUBJECT_KEY`, `AUTHOR_KEY_SECRET`, `PHONE_HMAC_PEPPER` and `SHOWN_POINT_SECRET` can never be generated again once data exists. The developer copies the whole `backend/.env` from an own terminal (`scp`, not through a chat or an agent), stores it as `backup-recovery.md` "Not backed up here" says, and deletes the local file. Do it before B6.

*Back:* `cat "$B/$E.env" >"$F"` (owner and mode stay). Never after B6 for the four keys above.

**B3. Frontend keys.** Public values. The Mini App's deployment id and version are not among them: `homi-deploy` writes them.

```bash
env_set "$FA" API_URL "https://api.$D/api/v1"
env_set "$FA" NEXT_PUBLIC_SITE_URL "https://$D"
env_set "$FA" CSP_TILE_HOSTS https://tile.openstreetmap.org    # without it the map has no background
env_set "$FA" CSP_PRIVATE_MEDIA_HOSTS https://s3.hc.uz
[[ $E == staging ]] && env_set "$FA" CSP_REPORT_ONLY 1         # first staging deploy only; removed in B10
env_set "$FL" API_URL "https://api.$D/api/v1"
env_set "$FL" NEXT_PUBLIC_SITE_URL "https://$D"
env_ask "$FL" NEXT_PUBLIC_SUPPORT_USERNAME                     # the same as TELEGRAM_SUPPORT_USERNAME; empty skips it
grep -hoE '^[A-Z_]+=' "$FA" "$FL" | sort | uniq -c             # both also need NEXT_PUBLIC_{APP_ENV,API_URL,CDN_URL,TELEGRAM_BOT_USERNAME}, the landing NEXT_PUBLIC_APP_URL
chmod 0644 "$FA" "$FL"
```

The build of the landing fails without `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME`. The PostHog keys (`NEXT_PUBLIC_POSTHOG_KEY`, `NEXT_PUBLIC_POSTHOG_HOST`, `CSP_ANALYTICS_HOSTS`) wait for the project.

**B4. PostGIS.** `homi_staging_db` has it. **Production: [SHARED cluster]** — only a superuser may create it, so it is done on the DB host as `postgres`, with its own go. It changes `homi_db` only; `kc_db` is not touched and nothing restarts.

```bash
# production only
ssh root@5.45.127.98 "sudo -u postgres psql -d homi_db -c 'CREATE EXTENSION IF NOT EXISTS postgis;'"   # CREATE EXTENSION
# both
db "$R/backend" -c 'select postgis_version()'                  # 3.7 …; an error here would stop the migrations halfway
```

*Back* (before B6 only): `DROP EXTENSION postgis;` by the same way.

**B5. What the migrations expect, and the backup.**

```bash
db "$R/backend" -c 'select count(*) from telegram_updates' -c 'show timezone'   # 0, UTC
homi-backup "$E"                                               # ends with an upload to homi-backups/$E/<stamp>/
cat "/var/lib/homi-backup/$E.last-success"                     # now; write the stamp down
```

- Rows in `telegram_updates` make `2026_12_04_212522…` refuse. Do not delete them without the developer's decision.
- Another time zone than UTC: read AM-114 before going on.
- The migrations delete the stub user `stub@homi.invalid` with its tokens. Nothing else is deleted.

**B6. Deploy.** About as long as a full build; the site can fail during it.

```bash
homi-deploy "$E" --dry-run $([[ $E == production ]] && echo --migrate)   # read the plan: 1400+ commits, the new migrations
homi-deploy "$E" $([[ $E == production ]] && echo --migrate)
```

- Production: the plan's target must be the commit staging runs (`cat /var/lib/homi-deploy/staging.sha`).
- Expected end: only `ok` lines, among them `https://app.$D/ → 307 https://app.$D/ru` and `the Mini App carries the deployment id …`; then `security:check` with the names still to set; then `deployed <sha>`.
- `WARNING: … timer is not enabled` is right at this point. A drift warning is not, except for the other environment.
- *Back:* `homi-deploy $E --ref d9a5328`. The schema stays; the old code ran on stubs and does not read the new tables. To take the schema back too, restore the backup of B5 (`backup-recovery.md` "Restore", item 3, with the filtered list) after the rollback, with the developer's approval.

**B7. The scheduler.**

```bash
runuser -u www-data -- php "$R/backend/artisan" schedule:list | head -40
systemctl start "$S.service"; systemctl show -p Result --value "$S.service"   # success
systemctl enable --now "$S.timer"
sleep 70; journalctl -u "$S" -n 20 --no-pager                  # runs a minute apart
```

*Back:* `systemctl disable --now $S.timer`. `homi-deploy` leaves a disabled timer alone.

**B8. Webhook of the bot.** `php artisan telegram:webhook` refuses servers on purpose. The token and the secret go into curl's standard input.

```bash
( v() { grep -m1 "^$1=" "$F" | cut -d= -f2- | tr -d "\"'\r"; }
  printf 'url = "https://api.telegram.org/bot%s/setWebhook"\ndata-urlencode = "url=%s"\ndata-urlencode = "secret_token=%s"\ndata-urlencode = "allowed_updates=[\\"message\\",\\"callback_query\\",\\"my_chat_member\\"]"\ndata-urlencode = "max_connections=40"\n' \
    "$(v TELEGRAM_BOT_TOKEN)" "$(v TELEGRAM_WEBHOOK_URL)" "$(v TELEGRAM_WEBHOOK_SECRET)" | curl -sS --config - ; echo )   # {"ok":true,…}
runuser -u www-data -- php "$R/backend/artisan" telegram:health; echo $?       # 0
curl -s -o /dev/null -w '%{http_code}\n' -X POST "https://hook.$D/telegram/webhook"   # 403
curl -s -o /dev/null -w '%{http_code}\n' -X POST "https://api.$D/telegram/webhook"    # 404
```

From here the bot answers people. *Back:* the same command with `deleteWebhook` and only its `url` line.

**B9. Checks.**

```bash
A="runuser -u www-data -- php $R/backend/artisan"
$A security:check; $A sources:check; $A sources:list
[[ $E == production ]] && $A launch:check
grep -qE "^SOURCES_ALLOW_STUB=['\"]?true" "$F" && $A sources:publish-stub-media   # placeholder photos of the demo listings
"$W/scripts/security/check-headers.sh" "$E"                    # with CSP_REPORT_ONLY=1 its CSP lines fail, no others
curl -sI "https://api.$D/call/x" | grep -iE '^HTTP|referrer-policy'      # 404, one no-referrer
curl -sI "https://$D/go/x?fbclid=probe" | grep -iE '^HTTP|location|referrer-policy' # 302 to https://t.me/<bot>, no-referrer
grep -cE '/call/|fbclid' /var/log/nginx/homi/*access.log       # 0 for lines written after B1
for p in /docs/api /docs/api.json /horizon; do curl -s -o /dev/null -w "$p %{http_code}\n" "https://api.$D$p"; done # 401 each
( set -a; . "$F"; set +a; "$W/scripts/security/scan-logs.sh" /var/log/nginx/homi )   # nothing found; older lines may show
tail -1 /var/log/nginx/homi/$([[ $E == staging ]] && echo staging-)api.access.log | cut -d' ' -f1 # open the app first: the address the Next server calls from
```

- The last address must be one of `TRUSTED_PROXIES`. If it is not, every sign-in shares one limit of 10 a minute: correct the key (php-fpm reads it at once) and run `systemctl restart $Q`.
- By hand: the Mini App inside Telegram on iOS, Android, Desktop and Web (it must open in the frame of `web.telegram.org`), a photo, the map, `/start` in the bot.

**B10. Staging only: enforce the CSP** after the look inside Telegram.

```bash
sed -i '/^CSP_REPORT_ONLY=/d' "$FA"; systemctl restart "$N-app"
"$W/scripts/security/check-headers.sh" staging                 # exit 0
```

**B11. [SHARED: MinIO host `31.220.104.38`] The media host.** Needs decision 2 for the photo proxies; the vhost alone can go in before. Copy `infra/$E/minio-host/nginx/$C`'s file and the template there first (`cdn.md` "Legacy photo proxies" has the commands, the check and the way back).

### C. Monitoring, after both environments (C3 earlier)

**C1. Tokens for homi-metrics** (app host). The value of `METRICS_TOKEN`, copied without being shown.

```bash
for x in staging:/var/www/staging.homi.uz production:/var/www/homi.uz; do
    ( umask 077; grep -m1 '^METRICS_TOKEN=' "${x#*:}/backend/.env" | cut -d= -f2- | tr -d "\"'\r" >"/root/.homi-secrets/metrics-${x%%:*}.token" )
done
systemctl start homi-metrics.service
grep homi_app_metrics_up /var/lib/prometheus/node-exporter/homi.prom                 # 1 for both
grep heartbeat /var/lib/prometheus/node-exporter/homi_app.prom                       # two times of this minute
curl -s localhost:9100/metrics | grep -E 'node_textfile_scrape_error|homi_app_metrics_up'   # 0; 1 and 1
```

*Back:* delete the token files; the script then skips the application's metrics.

**C2. [SHARED] Alert rules** (app host).

```bash
cp -a /etc/prometheus/rules/homi.yml "$B/"
promtool check rules "$W/infra/production/monitoring/app-host/homi.yml"              # SUCCESS
install -m 0644 "$W/infra/production/monitoring/app-host/homi.yml" /etc/prometheus/rules/homi.yml
promtool check config /etc/prometheus/prometheus.yml && systemctl reload prometheus
```

*Back:* the file from `$B`, check, reload.

**C3. [SHARED] The probe of the Mini App** (MinIO host). Its `/` answers a redirect since B6, and before B6 there is no `/ru`: change each environment's line right after **its** B6 and not earlier, or `HomiEndpointDown` fires. The silence in `monitoring.md` "Change" covers the minutes between.

```bash
cp -a /etc/prometheus/prometheus.yml /root/.homi-backups/prometheus.yml.wave1
sed -i -E 's#^( *- https://app\.staging\.homi\.uz/)$#\1ru#' /etc/prometheus/prometheus.yml   # after staging's B6
sed -i -E 's#^( *- https://app\.homi\.uz/)$#\1ru#' /etc/prometheus/prometheus.yml            # after production's B6
grep -n 'app\..*homi.uz' /etc/prometheus/prometheus.yml                              # each deployed one ends in /ru
promtool check config /etc/prometheus/prometheus.yml && systemctl reload prometheus
```

**C4. Commit the server copies.** `cd /etc/nginx && svn status sites-available/homi`, then `svn commit` of that path only, on both hosts (credentials of the hosts' owner). Remove `/root/homi-launch`. Keep `$B`: it holds two `.env` files (`0700`), delete it once both environments have run for a week.

## Checks after a deploy

`homi-deploy` runs all of these. It reaches nginx on `127.0.0.1` with `curl --resolve`, so the checks do not depend on DNS. `homi-deploy <env> --dry-run` runs them on their own. From outside, use the same URLs.

| Check | Expected |
|---|---|
| `systemctl is-active horizon-homi homi-next-landing homi-next-app homi-next-arm` | four times `active` |
| `systemctl is-active homi-schedule.timer` | `active` (a warning, not a failure, while it is not enabled) |
| `runuser -u www-data -- php artisan horizon:status` | `Horizon is running.` |
| `curl -sI https://api.homi.uz/up` and `https://hook.homi.uz/up` | `200`, HTTP/2, `strict-transport-security` present |
| `curl -sI https://hook.homi.uz/` | `404` (only the webhook group is exposed) |
| `curl -sI https://homi.uz/ https://arm.homi.uz/` | `200`; `arm` carries `x-robots-tag: noindex, nofollow` |
| `curl -sI https://app.homi.uz/` | `307` to `https://app.homi.uz/ru` (without the language cookie); `/ru` is `200` and its `<html>` carries `data-dpl-id="<commit>"` |
| `ss -ltn` | Next ports bound to `127.0.0.1` only |
| `nginx -t` before every reload | `syntax is ok` |

## Server files: nginx, units, the deploy script

1. Edit the copy in `infra/production/` (or `infra/staging/`) in a PR. The development track reviews it.
2. After the merge, copy the file to its server path from the table above: `sites-available/homi/`, `/etc/systemd/system/`, `/etc/php/8.6/fpm/pool.d/`, `/etc/logrotate.d/`, or for the script `install -m 0755 /var/www/homi.uz/infra/production/bin/homi-deploy /usr/local/sbin/homi-deploy`.
3. Reload:
   - nginx: `nginx -t && systemctl reload nginx`;
   - units: `systemctl daemon-reload && systemctl restart <unit>`;
   - FPM pools: `php-fpm8.6 -t && systemctl reload php8.6-fpm` (shared with the other projects).
4. `cd /etc/nginx && svn add <file> && svn commit -m "homi: …" sites-available/homi` (needs the SVN credentials of the host's owner).

`homi-deploy` prints a `WARNING … differs` line for every server copy that no longer matches the checkout it deployed.

## Scheduler

`homi-schedule.timer` and `homi-staging-schedule.timer` start one `php artisan schedule:run` a minute (`backend/routes/console.php`). Output: `journalctl -u homi-schedule`. What is due when: `runuser -u www-data -- php artisan schedule:list`.

- **No overlap.** systemd starts no second run while one is active. A run longer than a minute therefore skips the minutes it covers. The daily commands stand 5 to 20 minutes apart (03:30 – 05:20 Asia/Tashkent), so one is lost for that day only if the run before it lasts longer than that; it runs the next day.
- **A run is ended after 30 minutes.** `HomiSchedulerStale` reports a missing heartbeat after 5 minutes (`monitoring.md`).
- **Deploys** stop the timer and start it again (above). To pause it by hand: `systemctl stop homi-schedule.timer`; `disable` it if a deploy must not start it.

## Dashboards (Telescope, Horizon, API reference)

- **URLs.** `https://api.homi.uz/telescope` and `https://api.homi.uz/horizon`. The API reference, `https://api.homi.uz/docs/api` and `/docs/api.json`, stands behind the same password. Staging uses the same paths on `api.staging.homi.uz`. Pulse is not covered here.
- **Access.** HTTP basic auth in the api vhost. The user is `homi`.
  - Each environment has its own password in `/root/.homi-secrets/dashboards-<env>.password` on the app host (0600).
  - Read it in your own terminal over ssh, never through a chat or a log.
  - nginx checks it against `/etc/homi/dashboards-<env>.htpasswd` (`root:www-data`, 0640, SHA-512 crypt). It reads that file on every request, so a new password needs no reload.
- **How it is enforced.** Only the dashboards' location block passes `HOMI_DASHBOARD_USER` (`$remote_user`) to PHP-FPM.
  - The gates `viewTelescope` and `viewHorizon` allow only a request that carries it (`backend/app/Http/DashboardAccess.php`). A request that bypasses that block, such as `/index.php/telescope`, gets 403.
  - Never set `HOMI_DASHBOARD_USER` in `.env`: dotenv copies `.env` keys into `$_SERVER`, which would open the dashboards to everyone.
- **What is recorded.** Both `.env` files set `TELESCOPE_RECORD_ALL=true` while HOMI is in development (the developer's decision of 2026-11-13).
  - That covers requests, queries, jobs, logs, commands, cache and Redis.
  - `/up`, `/horizon*` and Telescope's own requests are not recorded (`config/telescope.php` `ignore_paths`).
  - Set it to `false` before real user traffic, because entries then carry personal data. php-fpm picks the change up on the next request; Horizon picks it up after `horizon:terminate`.
- **Retention: 24 hours.** `homi-telescope-prune.timer` runs `telescope:prune --hours=24` every hour, as `www-data`, for both environments. The Laravel scheduler prunes at 48 hours too; the timer keeps the stricter limit.
- **New password.** Write a new password into the env's file (`umask 077; openssl rand -hex 16 > …password`).
  - Then rewrite the htpasswd: `printf 'homi:%s\n' "$(openssl passwd -6 -stdin < …password)" > /etc/homi/dashboards-<env>.htpasswd`.
  - The file keeps its owner and mode.

## PostgreSQL extensions (DB host `5.45.127.98`)

The DB host runs PostgreSQL **18.7** (pgdg, Debian 13; upgraded from 18.6 on 2026-11-13), cluster `18/main`. It is shared with another product's `kc_db` (ADR-0011). It is reached only through the app host: `ssh root@159.253.19.121 'ssh root@5.45.127.98 …'`.

| Database | Extensions (2026-11-13) |
|---|---|
| `homi_staging_db` | `plpgsql`, **`postgis 3.7.0`** (DEC-09, created by `postgres`) |
| `homi_db` | `plpgsql`. PostGIS is added in step B4 of "First deploy of Wave 1", which needs its own go |
| `kc_db`, `postgres` | `plpgsql` only, unchanged |

- **Packages.** `postgresql-18-postgis-3` and `-scripts` `3.7.0+dfsg-1.pgdg13+2` plus 48 libraries (GDAL 3.13, PROJ 9.9, GEOS 3.15, SFCGAL 2.3, …). The install log is in `/root/postgis-install-20261113.log` on the DB host.
- **Upgrade PostgreSQL and PostGIS together.** A pgdg PostGIS build is linked against the PostgreSQL minor current at build time.
  - The `+2` build needs `heap_datum_check`, which first appears in 18.7. Under 18.6, `CREATE EXTENSION` failed with `undefined symbol: heap_datum_check` (AM-48, `production-notes.md` §17).
  - Upgrade `postgresql-18` together with `postgresql-18-postgis-3`, and never the PostGIS package alone.
  - A minor upgrade restarts the cluster for every database on the host. It took about 3 s on 2026-11-13.
  - Automatic upgrades do not touch these packages: `apt-daily-upgrade.timer` is masked, and unattended-upgrades only takes Debian origins.
- **Who creates the extension.** On the server `pg_available_extension_versions` shows `trusted = f`, `superuser = t`.
  - `postgres` creates PostGIS once per database: `sudo -u postgres psql -d <db> -c 'CREATE EXTENSION IF NOT EXISTS postgis;'`.
  - The application roles cannot create it, so HOMI migrations use `CREATE EXTENSION IF NOT EXISTS postgis` (a no-op once it exists). For `migrate:fresh`, Laravel's Postgres schema builder keeps `spatial_ref_sys`.
- **Check.** As the application role: `select postgis_full_version();` and a geography query, for example `ST_Distance` between two `SRID=4326` points.
- **Local machines.** Homebrew `postgis` 3.7.0 for `postgresql@18` is the same PostGIS version as the server.
- **Backups.** Dumps contain `CREATE EXTENSION postgis` and the `spatial_ref_sys` data entry.
  - The restore drill as `postgres` works unchanged.
  - An in-place restore as the application role needs a filtered list (`backup-recovery.md` "Restore", item 3).

## Rollback

- Code: `homi-deploy <env> --ref <commit>`. The previous good commits are in `/var/lib/homi-deploy/<env>.history`, and a failed run prints the last one. Afterwards a plain `homi-deploy <env>` returns to the tip of `main`. Migrations are not rolled back without a decision (`parallel-work.md` §3); the plan warns when the target lacks migrations that already ran.
- A vhost: remove its symlink in `sites-enabled/`, `nginx -t`, reload. Certificates may stay.
- A unit: `systemctl disable --now <unit>`.
- An FPM pool: point the vhosts at another socket first, then remove the file from `pool.d/`, `php-fpm8.6 -t`, reload.
- Dashboards:
  - `TELESCOPE_RECORD_ALL=false` in `.env` stops the full recording;
  - the previous api vhost from `/root/.homi-backups/` plus `nginx -t` and a reload removes the basic auth block. The dashboards are then closed again: the gates still need `HOMI_DASHBOARD_USER`;
  - `systemctl disable --now homi-telescope-prune.timer` stops the pruning.
- Everything HOMI on the host: the three Next units, Horizon and the scheduler's timer disabled, the five symlinks removed, `/var/www/homi.uz` left in place; the DNS still points at the host, so pages answer 404/502 from nginx until re-enabled.
