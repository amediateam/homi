# Incident note (WP-70)

What to switch off first when personal data or a secret leaks, or when HOMI does harm. Written on 2026-12-24. The names and options of the commands were checked against `php artisan list` and `--help`, except `security:end-sessions`, which was written later and has only its tests (`backend/tests/Feature/Security/EndSessionsCommandTest.php`). **No step was rehearsed on a server.**

Actions on staging and production need the approval that `CLAUDE.md` asks for.

## 1. Who is told

| Whom | Who it is | When |
|---|---|---|
| Incident lead | the head of HOMITECH, who is also the one person on duty (DEC-141, DEC-143) | at once |
| Product owner | the same person (DEC-141) | at once |
| Operator of legacy | told by the head of HOMITECH | when the service key or legacy data is involved |
| Users and authorities | the head of HOMITECH, as incident lead, decides whether, when and how | when personal data may have left HOMI, after that decision |

This repository is public: it names roles, no person and no contact.

Alerts go to a chat shared with another project (`docs/infrastructure/monitoring.md`). Write no personal data and no secret there.

## 2. Before you start

- Run Artisan in `/var/www/homi.uz/backend` (staging: `/var/www/staging.homi.uz/backend`) as `www-data`: `runuser -u www-data -- php artisan …`.
- **After every change of `backend/.env` restart Horizon**: `systemctl restart horizon-homi` (staging: `horizon-homi-staging`). The API reads the file on the next request; the queue workers do not.
- `--by=` and `--reason=` are stored or logged. Write no personal data into them.
- Write down the time of each step. Save the logs before you delete anything.

## 3. Switches, from the narrowest to the widest

| To stop | Do | What it does not do |
|---|---|---|
| One listing | `php artisan delivery:withdraw <number> --by=<name> --reason=<text>`; back with `--restore` | An owner listing (number 10000000 and up): the command refuses it, writes nothing and names the commands of the next row |
| One owner listing | `php artisan owner:hold <listing> --by=<name>`, or for good `php artisan owner:withdraw <listing> --by=<name> --reason=<text>`. Back: `owner:release` from the hold; `php artisan owner:restore <listing> --by=<name> --reason=<text>` from the withdrawal, until the content is purged | Neither way back works while the owner is blocked: `access:unblock` first. `owner:restore` also refuses a denied number and a number an earlier release took down with `delivery:withdraw` |
| One user | `php artisan access:block <user> --by=<name> --reason=<text>`; back: `access:unblock`. It also puts the public listings of that owner on hold and closes his phone windows | `access:unblock` releases no listing: it prints their numbers, release each with `owner:release`. The internal id: `php artisan user:find` (an owner listing, a contact request, or a Telegram id with `--stdin`) |
| One seeker's contact requests | `php artisan requests:block <user> --by=<name> --reason=<text>`; back: `requests:unblock` | |
| Radar cards, digests and broadcasts | `php artisan delivery:pause on --by=<name> --reason=<text>`; look: `delivery:pause status` (since when, by whom); back: `delivery:pause off` with the same two options | Replies of the bot and the support bot go on. The pause is a cache entry: **`cache:clear` lifts it**, without an audit row |
| One broadcast | `php artisan telegram:broadcast pause <id> --by=<name>` (`--by` is required); back: `resume <id> --by=<name>`; look: `status` | |
| The language model | `php artisan llm:feature query-parsing off` and `php artisan llm:feature voice-queries off`; back: `on` | |
| New radars; the radar polls | `RADAR_CREATION_ENABLED=false`; `RADAR_MATCHING_ENABLED=false` | The second also stops the delivery of matches already found; they expire 36 hours after the match |
| Meta ads | `META_ADS_ENABLED=false` | Stops new records and events, also those already in the queue. Stored clicks stay until their prune |
| Owner listings in the feed | `OWNER_LISTINGS_PUBLIC=false` | Blank means **on** |
| The owner cabinet's writes | `OWNER_CABINET_ENABLED=false` | Published listings stay public: use the row above too |
| One method's data source | `php artisan sources:set <feature> <driver> --by=<name> --reason=<text>`; names: `sources:list` | See the note below |
| Every session of the Mini App | `php artisan security:end-sessions --reason=<text>`; it asks first (`--force`: it does not) | Nothing keeps a user from signing in again: the Mini App does so by itself |
| The whole service for users | `ACCESS_PAUSED=true` | Team accounts still pass; `php artisan access:team <user> --by=<name> --reason=<text>` makes one, not `ACCESS_OWNER_TELEGRAM_IDS` ([rollback 3.11](../launch/rollback.md#311-close-the-service-for-users)). Reference data, the landing and the webhook keep answering |

**`sources:reset` is not an emergency stop.** `php artisan sources:reset <feature> --all --by=<name> --reason=<text>` empties the rule, so the default driver answers again. The default of every feature is `stub` (`backend/config/sources.php`). Where `SOURCES_ALLOW_STUB=false`, no driver would be left: the command changes nothing and names the `sources:set` to use, and `--force` leaves the method on `503`. Where stubs are allowed, users would see demo listings. Check with `sources:list` and `sources:check`.

## 4. Cases

### The bot token leaked

1. The owner of the bot revokes the token in BotFather. HOMI's bot is silent from then on.
2. Write the new token to `TELEGRAM_BOT_TOKEN`, restart Horizon, run `setWebhook` with the command of step B8 in `docs/infrastructure/deployment.md`.
3. Check: `php artisan telegram:health`. For the support bot: `TELEGRAM_SUPPORT_BOT_TOKEN`, first `php artisan about`, then `php artisan telegram:health --bot=support`.
4. **End the sessions:** `php artisan security:end-sessions --reason=<text>`. With the stolen token somebody could sign a launch value for any user and get a session, and a session lives up to 24 hours whatever happens to the bot token. Run it only after step 2: while HOMI still checks launches with the old token, a stolen one opens a new session. If step 2 has to wait, set `ACCESS_PAUSED=true` until then.
5. Look for messages that HOMI did not send. The Bot API gives no list of them.

### The webhook secret leaked

Rotate it (`docs/infrastructure/telegram-webhook.md`, "Secret rotation"). In an incident leave `TELEGRAM_WEBHOOK_SECRET_PREVIOUS` **blank**: the 300 seconds of grace would also accept the thief. Updates in flight get `403`, and Telegram sends them again.

### The service key of legacy leaked

1. The operator revokes it. Tell him first: only he can.
2. Until there is a new key, blank `LEGACY_SERVICE_KEY` and restart Horizon. The legacy driver answers `503`.
3. Write the new key, restart Horizon, run `php artisan sources:check`.

### Another secret leaked

`docs/security/secrets.md` names the rotation of each. Several say "not documented", and four must not be changed without a plan.

### Personal data left HOMI

1. Stop the path with section 3. If you do not know the path, set `ACCESS_PAUSED=true` and run `php artisan delivery:pause on --by=<name> --reason=<text>`.
2. If it is in logs or Telescope: set `TELESCOPE_ENABLED=false`, restart Horizon, keep a protected copy as evidence, then clean up. Telescope records every request while `TELESCOPE_RECORD_ALL=true`.
3. List what left, about whom and since when. `docs/legal/privacy-facts.md` says what HOMI holds and where it goes.
4. The head of HOMITECH, as incident lead, decides about users and authorities. This repository holds no answer on what the law requires and by when (section 6).

### A person asks for removal

- A user: the bot's `/privacy`, or `php artisan privacy:erase <user> --by=<name> --reason=<text>`.
- The author of a legacy listing: `php artisan delivery:withdraw <number> --by=<name> --reason=<text>`. The owner of a HOMI listing (number 10000000 and up): `php artisan owner:withdraw <listing> --by=<name> --reason=<text>`, a reason of at most 32 characters.
- An owner's number: `php artisan owner:deny-phone <listing> --by=<name> --reason=<text>`, or `--stdin` for a number typed in. It says how many listings it withdraws and asks first; without a terminal it needs `--force`. Back: `owner:allow-phone`, then `owner:restore` for each listing.

### A bad release

`homi-deploy <env> --ref <commit>`. The last good commits are in `/var/lib/homi-deploy/<env>.history`. Migrations are not rolled back (`docs/infrastructure/deployment.md`).

### Lost or damaged database

Follow `docs/infrastructure/backup-recovery.md`, "Restore". Then, **before users come back**, repeat the erasures made since the dump: `php artisan privacy:replay-erasures --since=<time of the dump, ISO 8601 with an offset>`. It needs the original `ERASURE_SUBJECT_KEY`. The dump is nightly, so up to a day is lost.

## 5. Afterwards

1. Lift the switches in the reverse order and check each: `delivery:pause status`, `sources:list`, `telegram:health`, `security:check`.
2. Write a report: what happened, since when, who was affected, what was done, what will change.
3. Add the missing alert or test, and correct this note.

## 6. Missing

- Somebody who stands in for the one person of section 1.
- The contacts of section 1, the operator of legacy included. They are to be written down outside this repository; where is not recorded yet.
- Whether and by when the law requires telling users and authorities. Nobody has answered it: a question for the head of HOMITECH, who can ask a lawyer.
- A rehearsal on staging (WP-70 asks for it).
- The pause of the sends lives in the cache only, so a cache flush in an incident starts the sends again. No alert tells of it: the gauge `delivery_paused_seconds` only falls back to 0.
