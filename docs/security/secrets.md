# Secrets inventory (WP-70)

Names only. **Never write a value into this file**, into a chat, a log, a commit or an issue. Written on 2026-12-24 from `backend/config/`, `backend/.env.example` and `docs/infrastructure/`. No server was opened for it.

- Each environment has its own values. Staging and production share none.
- `php artisan security:check` checks presence, length and shape on a host and prints names only.
- Names that are public in a browser are in `docs/security/public-env.md`, not here.
- "Not documented" in the last column means that no file of this repository describes the rotation. That is work to do, not a hint to improvise.
- After any change of `backend/.env`: php-fpm reads it on the next request, Horizon only after a restart (`docs/infrastructure/deployment.md`, "`.env` edits").

## Backend environment

| Secret | Env name | Used by | Rotation |
|---|---|---|---|
| Application key | `APP_KEY`; old keys in `APP_PREVIOUS_KEYS` (only in `backend/config/app.php`, not in `.env.example`) | Laravel's encryption and signed values; HMAC keys of some cache and log fingerprints | Planned only: put the old key into `APP_PREVIOUS_KEYS`. Steps: not documented |
| Database password | `DB_PASSWORD` (or inside `DB_URL`) | backend | Production track; not documented |
| Redis password | `REDIS_PASSWORD` (or inside `REDIS_URL`) | cache, queues, limiters, Horizon | Production track; not documented |
| Mail | `MAIL_USERNAME`, `MAIL_PASSWORD` | Laravel mail | Not documented |
| Object storage | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | media on MinIO; blank locally | `docs/infrastructure/cdn.md`, "Rotate the application secret" |
| Main bot token | `TELEGRAM_BOT_TOKEN` | every Bot API call; verifies `initData` | See "Bot token" below |
| Main webhook secret | `TELEGRAM_WEBHOOK_SECRET`; during a rotation also `TELEGRAM_WEBHOOK_SECRET_PREVIOUS` and `TELEGRAM_WEBHOOK_SECRET_ROTATED_AT` | the webhook's check of the sender | `docs/infrastructure/telegram-webhook.md`, "Secret rotation". The old one is accepted for 300 s |
| Support bot token | `TELEGRAM_SUPPORT_BOT_TOKEN` | the support bot (WP-59) | As the main token. A malformed token, or one with the main bot's id, stops the **whole** application: run `php artisan about` before reloading the workers (the same section) |
| Support webhook secret | `TELEGRAM_SUPPORT_WEBHOOK_SECRET`, with its own `_PREVIOUS` and `_ROTATED_AT` | the support webhook | As the main one (the same file, "Support bot") |
| Ledger key | `TELEGRAM_UPDATES_ENCRYPTION_KEY` | encrypts stored updates | The specification: after the ledger's retention (14 days). A new key makes stored rows unreadable, so the `telegram` queue must be empty |
| Phone pepper | `PHONE_HMAC_PEPPER` | HMAC of phone numbers | Never once hashes are stored (`docs/infrastructure/telegram-webhook.md`): verifications stop matching |
| Service key of legacy | `LEGACY_SERVICE_KEY` | the legacy source driver | By the operator of legacy; steps not documented. Blank: the legacy driver answers `503` |
| Author key | `AUTHOR_KEY_SECRET` | pseudonymous author keys: blocks, marks, votes, deny list | Never once keys are stored (`backend/config/contacts.php`) |
| Call-link signing key | `CALL_LINK_SIGNING_KEY`; during a rotation `CALL_LINK_SIGNING_KEY_PREVIOUS` | the token of `/call/{token}` | Move the old value to `_PREVIOUS` for at least eleven minutes, then blank it (`backend/.env.example`) |
| Erasure subject key | `ERASURE_SUBJECT_KEY` | HMAC of the erased person in the ledger | Never without a plan (`backend/config/erasure.php`): the replay after a restore and the block that survives an erasure stop finding people |
| Shown point key | `SHOWN_POINT_SECRET` | the shifted point of an owner listing | Never without a plan: every shown point moves, and the two positions together say more about the true one |
| Personal key of PostHog | `POSTHOG_PERSONAL_API_KEY` | deletes a person at PostHog on erasure | PostHog's console; steps not documented |
| Project key of PostHog | `POSTHOG_PROJECT_KEY` | sends events. Public by design: the browser holds the same kind of key | PostHog's console; steps not documented |
| Meta's access token | `META_CAPI_ACCESS_TOKEN` | the Conversions API (WP-63) | Not documented. `META_PIXEL_ID` and `META_TEST_EVENT_CODE` are identifiers, not keys |
| Language-model keys | the key of the provider in `AI_DEFAULT_PROVIDER` and `AI_TRANSCRIPTION_PROVIDER`, under the name `backend/config/ai.php` gives it | free text and voice (WP-55) | The provider's console. Remove the key of a provider that is no longer used. Restart Horizon after the change |
| Metrics token | `METRICS_TOKEN` | the scraper of `GET /api/internal/metrics` (new) | Production track; not documented. `METRICS_ALLOWED_IPS` is not a secret, but both must be set |
| Reverb | `REVERB_APP_KEY`, `REVERB_APP_SECRET` | broadcasting; no event class broadcasts today | Not documented |

`backend/config/ai.php` lists the packages' providers with one key name each, for example `GEMINI_API_KEY`, `OPENAI_API_KEY`, `ANTHROPIC_API_KEY`. The repository chooses none, so only the chosen provider's key belongs on a server.

### Read by the configuration, not in `.env.example`

These come with Laravel and its packages. No code of HOMI needs them today. If one is ever set on a server, it is a secret and belongs in the table above.

`LOG_SLACK_WEBHOOK_URL`, `SLACK_BOT_USER_OAUTH_TOKEN`, `POSTMARK_API_KEY`, `RESEND_API_KEY`, `MEILISEARCH_KEY`, `ALGOLIA_SECRET`, `TYPESENSE_API_KEY`, `MEMCACHED_PASSWORD`, `PUSHER_APP_SECRET`, `ABLY_KEY`.

## Bot token

What the documents say, and what the code does:

1. **The order.** The specification gives: revoke in BotFather, write the new token, run `setWebhook`. `setWebhook` on a server is the command of step B8 of "First deploy of Wave 1" in `docs/infrastructure/deployment.md`; `php artisan telegram:webhook` refuses to run on staging and production.
2. **The queue.** Rotate only with the `telegram` queue drained (`docs/infrastructure/telegram-webhook.md`, "Secret rotation"). In an incident this cannot always be kept: jobs left behind may end as `failed` with the reason `unknown_bot`.
3. **Sessions do not end.** The specification says that "every session ends". The code differs: a session is a Sanctum token that lives 24 hours (`backend/app/Services/Identity/TokenIssuer.php`) and does not depend on the bot token. Only launch values signed with the old token stop working. After a leak, end the sessions once the new token is in place: `php artisan security:end-sessions --reason=<text>` deletes every session token of the Mini App and leaves other tokens (a collector's) alone.
4. **Check.** `php artisan telegram:health` and `php artisan telegram:health --bot=support`.

## On the servers, outside `.env`

| Secret | Where | Rotation |
|---|---|---|
| Password of the dashboards (Telescope, Horizon) | app host, `/root/.homi-secrets/dashboards-<env>.password` and `/etc/homi/dashboards-<env>.htpasswd` | `docs/infrastructure/deployment.md`, "Dashboards", "New password" |
| Secret of the MinIO user for media | app host, `/root/.homi-secrets/s3-app-<env>.secret`; the same value as `AWS_SECRET_ACCESS_KEY` | `docs/infrastructure/cdn.md` |
| Secret of the MinIO user for backups | app host, `/root/.homi-secrets/backup-s3.secret` | `docs/infrastructure/backup-recovery.md`, "Rotate the MinIO secret" |
| Password of the staging database | app host, `/root/.homi-secrets/staging-db.password` (`infra/staging/README.md`) | Not documented |
| Token of the alert bot | in the Alertmanager configuration of the monitoring hosts (`docs/infrastructure/monitoring.md`) | Not documented |
| Deploy key and root ssh keys | app host (`docs/ai/reports/production-notes.md`) | Not documented |

`backend/.env` is not in the backups (`docs/infrastructure/backup-recovery.md`). After the loss of a host the values come from the password manager. `ERASURE_SUBJECT_KEY`, `AUTHOR_KEY_SECRET`, `PHONE_HMAC_PEPPER` and `SHOWN_POINT_SECRET` cannot be made again, so check that all four are there.

## Not built

`LEGACY_RELAY_ID_KEY`, `LEGACY_RELAY_CALLBACK_SECRET` and its `_PREVIOUS` are in the specification for WP-87. No code reads them.

## Found while writing

- `App\Logging\RedactSecrets` removes the configured secret values from log lines, the keys of `APP_PREVIOUS_KEYS` included. The `emergency` channel and Telescope's log watcher are outside it.
- `php artisan security:check` reads the mail, storage and Reverb secrets while their driver is in use: a mailer that needs one, an `s3` disk, `BROADCAST_CONNECTION=reverb`.
- The specification's table does not have: the support bot's token and webhook secret, the call-link signing key, Meta's access token, mail, object storage, Reverb, and everything outside `.env`.
