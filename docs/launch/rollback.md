# Rollback and switches (WP-71)

What the person on duty does when HOMI misbehaves after the launch, on production (the same on staging, with its own paths). Symptom, command, how to check, how to undo. Written on 2026-12-24. Names and options of the commands were checked with `php artisan help` and in the code. The owner rows of 3.8, `access:block` and the row of `BOT_RICH_CARDS` follow the code of #285 and #288, which is on `main`, and hold once it is deployed. **Nothing here was run on a server.**

When personal data or a secret leaks, use [the incident note](../security/incident.md) first.

## 1. Before you start

- A server action needs the approval that `CLAUDE.md` asks for. Until the launch the development track runs the switches, production included (DEC-146); one person is on duty (DEC-143).
- Run Artisan in `/var/www/homi.uz/backend` (staging: `/var/www/staging.homi.uz/backend`) as `runuser -u www-data -- php artisan …`. The commands below leave that prefix out.
- **"Change the env"** below always means both steps: edit the key in `backend/.env`, then `systemctl restart horizon-homi` (staging: `horizon-homi-staging`). The API reads the file at the next request. Horizon reads it only at its start. Check: `php artisan horizon:status`.
- An Artisan command reads the file itself. It shows the new value even when Horizon still works with the old one.
- `--by=` takes at most 64 characters, `--reason=` at most 255. They are stored: no personal data. A `<user>` is HOMI's internal id, never a Telegram id.
- `llm:feature` takes **no** `--by` or `--reason` and leaves no audit row. An env change leaves none either. Write the time, your name and the reason into [the watch log](watch-log.md) by hand.
- Look before you switch, and write down what you saw. That is the state you return to.

## 2. Symptom → step

| What you see | Go to |
|---|---|
| The feed or a card says "could not load"; `503 source_unavailable` | [3.1](#31-listings-do-not-load) |
| One method answers wrong data, or a wrong default was deployed | [3.2](#32-move-one-method-to-another-driver) |
| Users get duplicate, wrong or too many messages | [3.3](#33-stop-the-bots-outgoing-messages) |
| Radars match the wrong listings | [3.4](#34-stop-the-radars) |
| Saving a radar breaks | [3.5](#35-close-the-creation-of-radars) |
| The language model answers nonsense, fails or costs too much | [3.6](#36-stop-or-change-the-language-model) |
| A broadcast with a mistake is on its way | [3.7](#37-stop-a-broadcast) |
| An owner's listing shows what it must not | [3.8](#38-owner-listings-and-the-cabinet) |
| A listing is reported as a scam | [3.14](#314-a-listing-is-reported-as-a-scam) |
| The bot or `HomiContactQuotaExceeded` says that an account passed the limit of phone number requests | [3.10](#310-the-bot-is-silent-or-must-be-silent), "A single user" |
| Cards of the `rich` style look wrong or do not arrive | [3.13](#313-the-rich-card-of-the-bot) |
| The landing shows no numbers, or old ones | [3.9](#39-the-landings-numbers) |
| The bot is silent | [3.10](#310-the-bot-is-silent-or-must-be-silent) |
| Everything is wrong, or you do not know the path | [3.11](#311-close-the-service-for-users) |
| It started with a deploy | [3.12](#312-a-bad-release) |

## 3. Steps

### 3.1 Listings do not load

**There is no switch that helps while legacy is down.** No listing method has a `native` driver, so `sources:set <feature> native` is refused for them; only `source.reference` and `source.cities` have one (WP-96).

1. `php artisan legacy:ping`. It prints the outcome and the milliseconds; exit 1 means legacy does not answer well.
2. `php artisan sources:list` and `php artisan sources:check`. If a feature has no usable driver, go to 3.2.
3. If legacy slows HOMI down (`429`, log line "Legacy asked HOMI to slow down."): change the env, `LEGACY_RATE_PER_SECOND` below its present value (blank = 5).
4. Tell the product owner, who tells the operator.

What users see meanwhile:

| Part | Behaviour |
|---|---|
| Mini App | "could not load"; favourites, settings and radars themselves stay |
| Reference data and cities | the last good answer, up to 24 hours |
| Bot | the text `bot.common.source_unavailable` |
| New matches | none: the matcher does not poll while the breaker is open |
| Matches already found | a card that needs legacy is tried 5 times in about 36 minutes, **then given up** (`source_unavailable`). It is not sent later |
| Landing | see 3.9 |

**Demo data for real users is an emergency only.** `SOURCES_ALLOW_STUB=true` lets `sources:set <feature> stub` through and shows demo listings with their marker. It needs the product owner's decision and a row in section 8 of [the go record](go-record.md).

### 3.2 Move one method to another driver

Takes effect at the next request and the next job. No deploy, no restart.

1. `php artisan sources:list`: feature, capability, default, stored rule, bound drivers. **Copy the present rule.**
2. Change it for the smallest group that helps:

   | For | Command |
   |---|---|
   | named users | `php artisan sources:set <feature> <driver> --user=<id> --by=<name> --reason=<text>` (repeat `--user`) |
   | a share of users | `php artisan sources:set <feature> <driver> --share=<0-100> --by=<name> --reason=<text>` |
   | everyone | `php artisan sources:set <feature> <driver> --by=<name> --reason=<text>` |

   It prints `<feature>: <old rule> → <new rule> (audit row N).` and writes to `source_flag_changes`. A named user wins over the share, the share over everyone.
3. Check: `php artisan sources:list`, `php artisan sources:check`, then call the method and read `meta.source`.
4. Undo:

   | To take back | Command |
   |---|---|
   | named users | `php artisan sources:reset <feature> --user=<id> --by=<name> --reason=<text>` |
   | the share | `php artisan sources:reset <feature> --share --by=<name> --reason=<text>` |
   | everyone | `sources:set` with the old driver from step 1 |

Refused by `sources:set`: an unknown feature; a driver other than `stub`, `legacy`, `native`; a driver that is not bound; `stub` while `SOURCES_ALLOW_STUB=false`; a share outside 0 to 100; no `--by` or no `--reason`.

**Do not use `sources:reset <feature> --all`, or `sources:reset <feature>` without an option, to repair a method.** Both bring back the default, and the default of every feature is `stub` today (`backend/config/sources.php`). With stubs refused no driver would be left: the command changes nothing, exits 1 and names the `sources:set` to use; `--force` resets all the same, and the method answers `503`. With stubs allowed the reset passes and users see demo listings. The last line of every reset says which driver answers everyone now. This ends when `feat/wp-48-server-defaults` is merged and deployed, after the soak: the default on staging and production is then `legacy`, and a reset is a safe way back from a wrong `sources:set`. Rewrite this paragraph then.

A wrong default that was deployed: override it at once with `sources:set`, then revert its pull request and deploy.

### 3.3 Stop the bot's outgoing messages

1. `php artisan delivery:pause on --by=<name> --reason=<text>` → "Delivery is paused." At once, no restart. Without both options nothing changes. Each `on` and `off` leaves a row in `operator_actions` (`delivery.pause`, `delivery.resume`).
2. Check: `php artisan delivery:pause status` says since when and by whom. After an hour the alert `HomiDeliveryPaused` reminds of a pause nobody lifted. As a hint, where the metrics are collected: `telegram_send_deferred_total` grows with the cause `paused`.
3. Undo: `php artisan delivery:pause off --by=<name> --reason=<text>` → "Delivery is enabled."

| Held | Not held |
|---|---|
| radar cards and digests, edits of withdrawn cards, broadcasts, the cabinet's notices | replies to users, the support bot, the starter list after a radar is saved (`backend/app/Jobs/Telegram/SendStarterList.php` does not ask the pause) |

The "sample card" of the settings is refused during the pause, not sent later.

**A pause loses messages if it lasts.** After the times below they are not sent:

| Message | Kept for |
|---|---|
| A notice of the cabinet: a request to an owner, an answer to a seeker | 6 hours from its dispatch |
| A message of a broadcast, an edit of a withdrawn card | 1 day |
| A radar card | 36 hours from the match (`expired`) |
| A running broadcast | it sets itself to paused after about 10 minutes (log `broadcast_stalled`); continue it with `telegram:broadcast resume` |

The pause is an entry of the cache. **`cache:clear` or a flush of Redis lifts it**, without an audit row. Check the status again after either.

### 3.4 Stop the radars

1. Change the env: `RADAR_MATCHING_ENABLED=false`.
2. Check: `php artisan radar:status` → "Radar matching is off (RADAR_MATCHING_ENABLED)." and the rows that wait.
3. Undo: `true` again, restart Horizon, `radar:status`.

This stops the search for matches **and** the delivery of those already found. Rows that wait expire 36 hours after the match. After a long stop a radar reads at most the 3 newest pages, so listings older than that are not matched later.

### 3.5 Close the creation of radars

1. Change the env: `RADAR_CREATION_ENABLED=false`. **Switch 3.4 off with it**, or radars that users no longer see keep delivering.
2. Check: `GET /api/v1/reference` answers `radars_enabled: false`. The Mini App follows when its copy expires, normally within about ten minutes.
3. Undo: `true` for both, restart Horizon.

Meanwhile writes answer `403 radars_disabled`, the lists are empty, the bot says "soon", also to free text and voice. Stored radars are kept and come back.

### 3.6 Stop or change the language model

| To | Do | Check | Undo |
|---|---|---|---|
| stop free text **and** voice | `php artisan llm:feature query-parsing off` | `php artisan llm:feature query-parsing status` | `… query-parsing on`, only if it was on before |
| stop voice only | `php artisan llm:feature voice-queries off` | `php artisan llm:feature voice-queries status` | `… voice-queries on`, only if it was on before |
| stop every call | change the env: `AI_DEFAULT_PROVIDER` empty | `php artisan launch:check`, row 10 only: it names the provider and the model | the old value |
| change the provider | change the env: `AI_DEFAULT_PROVIDER`, `AI_TEXT_MODEL`, for voice `AI_TRANSCRIPTION_PROVIDER` and `AI_TRANSCRIPTION_MODEL`, the provider's key, and its name in `BRAND_LLM_VENDOR` | the same row; one phrase to the bot from a test account | the old values |

The feature switches print `query-parsing: off.` or `voice-queries: off.` and act at once. Users then get the "not understood" reply. A changed provider also changes the landing's privacy page: `NEXT_PUBLIC_LLM_VENDOR` and `NEXT_PUBLIC_TRANSCRIPTION_VENDOR` need a rebuild (`homi-deploy production --full`).

### 3.7 Stop a broadcast

1. `php artisan telegram:broadcast pause <id> --by=<name>`. Faster than the env.
2. Check: `php artisan telegram:broadcast status <id>`.
3. Undo: `php artisan telegram:broadcast resume <id> --by=<name>`.

For all broadcasts: `TELEGRAM_BROADCAST_ENABLED=false` (the default) with a Horizon restart. `confirm` and `resume` are then refused, and a running broadcast pauses at its next message. Messages already sent stay with the users.

### 3.8 Owner listings and the cabinet

| To | Do | Check | Undo |
|---|---|---|---|
| take one listing out | `php artisan owner:hold <listing> --by=<name>` | the listing is gone from the feed, its card answers `404` | `php artisan owner:release <listing> --by=<name>`. Refused while the owner is blocked: `access:unblock` first |
| take one listing out for good | `php artisan owner:withdraw <listing> --by=<name> --reason=<text>` | the card answers `404` | `php artisan owner:restore <listing> --by=<name> --reason=<text>`, until the content is purged. It asks first, and without a terminal the answer is no. Refused for a blocked owner, a denied number, or a number an earlier release also took down with `delivery:withdraw` |
| see what waits for a decision | `php artisan owner:holds`, then `php artisan owner:show <listing>`: the reasons, the counts behind an automatic hold and every step | | read only |
| refuse an owner's number and take out every listing with it | `php artisan owner:deny-phone <listing> --by=<name> --reason=<text>`. It says how many listings and asks first; without a terminal it needs `--force` | the listings answer `404` | `php artisan owner:allow-phone <listing> --by=<name> --reason=<text>`. It brings nothing back by itself: it names the listings for `owner:restore` and the drafts for `owner:release` |
| take **every** owner listing out of the feed, map, radars and bot | change the env: `OWNER_LISTINGS_PUBLIC=false` | a known card answers `404` | `true`, restart Horizon. Blank also means on |
| refuse new drafts, edits, photos and publishing | change the env: `OWNER_CABINET_ENABLED=false` | `GET /api/v1/reference` answers `owner_enabled: false` | `true`, restart Horizon |

The `--reason` of `owner:withdraw` takes at most 32 characters. A listing that was on hold when it was withdrawn comes back on hold: release it after that. `delivery:withdraw` is for the listings of legacy: it refuses an owner listing (number 10000000 and up, or a number merged with one), writes nothing and prints the two commands above. A takedown an earlier release made with it has no way back: `owner:restore` refuses such a listing.

A release also settles the votes on that listing, so it is in the feed again, and takes the realtor mark off the owner's number, for every listing with it (DEC-135). To take a mark off while no listing of the owner is held: hold one of them, then release it.

The third switch leaves published listings in the feed; owners can still pause, remove and mark them let, and answer requests. Use the second one too when the listings themselves are the problem.

The relay of requests to legacy has no switch yet, because it is not built (WP-87). It belongs to the launch (DEC-139): its switch, `LEGACY_RELAY_ENABLED`, gets its row here with the package.

### 3.9 The landing's numbers

1. `php artisan landing:refresh`. Exit 1 and "No usable copy of …" name the missing file.
2. `php artisan sources:list`: `source.landing.live` and `source.landing.pins`.
3. Look at the page again after a few minutes: the landing keeps its own copy for one to five minutes.

HOMI keeps serving the last good files for up to 24 hours (log `landing.serving_stale`). After that the counter and the pins disappear, **but the savings block and the sample message show example numbers**, because `dev039NoPlaceholderNumbers` is off in `frontend/landing/lib/flags.ts`. That flag is part of the build: changing it needs a pull request and a deploy.

### 3.10 The bot is silent, or must be silent

**Silent:**

1. `php artisan telegram:health`. It names what failed: the token, the address, the update types, the last error, the waiting updates.
2. `php artisan horizon:status`. Not running: `systemctl restart horizon-homi`.
3. Never register the webhook of production from a developer machine.

**Must be silent** (last resort): the production track removes the webhook.

- No Artisan command does it: `php artisan telegram:webhook` refuses on staging and production. The command for the servers, with its way back, is step B8 of "First deploy of Wave 1" in [deployment](../infrastructure/deployment.md), not run yet.
- Write down the time. Telegram keeps updates only for a limited time.
- Check after the webhook is back: `php artisan telegram:health` exits 0.

A single user: `php artisan access:block <user> --by=<name> --reason=<text>`; back with `access:unblock`. The block also puts the public listings of that owner on hold and closes his open phone windows. If it stops halfway, run it again: it holds what is left. `access:unblock` releases none of them and prints their numbers; release each with `owner:release`.

The id of that user: `php artisan user:find <number of an owner listing or ULID of a contact request>`, or `php artisan user:find --stdin`, which reads a Telegram id. It tells whose account it is, not who is writing to you.

### 3.11 Close the service for users

1. Change the env: `ACCESS_PAUSED=true`. Users of the Mini App see the no-access screen; team accounts pass. A team account is a user with `users.is_team`, set by `php artisan access:team <user> --by=<name> --reason=<text>` (back: `--remove`), before the pause or during it. `ACCESS_OWNER_TELEGRAM_IDS` is not that list: it lets people in while `ACCESS_MODE` is `private` or `invite`, or past a full limit of seats, and does not pass the pause.
2. Check: open the Mini App from an account that is not in the team.
3. Undo: remove the key or set `false`, restart Horizon.

**The bot does not follow this switch.** It keeps answering everybody it has not blocked. Radar cards of users without access wait and expire after 36 hours. Reference data, the landing and the webhook keep answering. For full silence add 3.3.

`ACCESS_MODE` (`private`, `invite`, `open`) narrows who may enter. It is not faster than the pause.

### 3.12 A bad release

1. `homi-deploy production --ref <commit>`. The last good commits are in `/var/lib/homi-deploy/production.history`. Going back to a commit older than WP-96, first run `php artisan sources:list`: if `source.reference` or `source.cities` is on `native`, move it to another driver (3.2). The stored rule outlives the code, and the older code answers `503` for it. After the rollback run `php artisan sources:check`.
2. Check: `homi-deploy production --dry-run` runs the health checks; then `php artisan launch:check`. Read each `FAIL` against the last run before the deploy: some rows depend on legacy and Telegram, not on the release.
3. Forward again: `homi-deploy production` returns to `main`.

Migrations are not rolled back: a bad migration is repaired with a new one ([deployment](../infrastructure/deployment.md#rollback)).

### 3.13 The rich card of the bot

1. Change the env: `BOT_RICH_CARDS=false`, and restart Horizon.
2. Check: `GET /api/v1/reference` answers `rich_cards_enabled: false`. The Mini App hides the choice when its copy expires, normally within about ten minutes.
3. Undo: `true`, restart Horizon.

Users who chose the style get the ordinary card, and their choice is kept. Cards already sent stay as they are. The switch is off by default and stays off until the pass on real devices.

### 3.14 A listing is reported as a scam

A `fraud` report of a listing below 10000000 changes nothing by itself: somebody has to look. Enough of them put an owner listing (number 10000000 and up) on hold.

1. `php artisan reports:list --reason=fraud`: one row per listing with the number of voters, the times, whether HOMI has taken it down, and a link. `--days=30` looks further back; without `--reason` it shows every kind of report.
2. Open the link and judge the listing yourself. One report proves nothing.
3. Take it out. A number below 10000000: `php artisan delivery:withdraw <number> --by=<name> --reason=<text>`, back with `--restore`. A number from 10000000: `owner:hold` or `owner:withdraw` of [3.8](#38-owner-listings-and-the-cabinet), never `delivery:withdraw`.
4. Check: its card answers `404`, and `reports:list` shows `yes`, or `on hold`, under "Taken down".

A listing you found harmless stays in the list until its reports leave the window: nothing marks a report as read. Only the reports that had put an owner listing on hold leave it, with `owner:release`.

## 4. What needs a deploy

- A fault in native code or in a handler of the bot: no flag covers them.
- A behaviour flag: `bot.devNNN` in `backend/config/bot.php`, `frontend/app/lib/flags.ts`, `frontend/landing/lib/flags.ts`. None is read from the env.
- Any `NEXT_PUBLIC_` value.

## 5. What a rollback never touches

Users, settings, favourites, history, radars, the list of delivered cards and the action log are HOMI's own tables. No driver switch changes them.

## 6. Drills

Three rehearsals on **staging**, before the launch. Each must take effect within a minute and be undone. Nobody has run them: the times are empty.

Before each drill read the state (`sources:list`, `delivery:pause status`, `llm:feature query-parsing status`), and end on exactly that state. The language model is off by default: then the drill is `on`, then `off`.

| # | Drill | State before | Started (UTC) | In effect after | Undone (UTC) | State after | Who |
|---|---|---|---|---|---|---|---|
| 1 | `sources:set <feature> <driver> --user=<id> …`, then `sources:reset <feature> --user=<id> …` | | | | | | |
| 2 | `delivery:pause on --by=<name> --reason=<text>`, then `off` with both | | | | | | |
| 3 | `llm:feature query-parsing off`, then `on` | | | | | | |

Drill 1 needs a method behind the sign-in, such as `source.listings.count`, and the internal id of a test account. When everyone is on `legacy` already and stubs are refused, no second driver is left to move to: the drill then shows the command, the rule and the audit row, not a change of `meta.source`.

The audit rows of drill 1, read from the database of the server:

```sql
select feature, old_rule, new_rule, actor, reason, created_at from source_flag_changes order by id desc limit 10;
```
