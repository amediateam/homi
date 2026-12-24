# Media storage and CDN (staging and production)

Purpose: where HOMI's media lives on staging and production, how it is delivered, and how to check, purge, rotate or roll it back. The production track owns this file; the development track reads it (`docs/handoff/parallel-work.md` §1). Locally there is no MinIO: media sits on disk behind `https://cdn.homi.loc` (ADR-0012). History and evidence: `docs/ai/reports/production-notes.md` §14.

## Overview

| | Production | Staging |
|---|---|---|
| Public media URL (`MEDIA_PUBLIC_URL`) | `https://cdn.homi.uz` | `https://cdn.staging.homi.uz` |
| Buckets (public / private / tmp) | `homi-public` / `homi-private` / `homi-tmp` | `homi-staging-public` / `homi-staging-private` / `homi-staging-tmp` |
| MinIO user and policy | `homi-app`, `homi-app-rw` | `homi-staging-app`, `homi-staging-app-rw` |
| Secret of that user | `/root/.homi-secrets/s3-app-production.secret` on the app host (0600) | `/root/.homi-secrets/s3-app-staging.secret` |
| CDN vhost | `/etc/nginx/sites-available/homi/cdn.homi.conf` on `31.220.104.38` | `…/homi/cdn.staging.homi.conf` |
| TLS | Let's Encrypt ECDSA, webroot `/var/www/certbot` on the MinIO host, renewed by its certbot timer; first expiry 2027-02-11 | same |

- **MinIO.** It runs on the MinIO host `31.220.104.38` (ADR-0011). The host is shared with other projects. Version `RELEASE.2025-09-07`, single node, single disk (`/data/minio` on `/`). The S3 endpoint is `https://s3.hc.uz` (path-style, region `us-east-1`).
- **Application writes.** The application writes through the S3 API as its environment's user.
- **Browser reads.** Browsers read public media through the CDN vhost.
- **Private media.** Private media is read only through presigned `temporaryUrl`s on `s3.hc.uz`, valid for 10 minutes (`MEDIA_TEMPORARY_URL_MINUTES`).
- **Browser uploads.** Browsers upload with a presigned `PUT` to `s3.hc.uz/<tmp bucket>/uploads/<user id>/…`. The `register` call then validates and re-encodes the file into an original (`PresignController`). MinIO's CORS is global on that host (`cors_allow_origin=*`), so nothing per bucket is needed.

Reviewed copies of every file: `infra/production/minio-host/` and `infra/staging/minio-host/` (nginx vhost, user policy, anonymous policy). They are kept out of `infra/<env>/nginx/` on purpose: `homi-deploy`'s drift check compares that folder with the app host.

## Bucket rules

| Bucket | Versioning | Lifecycle (ILM) | Anonymous access | Quota |
|---|---|---|---|---|
| `*-public` | on | noncurrent versions expire after **30 days**; expired delete markers are removed | `s3:GetObject` only (no listing), from `*-public-anonymous.json` | none |
| `*-private` | on | the same as public | none | none |
| `*-tmp` | off | current objects expire after **1 day** | none | none |

The developer decided this on 2026-11-13:
- **No quotas.** The disk is the limit, and `HomiMinioDiskLow` / `HomiMinioDiskCritical` alert in the HOMI chat (`monitoring.md`).
- **Versioning for 30 days.** A deleted or overwritten object in public or private can be restored for 30 days, which also covers a wrong delete through the API (KI-25). A restore: `mcli ls --versions s3hc/<bucket>/<key>`, then `mcli cp --version-id <id> s3hc/<bucket>/<key> s3hc/<bucket>/<key>`.

The user policies (`homi-app-rw`, `homi-staging-app-rw`) allow, on the environment's three buckets only, `GetBucketLocation`, `ListBucket` and `ListBucketMultipartUploads`, plus `GetObject`, `PutObject`, `DeleteObject`, `AbortMultipartUpload` and `ListMultipartUploadParts` on their objects. Neither user can reach the other environment, `homi-backups` or any other project's bucket, and neither can create buckets (tested 2026-11-13).

Each public bucket holds `_probe/ok.txt` (3 bytes, `ok\n`). It is the external probe's target, so do not delete it.

## Application settings

The keys are in each environment's `backend/.env`, and their values are not secret except the key itself:

| Key | Production | Staging |
|---|---|---|
| `MEDIA_PUBLIC_DISK` / `MEDIA_PRIVATE_DISK` / `MEDIA_TMP_DISK` | `s3_public` / `s3_private` / `s3_tmp` | same |
| `AWS_ACCESS_KEY_ID` | `homi-app` | `homi-staging-app` |
| `AWS_SECRET_ACCESS_KEY` | the secret file above (48 hex characters) | the staging secret file |
| `AWS_DEFAULT_REGION`, `AWS_ENDPOINT`, `AWS_USE_PATH_STYLE_ENDPOINT` | `us-east-1`, `https://s3.hc.uz`, `true` | same |
| `MEDIA_PUBLIC_BUCKET` / `MEDIA_PRIVATE_BUCKET` / `MEDIA_TMP_BUCKET` | `homi-public` / `homi-private` / `homi-tmp` | `homi-staging-*` |
| `MEDIA_PUBLIC_URL` | `https://cdn.homi.uz` | `https://cdn.staging.homi.uz` |

There is no config cache (`bootstrap/cache/config.php` does not exist), so php-fpm reads a changed `.env` on the next request. Horizon keeps its configuration until it restarts: after a change run `sudo -u www-data php artisan horizon:terminate` in that `backend/`. systemd starts the new master.

## What the CDN vhost does

- `/originals/…` and `/derived/…`: content-addressed keys (`config/media.php`), `Cache-Control: public, max-age=31536000, immutable`, edge cache 30 days in the host's shared `s3_cache` zone.
- `/tiles/…`: the basemap file ("Basemap file" below): byte ranges straight from MinIO, no edge cache, CORS for the Mini App's origin only, `public, max-age=31536000, immutable`.
- Any other key in the public bucket: `public, max-age=3600`, edge cache 1 hour.
- `/_probe/ok.txt`: `no-store` and never cached, so the probe reaches MinIO every time.
- A missing key (MinIO answers 404, or 403 when the request is not covered by the policy) becomes a plain nginx 404 with `max-age=60`, so no MinIO XML reaches the client. `/` is a 404.
- Only `GET` and `HEAD` are allowed; anything else is a 404.
- Query strings are not forwarded and not part of the cache key (no cache busting, no `?versionId` or other S3 sub-resources). The cache key carries the host, because the zone is shared with other tenants.
- `/minio/…` → 403. The private and tmp buckets are not reachable through this vhost.
- Every response carries the host's security headers (HSTS preload, `nosniff`, `X-Frame-Options DENY`, …). Staging also adds `X-Robots-Tag: noindex, nofollow`, like every `*.staging.homi.uz` host.
- `/lm/…` and `/ls/<id>.webp`: photos of the legacy product, once their file is installed (next section). Until then both are 404.
- Logs: `/var/log/nginx/homi/cdn{,.staging}.{access,error}.log`, without query strings (the query of `/lm/` is a signature), rotated by the host's `/etc/logrotate.d/nginx-vhosts.conf`, whose pattern `/var/log/nginx/*/*.log` covers every tenant. The logs hold IP addresses, so they may stay 14 days at most: check its `rotate` and `maxage`. HOMI installs no file of its own there, because logrotate refuses a log named twice. If it keeps more than 14 days, the owner of the host decides.

## Legacy photo proxies

The browser never sees a legacy host: the API rewrites photo addresses to HOMI's media host, which fetches and caches them for at most 24 hours.

| Address | From | Key in `backend/.env` | Specification |
|---|---|---|---|
| `https://<cdn host>/lm/<path>?<signature>` | `https://<host of LEGACY_API_URL>/media/<path>` | `LEGACY_MEDIA_PUBLIC_URL=https://<cdn host>/lm` | WP-42 |
| `https://<cdn host>/ls/<id>.webp` | `https://<host of LEGACY_LANDING_URL>/img/snap/<id>.webp` | `LEGACY_LANDING_MEDIA_PUBLIC_URL=https://<cdn host>/ls` | WP-60 |

The locations are in `infra/production/minio-host/nginx/snippets/homi-legacy-photos.conf.template`, one template for both environments. It is a template because the repository does not name the legacy hosts a server uses: they are those of its `.env`. The CDN vhost includes the rendered copy if it exists.

Install, on the MinIO host. **Shared with other projects:** `nginx -t` before the reload. Copy the environment's CDN vhost and the template to `/root/homi-launch/` first, and type the two hosts without `https://`.

```bash
E=staging; V=cdn.staging.homi.conf; H=cdn.staging.homi.uz        # production: E=production; V=cdn.homi.conf; H=cdn.homi.uz
API_HOST=…; LANDING_HOST=…
RESOLVER=$(awk '/^nameserver/ { print ($2 ~ /:/ ? "[" $2 "]" : $2); exit }' /etc/resolv.conf)
L=/root/homi-launch; A=/etc/nginx/sites-available/homi; T=/etc/nginx/snippets; P=homi-legacy-photos-$E.conf
sed -e "s/__LEGACY_API_HOST__/$API_HOST/g" -e "s/__LEGACY_LANDING_HOST__/$LANDING_HOST/g" -e "s/__RESOLVER__/$RESOLVER/g" -e '/^#/d' \
    "$L/homi-legacy-photos.conf.template" >"$L/$P"
B=/root/.homi-backups/$(date +%Y%m%d-%H%M%S)-photos
if nginx -t && [[ -s $L/$V && -s $L/$P ]] && ! grep -nE '__|https:///|https://https|…' "$L/$P" \
  && mkdir -p "$B" && cp -a "$A/$V" "$B/" && { [[ ! -e $T/$P ]] || cp -a "$T/$P" "$B/"; }; then
  cp "$L/$V" "$A/$V" && cp "$L/$P" "$T/$P" && nginx -t && systemctl reload nginx && echo "INSTALLED $V" || {
    cp -a "$B/$V" "$A/$V"; if [[ -e $B/$P ]]; then cp -a "$B/$P" "$T/$P"; else rm -f "$T/$P"; fi; echo "RESTORED $V"; nginx -t; }
else echo "NOT INSTALLED, nothing was changed: nginx, a copied file, a host name or the backup is wrong"; fi
```

If it says `RESTORED`, nginx still runs with the old configuration, and the last `nginx -t` must pass: a failing file would block every project on this host. `nginx -t` does not find a wrong legacy host, because both names are resolved per request. So check with real addresses:

```bash
curl -sI "https://$H/_probe/ok.txt" | head -1                    # 200: the bucket still answers
curl -sI "https://$H/ls/no-such.webp" | head -1                  # 404
curl -sI "https://$H/lm/" | grep -iE '^HTTP|x-robots-tag'        # noindex; a 502 means that the API host does not resolve or answer
curl -sI "<a photo_url of an answer of the API>" | grep -iE '^HTTP|content-type|x-robots-tag|set-cookie'  # 200, an image, noindex, no cookie
```

Only the photo of the last line proves the API host. No reload is needed when a legacy host moves, and one that stops resolving breaks its own photos only. Install again if the host's DNS server (`/etc/resolv.conf`) changes. *Back:* restore the vhost from `$B`, and the file in `snippets/` too, or remove it if `$B` has none; `nginx -t`, reload.

## Basemap file

The Mini App draws its map from one file of HOMI's own, `https://<cdn host>/tiles/uzbekistan-<date>.pmtiles` (about 0.7 GB), instead of the public OpenStreetMap tile server. The browser reads byte ranges of it. What the file covers, its licence and the credit: `scripts/maps/README.md`.

- **One file per environment**, the same bytes in both public buckets. Each vhost then allows one origin, and staging tries a new file before production has it. It costs 0.7 GB more.
- **No edge cache.** MinIO is on the same host and disk, so a cache would be a second copy in the zone shared with other tenants. Without the `slice` module it would also fetch the whole file for the first range. If the file ever moves to another host, `slice` is the way.
- **CORS.** MinIO answers every origin; the vhost hides that and names only the Mini App of its environment. The PMTiles reader needs `ETag` and `Content-Range`, so both are exposed. New browsers send `Range` without asking; for older ones the vhost answers the preflight with 204. This holds for the CDN address only. The same public object can also be read through `https://s3.hc.uz/<bucket>/tiles/…`, where MinIO allows every origin and the rate limit of `/tiles/` does not apply, so another site can still use the file (concluded from `production-notes.md` §14, not tried with this file). Closing that means changing the shared `s3.hc` vhost or MinIO's global CORS: a decision of the host's owner.
- **The name is the version.** The file is cached for a year, so a name never gets other bytes. Anyone may download the file.

### Put a file in place

1. **Build**, on your own machine, from a checkout. Protomaps keeps about one week of builds; a wrong date prints the newest ones.

   ```bash
   scripts/maps/build-map.sh --date 20261224 --dry-run          # about 717 MB
   scripts/maps/build-map.sh --date 20261224 --out ~/homi-maps  # note the sha256
   ```

2. **Vhosts first** (MinIO host, both environments, once). **Shared with other projects.** Without the new vhost `/tiles/` falls into the general location, which would copy the whole file into the shared cache. Copy both reviewed vhosts to `/root/homi-launch/`, then run this for staging, do the checks below, and repeat it for production. It installs the vhost only: the snippet of the legacy photos stays as it is.

   ```bash
   V=cdn.staging.homi.conf                                        # production: V=cdn.homi.conf
   nginx -t                                                       # must pass before you change anything, or stop
   grep -n proxy_max_temp_file_size /etc/nginx/snippets/proxy-buffers-minio.conf   # must print nothing, see below
   diff "/etc/nginx/sites-available/homi/$V" "/root/homi-launch/$V"   # only changes you know; no difference: installed already, go on
   B=/root/.homi-backups/$(date +%Y%m%d-%H%M%S)-tiles; mkdir -p "$B" && cp -a "/etc/nginx/sites-available/homi/$V" "$B/" \
     && cp "/root/homi-launch/$V" "/etc/nginx/sites-available/homi/$V"      # no backup, no copy
   nginx -t && systemctl reload nginx || { cp -a "$B/$V" "/etc/nginx/sites-available/homi/$V"; echo "RESTORED $V"; nginx -t; }
   ```

   - **If the `grep` prints a line,** the snippet sets the directive already, and nginx refuses it twice in one location. Delete the `proxy_max_temp_file_size` line of `/tiles/` from the copy in `/root/homi-launch/` before the `cp`, and from the repository.
   - **If it says `RESTORED`,** nginx still runs with the old configuration, and the last `nginx -t` must pass. Never leave a failing file there: every reload on this host starts with `nginx -t`, the one after a certificate renewal too, so all projects would be stuck, and nginx would not start after a reboot.
   - **Check:** `curl -sI https://<cdn host>/_probe/ok.txt` is 200, a photo still opens, and `curl -s -D - -X OPTIONS https://<cdn host>/tiles/x` is 204 with the Mini App's address in `access-control-allow-origin`: the new location answers. Then `svn commit` ("Not covered").

3. **Upload** to staging. The admin alias `s3hc` is on the MinIO host.

   ```bash
   M=uzbekistan-20261224.pmtiles                                  # on both machines
   scp ~/homi-maps/$M root@31.220.104.38:/root/                   # from your machine; the rest on the MinIO host
   df -h /data/minio                                              # twice the size free: the copy here and the object
   mcli stat s3hc/homi-staging-public/tiles/$M                    # must not exist
   mcli cp /root/$M s3hc/homi-staging-public/tiles/$M
   mcli cat s3hc/homi-staging-public/tiles/$M | sha256sum         # the sha256 of step 1
   rm /root/$M
   ```

   Production, after staging has been looked at (step 6), gets the same object: `mcli cp s3hc/homi-staging-public/tiles/$M s3hc/homi-public/tiles/$M`, then the same `sha256sum`.

4. **Check** from anywhere. Staging: `H=cdn.staging.homi.uz; O=https://app.staging.homi.uz`. Production: `H=cdn.homi.uz; O=https://app.homi.uz`.

   ```bash
   M=uzbekistan-20261224.pmtiles; U=https://$H/tiles/$M
   curl -s -D - -o /dev/null -r 0-16383 -H "Origin: $O" -H 'Accept-Encoding: gzip' "$U"
   # 206; content-length: 16384; content-range: bytes 0-16383/<size>; etag without W/; one access-control-allow-origin: $O;
   # access-control-expose-headers with Content-Range and ETag; one cache-control with immutable;
   # no content-encoding, no access-control-allow-credentials
   curl -s -r 0-6 "$U"; echo                                                                # PMTiles
   curl -s -D - -o /dev/null -r 0-6 -H 'Origin: https://foreign.example' "$U" | grep -i allow-origin   # still $O, never the foreign one
   curl -s -D - -o /dev/null -X OPTIONS -H "Origin: $O" -H 'Access-Control-Request-Method: GET' \
        -H 'Access-Control-Request-Headers: range' "$U"                                      # 204, allow-headers with Range
   curl -s -o /dev/null -w '%{http_code}\n' -X POST "$U"                                     # 404
   curl -sI "https://$H/tiles/" | head -1                                                   # 404: no listing
   curl -sI "https://$H/tiles/no-such.pmtiles" | grep -iE '^HTTP|cache-control'             # 404, max-age=60
   ```

5. **Switch**, on the app host, with the names and helpers of `deployment.md` (A5, B0). Two things must be true first: the deployed release knows `MAP_TILES_URL` (`backend/config/maps.php` exists), and `source.reference` is on the `legacy` driver (`php artisan sources:list`). The stub driver always answers `null`, so an environment that still runs on stubs can take steps 1 to 4 but not this one and the next. The CSP comes first: without the origin in it the browser refuses the file and the app stays on the raster.

   ```bash
   env_set "$FA" CSP_TILE_HOSTS "https://tile.openstreetmap.org,https://$C"   # OpenStreetMap stays: the fallback and the way back need it
   systemctl restart "$N-app"
   curl -sI "https://app.$D/ru" | grep -ci "connect-src [^;]*https://$C"      # 1
   env_set "$F" MAP_TILES_URL "https://$C/tiles/uzbekistan-20261224.pmtiles"
   curl -s "https://api.$D/api/v1/reference" | grep -oE '"(tiles_url|source)":[^,}]*'   # the address, and "legacy"
   ```

   `null` with `"stub"`: the driver, not the value. `null` with `"legacy"`: an older release, or a value that is not accepted (then the log says `maps.tiles.invalid`).

   The API needs no restart and has no key for the CSP. The app keeps reference data for about ten minutes, an hour at most; a second `systemctl restart "$N-app"` shows the new address at once. An open Mini App keeps the old one until it is opened again. Then add `https://<cdn host>` to the `connect-src` line of the Mini App in `docs/security/headers.<env>.txt`.

6. **Look at the app** inside Telegram, on a phone and on Desktop:
   - the credit reads «© OpenStreetMap · Protomaps»; «© OpenStreetMap» alone means the app fell back to the raster (look for `map_tiles_failed` in the error reports);
   - the map of Tashkent, Samarkand and Nukus, close (streets, houses) and far (the whole country), in the light and the dark theme;
   - names in Russian, Uzbek and English. The file has no `name:uz`: Uzbek shows the local name, which is Latin in most places. A place without a Russian or English name shows the local one too;
   - the same with `?map=leaflet` (the choice is remembered; `?map=auto` forgets it), in lite mode, and the small map of a listing;
   - in the browser's network panel: requests to `/tiles/` are 206, and none goes to `tile.openstreetmap.org`.

### Update the map

Every few months, or when new streets are missing. Build from a new date, then steps 3 to 6, staging first. Leave the previous file for at least one day, because open Mini Apps still read it (one that loses it falls back to the raster). Then delete it with its versions: a plain delete would keep the 0.7 GB for 30 days.

```bash
mcli ls s3hc/homi-public/tiles/                                                   # on the MinIO host
curl -s https://api.homi.uz/api/v1/reference | grep -o '"tiles_url":[^,}]*'       # not the one you delete; null proves nothing
grep '^MAP_TILES_URL=' /var/www/homi.uz/backend/.env                              # on the app host: not the one you delete either
mcli rm --versions --force s3hc/homi-public/tiles/uzbekistan-<old date>.pmtiles   # the full name, never the folder
```

Staging: `homi-staging-public`, `api.staging.homi.uz` and `/var/www/staging.homi.uz`. The media buckets have no backup, and Protomaps drops old builds: keep the file in use on your own machine too, or build a new one.

### Go back

- **To the previous file,** while it is still there: `MAP_TILES_URL` with its name.
- **To the OpenStreetMap raster:** `sed -i 's/^MAP_TILES_URL=.*/MAP_TILES_URL=/' "$F"; grep '^MAP_TILES_URL=' "$F"` (nothing after the `=`; `env_set` refuses an empty value), then `systemctl restart "$N-app"`. `CSP_TILE_HOSTS` stays as it is. The public tile server is not meant for the traffic of a launched product, so this is a stopgap.
- **To the previous vhost:** first go back to the raster, then remove the file from the bucket (`mcli rm s3hc/<bucket>/tiles/<file>`; the version stays for 30 days). Open Mini Apps still ask for it, and the old vhost would copy it into the shared cache. Then, on the MinIO host, `cp -a` the vhost from its `/root/.homi-backups/<time>-tiles/` to `/etc/nginx/sites-available/homi/`, `nginx -t`, reload, `svn commit`.

## Checks

From anywhere:

```bash
curl -sI https://cdn.homi.uz/_probe/ok.txt          # 200, cache-control: no-store
curl -sI https://cdn.staging.homi.uz/_probe/ok.txt  # 200, x-robots-tag: noindex, nofollow
```

On the MinIO host:

```bash
mcli ls s3hc | grep homi                     # 6 media buckets + homi-backups
mcli du s3hc/homi-public s3hc/homi-private s3hc/homi-tmp
mcli ilm rule ls s3hc/homi-public            # 30-day noncurrent rule + delete-marker rule
mcli anonymous get-json s3hc/homi-public     # GetObject on homi-public/* only
mcli admin user info s3hc homi-app           # policy homi-app-rw
```

As the application user, on the app host (the alias comes from the environment, so nothing is written to `~/.mcli`):

```bash
export MC_HOST_homiapp="https://homi-app:$(cat /root/.homi-secrets/s3-app-production.secret)@s3.hc.uz"
mcli ls homiapp/homi-public/      # works
mcli ls homiapp/homi-backups/     # Access Denied
```

The external probes and the disk alerts are described in `docs/infrastructure/monitoring.md`.

## Purge one object from the edge cache

The edge cache keeps an immutable object for 30 days, even after it was deleted in MinIO. To drop one entry, run this on the MinIO host. `<key>` is the path without the leading slash:

```bash
H=cdn.homi.uz; K='originals/<sha256>.jpg'
k=$(printf '%s' "https$H/$K" | md5sum | cut -d' ' -f1)
rm -f "/var/cache/nginx/s3_cache/${k: -1}/${k: -3:2}/$k"
```

A request that is already being served can still get the old file once, because the worker holds the file open. That happened once on 2026-11-13, and the next request got the 404.

## Rotate the application secret

1. On the app host: `umask 077; openssl rand -hex 24 > /root/.homi-secrets/s3-app-<env>.secret`.
2. Pipe it to the MinIO host, so it never appears in a chat or a log:
   ```bash
   ssh root@159.253.19.121 'cat /root/.homi-secrets/s3-app-<env>.secret' \
     | ssh root@31.220.104.38 'read -r s; mcli admin user add s3hc <user> "$s" >/dev/null && echo updated'
   ```
3. On the app host, write it into the environment's `.env` with `sed -i "s|^AWS_SECRET_ACCESS_KEY=.*|AWS_SECRET_ACCESS_KEY=$(cat …secret)|"`, then run `horizon:terminate` (see "Application settings").

## DNS

- `cdn.homi.uz` and `cdn.staging.homi.uz` are explicit A records → `31.220.104.38`; every other HOMI name points at the app host `159.253.19.121`.
- **Pitfall (AM-46).** Until 2026-11-13 the staging names had no records of their own: `*.homi.uz` covered them.
  - The explicit `cdn.staging.homi.uz` record made `staging.homi.uz` an existing, empty node. A wildcard does not apply below an existing node (RFC 4592).
  - So `staging.homi.uz` answered with no address, and `app.`, `api.`, `arm.` and `hook.staging.homi.uz` answered NXDOMAIN.
  - **The fix, the same day.** Every staging name now has its own explicit A record → `159.253.19.121`: `staging`, `app.staging`, `api.staging`, `arm.staging` and `hook.staging`.
  - **There is no `*.staging` wildcard**, so a new staging subdomain needs its own record.
  - The zone's negative TTL is 3600 s, so resolvers can keep a cached NXDOMAIN for up to an hour after a fix. The external probes came back about 2 h after the first failure (`production-notes.md` §14 item 7).
- The developer owns DNS (panel of fastdns24 / fastvps).

## Not covered

- **No backup of the media buckets.** `homi-backup` copies the databases and `storage/app` only.
  - Versioning protects against a delete for 30 days. It does not protect against losing the single MinIO disk or host.
  - This is the open "second off-host copy" item (`production-notes.md` "Resume here").
- **Presigned `PUT` does not bind the content type.** The URL signs only the `Host` header, so a client can upload any `Content-Type`. `register` reads the bytes, validates the image and re-encodes it, so the stored original is safe. A note for the development track.
- **SVN on the MinIO host.** `/etc/nginx` there is an SVN working copy (`file:///var/repository/server.uz`). `sites-available/homi/` was committed as r76 on 2026-11-13. A change to these vhosts needs its own `svn commit sites-available/homi` with only that path, because the host's working copy holds other tenants' uncommitted changes. The symlinks in `sites-enabled/` are not versioned on that host.

## Rollback

1. **Application, both environments.** Restore the previous values of the 11 keys with `sed -i`:
   - `MEDIA_PUBLIC_DISK=public`, `MEDIA_PRIVATE_DISK=local`, `MEDIA_TMP_DISK=tmp`;
   - `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_ENDPOINT` and the three `MEDIA_*_BUCKET` keys empty;
   - region `us-east-1`, path style `true`.
   - Then run `horizon:terminate`.
   - Media written to MinIO in the meantime is then no longer reachable through the application.
2. **CDN vhosts.** Remove the two symlinks in `/etc/nginx/sites-enabled/`, run `nginx -t` and reload. `certbot delete --cert-name cdn.homi.uz` and `--cert-name cdn.staging.homi.uz` remove the certificates.
3. **MinIO.** Remove buckets and users only with the developer's go, because that deletes media.
   - Commands: `mcli rb --force s3hc/<bucket>`, `mcli admin user remove s3hc <user>`, `mcli admin policy remove s3hc <policy>`.
4. **Monitoring.** Restore `/root/.homi-backups/20261113/{prometheus.yml,homi.rules.yml}.bak-20261113b-homi` on the MinIO host, run `promtool check config`, then `systemctl reload prometheus`.
