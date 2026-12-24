# WP-58 — Bot profile as code, action log, conversation tests, pass inside Telegram

| Field | Value |
| ----- | ----- |
| Stage | D |
| Status | WAITING: part A (#229) and part B (coverage and tests) built; step 10, the pass inside Telegram, waits for the deploy and the production gates of WP-57, WP-58 and WP-89 (L10) |
| Depends on | WP-52 … WP-57, WP-88, WP-89 (*added by the owner-cabinet plan*) |
| Size | about 2 200 changed lines, M; half of it is transcripts and fixtures |
| Behaviour reference | `04` §1 (identity table), §2 (rows BOT-001 … BOT-008), §4.2 (TXT-BOT-001 … TXT-BOT-005), §8 (BR-BOT-085, BR-BOT-086, BR-BOT-090); `11b` §2.1 (exit criteria of the bot milestone), §6.3; `25` §9 (rows "Bot" and "In Telegram"); task files KV-TG-056, KV-TG-061, KV-QA-009, KV-QA-003, KV-QA-022; the catalogue rule of WP-47 |
| Needs from the production track | (1) Set `TELEGRAM_SUPPORT_USERNAME` before the first run on staging and production (U8). After deploy, on staging and then production, set `TELEGRAM_PROFILE_SYNC_ALLOWED=true` in that environment's vault for the run only, and set it back to `false` right after (record both vault changes; V18). Run `php artisan telegram:profile diff`, then `php artisan telegram:profile sync --approved --by=<operator>`, then `diff` again (must exit 0). (2) In @BotFather, set the avatar, description picture, Main Mini App address (`https://app.staging.homi.uz/`, `https://app.homi.uz/`) and privacy policy address (the landing privacy page of WP-61). The two image files come from the product owner through the development track. (3) The developer who runs the pass needs the staging bot and the production bot to be reachable from four Telegram clients with their own accounts. (4) Proposed alerts (V20): an alert on `bot_callback` `outcome=stale` per user per hour above a threshold; a check for `contact_disclosed` rows that have no `Given` request for that seeker. |

## Goal

The bot looks like a finished product in every chat list — name, description, command menu, menu button — and that
profile is defined in the repository and applied by one command. Every interaction leaves an action-log entry
without texts. A coverage test proves that each of the 85 handlers (BOT-085, the sample card, since the intake of
legacy release `index-BnFvC-Ft.js`), 76 buttons and 88 texts of the legacy bot is exercised by a conversation test or
named as an exception, and the whole bot is walked through by hand inside
Telegram on staging and production.

## Scope

In:

- `telegram:profile dump|diff|sync` and the profile definition; the manual BotFather checklist.
- The bot's action-log events: the catalogue names and the single emitter.
- The coverage fixture and `BotCoverageTest`; transcripts that earlier packages left out; the injection and forgery
  corpus; the three-locale check; the assertion that no interim reply is left.
- The pass inside Telegram: its checklist document, the first full run, the evidence.
- The owner cabinet's bot side (WP-88, WP-89): the coverage fixture gains the six handler ids BOT-086 … BOT-091,
  whose transcripts cover BOT-086 … BOT-090; BOT-091 is named as an exception (a later broadcast). Its events (the
  callback actions `rq` and `mo`, the payloads `owner_new` and `owner_phone`) join the catalogue, and its signed lines
  join the pass document. These handlers have no observed legacy text, so their lines check behaviour, not parity
  (*added by the owner-cabinet plan*).

Out:

- The test kit itself: `UpdateFactory` and `FakeBotApi` (WP-50), the conversation runner and the transcript format
  (WP-51). The transcripts of each scenario (WP-52 … WP-57).
- The action log table, `ActionLogger`, retention, PostHog forwarding (WP-47).
- Per-chat command menus on a language switch (WP-52). The reset of menus an old bot left behind is not built:
  HOMI's bots have no predecessor.
- The Mini App pass on devices (WP-33) and the launch checklist (WP-71).

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | DEC-40 — HOMI's own bot and brand | The profile is HOMI's: the legacy name, description and bio are the source of the wording, every brand word comes from the brand layer of WP-51. All three bots (dev, staging, production) get the profile — production too, which the earlier plan left untouched |
| 2 | DEC-43, `25` §14 item 3 — full parity, signed checklist for every bot scenario | `BotCoverageTest` must print 84/84, 76/76, 88/88 with each exception named; the pass document collects the signed lines of WP-52 … WP-57 |
| 3 | DEC-36 | DEV-036 (`/ping` out of the command menu) is built behind `bot.dev036`, off: the menu has ten commands as in legacy |
| 4 | DEC-45, `25` §9 row "In Telegram" | The pass is run on staging and on production after the deploy, on iOS, Android, Desktop and Web, in ru, uz and en. There is no tunnel and no pass on a local bot |
| 5 | DEC-47, WP-47 | Bot events are written through `ActionLogger` with channel `Bot`, names prefixed `bot_`, properties from closed sets only |
| 6 | `25` §2 rule 7, SEC-REQ-047 | No event, dump file or test fixture holds a text a user typed, a phone, a name, a username, a Telegram id or the bot token |
| 7 | `docs/handoff/parallel-work.md` §7 | The development track never runs `sync` against the staging or the production bot; the command refuses without the switch that only the production track sets |

## Decided by the lead (2026-12-13)

This specification was written before WP-47 and WP-50 … WP-57, WP-88 and WP-89 were built. A Codex read-only pass
compared it with the code on `main` `42967b67`, and the lead read the current Bot API page: version 10.5,
2026-11-22. These decisions bind where they differ from the text below.

- **L1. Two PRs.**
  - **Part A**: steps 1–4, the profile and the action-log events.
  - **Part B**: steps 5–9, the coverage fixture and test, the missing `covers` and transcripts, the injection,
    forgery, locale, interim and radar-switch tests, and `docs/testing/bot-pass.md`.
  - **Separately**: the `.env.example` line is a separate shared-file PR. Step 10, the pass inside Telegram, follows
    the deploy and the production track's gates of WP-57 and WP-89 (radars on, the cabinet switch). It is not in
    either PR.
- **L2. The Bot API as read.**
  - The five getter and setter pairs exist on `TelegramBot`. The limits hold:
    - name 0–64;
    - description 0–512;
    - short description 0–120;
    - command 1–32, lowercase letters, digits and `_`;
    - command description 1–256;
    - at most 100 commands.
  - An empty `language_code` means every user without a dedicated value.
  - Bot API 10.5 adds `setMySettings`, which sets inline mode and joining groups; `getMe` reports both. The profile
    therefore includes `supports_inline_queries=false` and `can_join_groups=false`: `diff` reads them from `getMe`,
    and `sync` sets them with `setMySettings`. Add that method to the client and to `FakeBotApi`. BOT-008 and the
    groups line become `spec`.
  - `setMyProfilePhoto` exists, but the avatar file comes from the product owner later, so the avatar stays a manual
    BotFather line: BOT-009 is an `exception`, checked in the pass.
  - The description picture, the Main Mini App and the privacy link have no Bot API setter. They stay manual, so
    TXT-BOT-002 is an `exception`.
  - **What the fake is built from.** The lead's second read of the page gives `setMySettings`'s fifteen optional
    parameters, including `supports_inline_queries` and `can_join_groups` (Boolean); it returns `True`. `getMe`
    returns `BotFullInfo` with both fields required. The fake models only these two settings.
- **L3. Profile texts.**
  - No new copy in this package. Each language's description is the existing trilingual
    `profile.description`, and the default is the same text. Single-language descriptions wait for the product owner.
  - The name, short description and menu label are the existing localized keys. The menu button is one default
    `web_app` button with the `ru` label.
  - Lengths are checked before any call; a text over its limit fails the command before it writes.
  - `MiniAppUrl::home()` is null when the address is unset or invalid. Then `diff` and `sync` stop with a message and
    never write a `default` button over a `web_app` one.
- **L4. Sync guards, as the spec says.**
  - The new config keys:
    - `telegram.profile_sync_allowed`, from `TELEGRAM_PROFILE_SYNC_ALLOWED`, default false;
    - `telegram.profile_protected_usernames`, a list in config with no env, empty until the production track
      names the bots.
  - On `staging` or `production`, `sync` needs `--approved` and the switch.
  - Locally it refuses a protected username. `getMe` gives the identity, as `telegram:health` reads it.
  - `dump` writes no token.
  - Writes are spaced at least one second apart.
- **L5. Events.** `App\Telegram\Analytics\BotEvents` buffers per update, or per job, and writes once after the
  replies with `ActionLogger::recordMany($user, ActionChannel::Bot, …)`.
  - **Who owns the buffer.** It is bound to one user. It opens at the start of the update, or of the job, and is
    cleared in a `finally` whether or not it was written, so a long-lived Horizon worker never writes one job's
    leftovers under the next job's user.
    - Test: job A throws after buffering; job B in the same container writes only its own rows.
  - **The flush never changes the outcome.** A throw inside it is caught, logged by class only, and counted
    (`bot_events_write_failed_total`). The webhook still answers OK, and a delivery job writes after its outbox
    state is saved, so it is never failed or retried.
    - Test: `recordMany` throws; the update answers OK, the card is not sent again, and the outbox row stays
      delivered.
  - If the user row is gone (erased), the buffer is discarded. The erasure is a job since WP-89 (`EraseUserFromBot`).
    - Test: after the `dly` update, the job and the late-write sweep, no `bot_*` row of that user remains.
  - The names go into `config/analytics.php` `events` and `server_only`. A client cannot post them, and
    `ServerEvents` does not forward a server-only name to PostHog; they stay in the action log only.
    - The catalogue is not part of the API contract: no `openapi.json` or frontend change.
    - `ActionLoggerCatalogueTest`'s pinned `server_only` list is updated by this package.
  - The existing `contact_disclosed` path of WP-47 is unchanged; it writes before the reply, as built.
  - **Closed sets that differ from the table:**
    - `bot_callback.outcome`: `ok` when the router dispatches; `stale` when the router itself rejects the
      callback (codec failure, unknown action, `accepts()` false). A handler's own stale reply is not tracked.
    - The radar events' `via`: `wizard`, `query` (free text or voice: they are not told apart at save), `subs` (the
      radar screen) and `tip` (`FirstRadarTip`).
    - `bot_owner_verified.outcome`: the values of `OwnerOutcome`. `bot_owner_removed` has no property.
    - `bot_started.source`: the payload kinds, including `owner_new` and `owner_phone`.
  - **Added for the cabinet:** `bot_request_answered` with `answer` from the `rq` verbs.
  - **Not added:** moderation, erasure, broadcast and notice outcomes. They are staff actions or system work, and
    already have their audit rows and metrics. `mo` is seen as `bot_callback` `action=mo`.
  - **Emitters (real classes):**
    - `StartCommand`; `UpdateRouter`;
    - `SaveRadar`, `RadarEdit`, `RadarDelete`, `RadarStateActions`, `FirstRadarTip`;
    - `CardSender`; the `CardCallback` targets; `TelegramRadarSender`;
    - `LanguageSwitcher`;
    - `ContactMessage` with `OwnerVerificationService`; `OwnerRemoveCallback`;
    - `FoundPoll`;
    - `ParseUserQuery` and `TranscribeVoiceQuery`;
    - `RequestAnswerCallback`.
  - An architecture test (`BotAnalyticsTest`) allows `ActionLogger` only inside `BotEvents` under `app/Telegram`,
    `app/Services/Telegram`, `app/Services/Delivery`, `app/Jobs/Telegram` and `app/Jobs/Delivery`.
- **L6. Totals and exceptions.**
  - The universe is 91 handlers (BOT-001 … BOT-091, the cabinet's included), 76 buttons and 88 texts.
    `BotCoverageTest` prints `91/91 handlers, 76/76 buttons, 88/88 texts`.
  - **Exceptions, exactly five:**
    - BOT-009, the avatar (manual, L2);
    - BOT-035, the support bot's payload;
    - BOT-091, a later broadcast;
    - TXT-BOT-002, the description picture (manual);
    - TXT-BOT-088, the broadcast content.
  - **`spec`, not exceptions:**
    - BTN-047, which has its flag-on and flag-off tests;
    - BOT-084, `BroadcastTest`;
    - BOT-085, `CardSampleTest`;
    - BOT-025, the `PATCH /settings` menu sync;
    - BOT-057, the owner check of an own contact;
    - text and voice, whose WP-55 feature tests stand in for the transcripts the runner cannot fake.
- **L7. Fill `covers` before writing transcripts.** Where an existing transcript already asserts an id, part B adds
  the id to its `covers`; for example BOT-010 in `start.json` and `starter-tip.json`, the wizard buttons, and the
  poll buttons. A new transcript is written only where nothing asserts the id. Each new file joins the runner's
  pinned list. The three moderation transcripts keep empty `covers`: moderation has no legacy id.
- **L8. Interim.** `InterimHandler`, its `CommandFallback` branch and `bot.interim_commands` are deleted.
  `InterimListTest` asserts that the class and the key are gone. `interim.json` keeps its name.
- **L9. Radar switch.** `RadarSwitchSweepTest` covers the ten radar-marked registrations: `amount` counts once for
  `WizardNew` and once for `WizardEdit`. Known and accepted:
  - a forged or stale radar callback gets the stale alert before any `radar.soon`;
  - a conversation opened before the switch stays, unused, until it expires.
- **L10. The pass document.** `docs/testing/bot-pass.md` is new; WP-33's `wave-1-telegram-pass.md` stays its own.
  The pass waits for WP-57's and WP-89's production gates, recorded as its precondition.

## Part A fix round decided by the lead (2026-12-13)

Two Claude reviews of the Codex build (`6fcbf12e`, gate fixes `70309a7e`):
- security: no High or Medium; Low L-1 … L-5 and Info I-1 … I-4;
- specification: L2–L5 built; Medium findings on no-op emits, untested emitters, the `dly` test and the lead's
  wide exclusion.

These decisions bind the fix round.

**Flush and locking**
- **U1. The flush never waits long.**
  - It locks the user row with `->lock('for key share')`, as `RadarMatcher` does. It still conflicts with the
    erasure's `FOR UPDATE` and `DELETE`, but not with ordinary `UPDATE users` or the owner services' row locks.
  - On PostgreSQL the flush transaction first runs `SET LOCAL lock_timeout = '2s'`, so a timeout lands in the
    existing `catch` and is counted.
  - Test (`tests/Pgsql`): another connection holds `FOR UPDATE` on the user. The flush gives up within a few seconds,
    the update is still sealed `Done`, and the counter has risen.
- **U2. No flush inside a transaction.** When `DB::transactionLevel() > 0` at flush time, the buffer is discarded, the
  failure counter rises, and one log line `bot.events.in_transaction` is written with no context beyond the event
  count. A caller's transaction is never aborted by the flush. Document this on `scope()`.
- **U3. Nothing outside a scope.** `add()` with no open scope returns at once. Nothing is buffered, so a
  long-lived worker never accumulates rows. Write it down for part B: events emitted outside a scope are dropped by
  design. This affects `CardSampleSender` (API), `SendBotNotice`, and `LanguageSwitcher` called from the API.
- **U4. Erasure race on PostgreSQL.** A `tests/Pgsql` test with `concurrently()` runs it in both orders: the flush's
  transaction holds the user while `ErasureService::erase()` runs, and the reverse. In both, no `user_action_log` row
  of that user remains afterwards.

**Architecture test**
- **U5. `BotAnalyticsTest` closes the bypasses.**
  - **The bot directories** (`app/Telegram`, `app/Services/Telegram`, `app/Services/Delivery`, `app/Jobs/Telegram`,
    `app/Jobs/Delivery`, `app/Jobs/Radar`) must not use `ActionLogger`, `ActionLogEntry`, `EventIngest` or
    `ServerEvents`. The only exception is `App\Telegram\Analytics\BotEvents`, matched exactly, not by prefix.
  - **An app-wide rule** applies to every other class: `ActionLogger` and `ActionLogEntry` are used only by this
    explicit allowlist: `BotEvents`, `EventIngest`, `ServerEvents`, `RecordContactDisclosure`, `NoAccessController`,
    `ErasureService`, `PartitionManager`, and `ActionLogger` and `ActionLogEntry` themselves.
  - **A plain test** reads every PHP file under `app/` and fails on the string literal `user_action_log` or
    `Analytics\ActionLogger` outside the files of that allowlist and the migrations.

**Profile command**
- **U6. The environment guard is an allowlist.** `sync` writes without approval only when
  `app()->environment('local', 'testing')`. Every other `APP_ENV`, including `prod`, a typo or an empty value, needs
  `--approved` and `telegram.profile_sync_allowed`. The test dataset adds `prod`, and staging with the switch on but
  no `--approved`.
- **U7. An audit line for every sync.**
  - Outside local and testing, `sync` also requires `--by=<who>`.
  - Every successful or partial `sync` writes one log line `telegram.profile.synced` with: the bot username, `by`,
    the environment, the names of the settings changed (never their values), and whether it stopped partway.
- **U8. The support contact.** When `telegram.support.username` is empty:
  - outside local and testing, `diff` and `sync` stop with a message, the same way as for an unset Mini App
    address;
  - locally they print a warning and continue.

  The production track sets `TELEGRAM_SUPPORT_USERNAME` before the first sync. Add this to "Needs from the
  production track".
- **U9. Limit tests.** For each limit, a value exactly at the limit is accepted and one over it is refused, and the
  error names the setting.

**Events**
- **U10. Personal labels.** `bot_owner_verified.outcome` becomes `verified` or `refused`. `refused_realtor` and
  `refused_many_flats` are not copied into analytics; the owner tables keep them.
- **U11. An event only when something changed.**
  - Written only when the state changed: `bot_radar_paused`, `_resumed`, `_updated`, `_deleted`,
    `bot_owner_removed`, and `bot_card_action` for `fav_on`, `fav_off`, `rented`, `rented_undo`, `agent`,
    `agent_undo` and the `hide_*` ops.
    - A mode press that keeps the mode writes nothing: use `wasChanged('mode')`.
    - The same holds for a favourite that is already set, or a removal with no verification.
  - Written when the reply was delivered: the view ops `map`, `photos` and `phone`.
- **U12. Radar-switch callbacks.** A valid callback that the radar switch answers with `radar.soon` writes
  `bot_callback` with its action and `outcome: ok`, just as a refused command writes `bot_command`. The outcome
  records whether the router accepted the press, not whether the radar ran.
- **U13. Small closed-set rules, recorded.**
  - A bare `/start` writes `source: none`; `unknown` stays for an unreadable payload.
  - A radar the wizard reactivates writes `bot_radar_resumed`.
  - A voice that is too long, or a query over the daily limit, writes no `bot_text_parsed`: nothing was parsed.
  - `FoundPoll` writes one row per press: answer and trigger, then the place.
  - One instant push writes `bot_card_opened` and `bot_alert_sent`.
  - A delivery run that throws discards its buffer, so the `bot_alert_sent` rows of sends already made in that run
    are lost. This is accepted: never a resend.
- **U14. The action set is tied to the registry.** A test builds the set of callback action codes from the handler
  registry (`TelegramServiceProvider::handlers()`) and asserts that it equals the closed set of `bot_callback.action`
  in `config/analytics.php`.

**Tests**
- **U15. One case per emitter.** `ActionLogEventsTest` gets a press-and-assert case for every emitter in L5:
  - `bot_radar_paused`, `_resumed`, `_updated` (also: a `dg` press on a radar already in digest writes nothing),
    `_deleted`;
  - `bot_language_switched`;
  - `bot_found_answered`;
  - `bot_owner_verified` and `bot_owner_removed`;
  - `bot_request_answered` for each `rq` verb;
  - `bot_alert_sent` and `bot_alert_blocked` for `instant` and `digest`;
  - every `bot_card_action` op;
  - `bot_text_parsed` for text and voice;
  - `bot_started` for each source.

  Each asserts the exact name and props.
- **U16. The erasure test exercises `BotEvents`.** It runs `pv:dly` with `EraseUserFromBot` not faked (sync queue)
  and asserts that no `bot_*` row remains and that `bot_events_write_failed_total` is unset. Removing the
  `$live === null` guard in `BotEvents::flush` must fail it: the lead checks this by mutation.
- **U17. The flush-throws test proves more.** It also asserts that the ledger row is `Done` and that the planted
  exception text appears in no log line.
- **U18. Exact exclusions.**
  - `StaleCallbackTest` and `UpdateRouterTest` exclude only `^insert into "user_action_log"`, anchored.
  - Every case of `StaleCallbackTest` asserts its exact action-log rows: `bot_callback` with the action and `stale`
    for rows 1–3 and 5 (no action where the codec failed), and `ok` for the control case.
- **U19. The query test.** The test named "without … voice file id" asserts that the voice file id is in no row.

## Part B fix round decided by the lead (2026-12-14)

Two Claude reviews looked at part B: commit `50cdcc58`, which Codex started, and `5ccd2ec9`, which Gemini finished.
Neither found a High. The specification review found false or unasserted `covers` claims and two thin tests. The
security review found that the forgery test proves less than it claims, that URL buttons are unchecked, and an
unsafe production step in the pass document. These decisions bind the fix round.

**Coverage**
- **V1. A transcript claims only what it asserts.**
  - Drop BOT-011 from `app.json` and from its `coverage.json` entry.
  - For TXT-BOT-086, add a `caption_contains` on `bot.card.radar_line` to `push.json`.
  - Drop TXT-BOT-007 from the ru-only `handoff.json`, `owner-phone-closed.json` and `owner-phone-old-client.json`.
  - Restore BTN-073 and BTN-074 to the three `owner-phone-*` transcripts that still assert that keyboard.
- **V2.** BTN-054's `spec` points at the `RadarHiddenRulesDeleteTest` test that presses the button. A test that only
  renders it does not count.
- **V3. One source per id.**
  - An id that is `spec` or `exception` may not also be claimed by a transcript's `covers`, and `BotCoverageTest`
    enforces this.
  - BOT-025 stays `spec`: drop it from `language.json` and `settings.json`.
  - BOT-057: if `out-of-scope.json` really asserts an out-of-flow contact, it becomes `transcripts`. Otherwise drop
    the claim.
- **V4. The gate can't be fooled.**
  - An `owner` must be one of the packages named in the owner tables.
  - A `spec` test must not be marked `skip` or `todo`. The token scan checks its call chain.
  - The totals line is computed from the sets, not written as a fixed string.
- **V5.** The transcript-format doc comment of WP-51 … WP-56 moves into `tests/Support/Bot/Transcript.php` and gains
  `sweep` and `by_locale`.
- **V6. Accepted as built:**
  - the six `spec` ids L6 does not name: BOT-058, BTN-054 (as V2), TXT-BOT-029, TXT-BOT-030, TXT-BOT-066 and
    TXT-BOT-071;
  - `card-hide-similar` with radars off answering `card.hide.no_radar`, because saving a hide rule is a radar write.

**Forgery**
- **V7. Every op of every action.** The forgery dataset holds (action, op) pairs for every op that carries a radar,
  request, listing, contact-request or conversation id:
  - every `sb` verb;
  - every `CardCallback` operation;
  - every `rq` verb;
  - `mo`, `pv` and `wz`.

  Where the code has a constant listing the ops (`CardCallback::OPERATIONS`, the `rq` actions), the test fails when
  the constant gains an op that the dataset lacks.
- **V8. A positive control.** For each foreign case, the same press built with the actor's own id is first shown not
  to get the stale alert.
- **V9. Malformed presses do nothing.**
  - For the `k2:`, 65-byte and outside-the-set cases, the only calls allowed are `answerCallbackQuery` and at most
    one `editMessageReplyMarkup` with an empty keyboard.
  - The actor's rows are snapshotted too.
  - The 65-byte case is a valid payload padded to 65 bytes.
- **V10. Another user's contact request.** Seed a `Given` request whose `seeker_id` is the victim. The actor presses
  `cd:<n>:ct:<that id>`. No outgoing text may contain the stub phone's digits, and no `contact_disclosed` row may be
  written for the actor.
- **V11. The whole schema.** The "no row changed" check snapshots every table from `Schema::getTableListing()`, minus
  an explicit allow-list: `telegram_updates`, the cache tables, `jobs`, `failed_jobs`, and the actor's
  `user_action_log` rows. It compares each table before and after each press.

**Injection**
- **V12. The post link is checked (production).**
  - `ListingCardData::postUrl()` returns null unless the channel handle matches `^[A-Za-z][A-Za-z0-9_]{3,31}$` and
    the post id is a positive integer, so a malformed source gives no "📄 Оригинал" button.
  - Unit test: `+invite`, `share/url?url=…`, `a/b`, `x?y`, `x#y` and a 33-character handle give null; a normal handle
    gives the link.
- **V13. Injection covers keyboards, sends and edge cases.**
  - In every rendered keyboard, each `url` matches `^https://t\.me/[A-Za-z0-9_]{4,32}/\d+$` or is absent, and each
    `web_app.url` starts with the Mini App address.
  - Button labels equal the raw text, never escaped.
  - The corpus adds channel values with `/`, `?`, `#` and `+x`, and a value of about 120 characters ending in `&`,
    so the length cuts are exercised.
  - The card is also rendered as a photo caption and as withdrawn.
  - One end-to-end case through `conversation()` delivers a stub listing that carries a corpus value, and asserts
    the `text` or `caption` that was actually sent.

**Sweeps**
- **V14.** The locale sweep's placeholder pattern also catches a placeholder glued to a letter (`до:price`), without
  flagging URLs or times. The sweep still passes.
- **V15. The radar-switch sweep is complete.**
  - The registrations come from `radarMarked()` as a dataset.
  - Every `transcripts/*.json` is in exactly one of three lists: radar, non-radar, or named exclusions with a
    reason.
  - "Unchanged" compares the whole radar row.
- **V16.** `InterimListTest`'s `each` assertion also asserts the count.

**Pass document and leftovers**
- **V17. No third-party phone on production.**
  - On production, the `📞 Показать номер` line runs only on a native listing owned by a test owner account.
  - Every screenshot has phone numbers and names redacted before upload.
  - Screenshots go into the run's private folder of the team drive and are deleted 90 days after the reviewer's
    sign-off.
- **V18. Profile sync and broadcast lines.**
  - The profile sync line says: set `TELEGRAM_PROFILE_SYNC_ALLOWED=true` in the environment's vault, run `sync`,
    set it back to false, and record both changes.
  - The broadcast line says: staging only, and sent only to test accounts.
- **V19. Leftovers.**
  - Remove the dead key `interim.use_app` from `lang/{ru,uz,en}/bot.php`, `txt-keys.json` and
    `translation-status.json`.
  - Fix the wording in `UnknownCommandHandler`'s doc comment.
  - In `start-payloads.json`, replace the realistic number `998901234567` with a number in the `99800…` range.
- **V20. Monitoring, proposed to the production track (no code):**
  - an alert on `bot_callback` `outcome=stale` per user per hour above a threshold;
  - a check for `contact_disclosed` rows that have no `Given` request for that seeker.


**Accepted after the fix round (lead, 2026-12-14)**
- **V21. The push heading is the radar line (production).**
  - When `delivery.show_radar_title` is on, `TelegramRadarSender` heads the push with
    `card.radar_line` ("📡 Радар: <title>") as plain text, and the renderer escapes it.
  - Before, it passed the bare radar title, and `card.radar_line` was unused. Behind a switch that is off by default
    (Q-BOT-002), so nothing changes for users.
  - Test: the `on`/`off` dataset in `TelegramRadarSenderTest`. Reverting the line fails it.
- **V1 is corrected.**
  - TXT-BOT-086 is the push card itself (WP-57 acceptance row 1: "TXT-BOT-086 = the card"), not the radar line. So
    `push.json` asserts the card caption.
  - BTN-073 and BTN-074 are claimed by all four `owner-phone-*` transcripts, because all four assert that keyboard.
  - TXT-BOT-007 is also dropped from the ru-only `start-payloads.json`.
- **V14 is accepted with one exception:** the moderation notice's literal Artisan commands
  (`owner:release|withdraw|deny-phone`) are not reported as unfilled placeholders.

## Part B second fix round decided by the lead (2026-12-14)

The security re-review of the first round found no High. Its one Medium was a production step in the pass document,
fixed by the lead together with two Lows (F1–F3). These decisions settle the remaining Lows, F4–F12. They touch tests
only.

**Forgery**
- **W1 (F4). Calls allowed after a foreign press.**
  - A foreign press may make only these calls:
    - `answerCallbackQuery`;
    - at most one `editMessageReplyMarkup`;
    - for `cd:hc|hd|ha`, the card keyboard that `HideSimilar` returns;
    - for `sb:dly`, one edit whose text contains neither the victim radar's title nor its id.
  - Every call goes to the actor's chat.
- **W2 (F5). `ln:s` isolates the radar.**
  - The parametric case presses a known listing with the victim's radar.
  - The standalone test adds:
    - an own-radar control that sets `radar_id`;
    - the whole-schema snapshot;
    - the answer check.
- **W3 (F6). A rule needs its own radar.** Add a case `sb:<own radar>:rr:<victim rule id>`. The press is refused and
  the snapshot is unchanged.
- **W4 (F7). Controls prove their effect.** Each control asserts its expected reply key or one effect: a row changed or
  a message sent. "Not the stale alert" alone is not enough.
- **W5 (F8). The snapshot cannot be empty.**
  - Its keys must include `radars`, `radar_hide_rules`, `contact_requests`, `owner_listings`, `bot_notices` and
    `user_action_log`.
  - The foreign case also compares the actor's draft.
  - The `pv` case asserts `EraseUserFromBot` is dispatched by the control only.
- **W6 (F9). The dataset covers every action that carries an id.** `callbackActions()` minus an explicit no-id list
  (`lg`, `nw`, `nop`, `fp`, `fl`, `st`, `ow`) must equal the set of actions in the foreign dataset.

**Injection**
- **W7 (F10). The quote is asserted.**
  - The escaped `originalText` is asserted in the text card and in the end-to-end text.
  - No rendered HTML may contain `href="tg:`.
- **W8 (F11). Keyboards are covered.**
  - At least one `web_app` button must exist, so the prefix check cannot be vacuous.
  - Corpus values are rendered through `HiddenRulesKeyboard`, `FavListKeyboard`, `AreaKeyboard`, the `NoticeRenderer`
    keyboard and the `CabinetContactReply` keyboard, where each takes data.
  - The URL invariant also allows the bot's own `https://t.me/<bot username>?startapp=<payload>` link.
- **W9 (F12). The V21 test catches a double escape.**
  - The radar's district or title contains `<&`.
  - The sent body contains the singly escaped form exactly once, and never `&amp;lt;`.
  - The expected value is built with `Html::escape`.

## Design

### Profile as code

`backend/config/telegram_profile.php` — the desired profile. Texts come from `lang/{ru,uz,en}/bot.php` (`profile.*`,
`commands.*`, keyed by WP-51) and from the brand layer.

| Setting | Bot API | Value |
| ------- | ------- | ----- |
| Name | `setMyName` (default and `ru`, `uz`, `en`) | `profile.name` — legacy `kvadro² [brand → :brand] · поиск жилья`; the uz and en names are new texts (Q-BOT-019, closed by specification: one name per language) |
| Description (empty chat) | `setMyDescription` (default and per language) | `profile.description` — TXT-BOT-001. Legacy has one text with ru, uz and en blocks (`tb:57–68`); HOMI keeps that trilingual text as the default and sets the single-language block for each `language_code` |
| Short description | `setMyShortDescription` (default and per language) | `profile.short_description` — TXT-BOT-003 (`tb:72–76`): one line, the support contact `:support`, the site `:site` |
| Commands | `setMyCommands`, scope `default`, for no language and for `ru`, `uz`, `en` | `BotCommandList::for($locale)` of WP-52 — the same source the per-chat menus use; descriptions TXT-BOT-005 |
| Menu button | `setChatMenuButton` (default) | type `web_app`, label `profile.menu_button` — legacy `Открыть` (TXT-BOT-004), address `MiniAppUrl::home()`. The Bot API has one default label for all languages; a label per chat is not built (Q-BOT-020 stays open, legacy unobserved) |

- `App\Telegram\Profile\BotProfile` (value object) and `BotProfileSync`: `current(): BotProfile` (all `get*` calls
  per language), `diff(BotProfile $desired): list<ProfileChange>`, and `apply($changes, $onApplied)` with at most one write
  call per second. Lengths are validated before any call (name 64, description 512, short description 120, command
  description 256 characters).
- `App\Console\Commands\Telegram\ProfileCommand`:

| Call | Effect |
| ---- | ------ |
| `telegram:profile dump` | writes `storage/app/telegram-profile-<bot username>-<date>.json`: name, descriptions, commands per language, menu button. No token |
| `telegram:profile diff` | read-only; prints the changes and the manual checklist; exit 1 when the profile differs — used by the launch checklist of WP-71 |
| `telegram:profile sync` | Applies the differences. Every environment outside `local` and `testing` requires `--approved`, `--by` and `TELEGRAM_PROFILE_SYNC_ALLOWED=true`. A successful or partial sync logs the setting names applied. In `local` and `testing`, the command refuses usernames listed in `telegram.profile_protected_usernames`. |

`diff` and `sync` require `TELEGRAM_SUPPORT_USERNAME` outside `local` and `testing`. Those two environments warn if it is empty.

- The manual checklist, printed by `diff` and kept in `docs/infrastructure/telegram-webhook.md`, section "Bot
  profile":

| Setting | Legacy | For HOMI |
| ------- | ------ | -------- |
| Avatar (BOT-009) | not described | HOMI logo; the same file the asset registry of WP-51 names |
| Description picture (TXT-BOT-002) | banner «Вся аренда из Telegram — в одной ленте» / «Telegramdagi barcha ijara — bitta lentada» with a phone mock-up | the same two captions on a HOMI banner |
| Main Mini App (BOT-005) | `OPEN APP` in the profile | the Mini App address of the environment |
| Privacy policy link (BOT-006) | exists, target unknown (Q-BOT-021) | the landing privacy page of WP-61 |
| Inline mode (BOT-008) | off | off |
| Groups | unknown | joining off (WP-52 makes the bot leave a group anyway) |
| Username (BOT-001) | `@KvadroAppBot` | fixed when the bot was created; equals `TELEGRAM_BOT_USERNAME` and the username `GET /api/v1/reference` returns |

### Action-log events

`App\Telegram\Analytics\BotEvents` is the only class under `app/Telegram`, `app/Services/Telegram` and
`app/Services/Delivery` that writes analytics (architecture test). Each method validates its properties against the
closed sets below, buffers the event, and the buffer is written with `ActionLogger::recordMany($user,
ActionChannel::Bot, …)` after the handler's replies were sent — one insert per update or per delivery job, never
before a reply. The names are added to `config/analytics.php` → `events` of WP-47.

| # | Name | Emitted where | Properties (closed sets) |
| - | ---- | ------------- | ------------------------ |
| 1 | `bot_started` | `StartCommand` (WP-52) | `source` (payload kind, or `none` for a bare start), `has_tag`, `has_visit`, `has_listing` (`yes`, `no`) |
| 2 | `bot_command` | router (WP-51) | `command` (the ten commands, or `unknown`) |
| 3 | `bot_callback` | router (WP-51) | `action` (registry code), `outcome` (`ok`, `stale`) |
| 4 | `bot_radar_created`, `bot_radar_updated`, `bot_radar_deleted`, `bot_radar_paused`, `bot_radar_resumed` | WP-54, WP-55 | `deal`, `mode`, `via` (`wizard`, `query`, `subs`, `tip`) |
| 5 | `bot_card_opened` | `CardSender` (WP-53) | `origin` (values of `CardOrigin`) |
| 6 | `bot_card_action` | card handlers (WP-53) | `op` (`fav_on`, `fav_off`, `rented`, `rented_undo`, `agent`, `agent_undo`, `hide_channel`, `hide_district`, `hide_author`, `map`, `photos`, `phone`) |
| 7 | `bot_alert_sent`, `bot_alert_blocked` | `TelegramRadarSender` (WP-57) | `kind` (`instant`, `digest`) |
| 8 | `bot_language_switched` | `LanguageSwitcher` (WP-52) | `from`, `to` (`ru`, `uz`, `en`) |
| 9 | `bot_owner_verified`, `bot_owner_removed` | WP-56 | `outcome` (`verified`, `refused`) for verification. Removal has empty properties. |
| 10 | `bot_found_answered` | `FoundPoll` (WP-55) | `answer` and `trigger` on the first press, `place` on the follow-up press |
| 11 | `bot_text_parsed` | `ParseUserQuery`, `TranscribeVoiceQuery` (WP-55) | `understood` (`yes`, `no`), `kind` (`text`, `voice`) |
| 12 | `bot_request_answered` | `RequestAnswerCallback` (WP-89) | `answer` (the applied `rq` verb) |

- A number shown by `📞 Показать номер` (WP-53, DEC-52) leaves two rows: `bot_card_action` with `op` `phone` from
  this class, and `contact_disclosed` with the listing number, which the listener of WP-47 writes for the app and
  the bot alike — it is not one of the bot's own names and is not emitted here.
- No listing number, radar id, message text, payload string or Telegram id is a property. A property outside its
  set is dropped before the write.
- Nothing is written for a user who was erased during the update (WP-56): the buffer is discarded when the user
  row is gone.
- For part B, an event emitted outside an open scope is dropped. This applies to API `CardSampleSender`,
  `SendBotNotice`, and API calls to `LanguageSwitcher`.
- An update or delivery run that throws discards its current buffer. Any already-saved delivery outcome still
  governs retries, so the sender does not resend a card to recover a lost analytics row.
- The log keeps 180 days (WP-47), which is the promise of the privacy text (BR-BOT-086).

### Coverage and the remaining tests

- `backend/tests/Fixtures/Bot/coverage.json`: for every handler, button and text id — the owner package and either
  the transcript files whose `covers` list names it, or `spec` with the test that covers it, or `exception` with a
  reason. The tables in "Behaviour to reproduce" are the source of the owner column.
- `backend/tests/Feature/Bot/BotCoverageTest.php`: fails unless the fixture has exactly 85 handler ids, 76 button
  ids and 88 text ids, every transcript named exists and names the id in `covers`, every `spec` test exists, and the
  number of exceptions equals the list below. It prints `85/85 handlers, 76/76 buttons, 88/88 texts` and the
  exceptions.
- Expected exceptions (each with its reason in the fixture): BOT-035 (payload of a support bot HOMI does not run);
  TXT-BOT-002 (an image, checked by hand in the pass); TXT-BOT-088 (content written by the team per broadcast);
  BTN-047 (the realtor row of «Скрыть похожие», shown only when `config('radar.author_hide_rules')` is on, which it
  is not). The profile ids BOT-001 … BOT-008 and TXT-BOT-001 … TXT-BOT-005 are `spec`, covered by `ProfileSyncTest`.
- `backend/tests/Fixtures/Bot/injection-corpus.json` and `BotInjectionTest`: listing titles, district names,
  channel handles and radar titles containing `<b>`, `&`, `</blockquote>`, an unclosed tag, a `tg://` link — each
  rendered literally in a card, a starter list, a digest and a radar card (SEC-REQ-020).
- `BotForgeryTest`: for every registered action, a callback built with another user's radar ULID or conversation
  `sid`, a 65-byte string, the prefix `k2:`, and a value outside the option set — each ends in the alert of
  TXT-BOT-039 or a silent answer, and no row of the other user changes (SEC-REQ-011, SEC-REQ-014).
- `BotLocaleSweepTest`: every transcript is replayed in uz and en; no outgoing text contains a raw catalogue key
  (`bot.` followed by a key path), a `:placeholder` left unfilled, or a brand word of the legacy product.
- `InterimListTest`: `config('bot.interim_commands')` is empty and no action is bound to `InterimHandler`.
- `RadarSwitchSweepTest` (DEC-51): the registrations `new`, `nw`, `wz`, `tp`, `subs`, `sb`, the text handler, the
  voice handler and the awaited amount carry the `radar` mark of WP-51, and no other registration does. With
  `radar.creation_enabled` off, the first step of every wizard, radar-screen, free-text and voice transcript is
  answered by `bot.radar.soon` alone and leaves no radar, no conversation and no `llm_calls` row; the transcripts
  of `/start`, cards, `/fav`, `/settings`, `/owner` and `/privacy` pass unchanged in that state. Every other test
  of the bot runs with the switch on (the `phpunit.xml` value of WP-11).

### The pass inside Telegram

`docs/testing/bot-pass.md` — a table per environment and run: date, bot, build (commit), client and version,
locale, the scenario block, pass or fail, link to the screenshot, notes.

| Block | Source of the lines | Clients |
| ----- | ------------------- | ------- |
| Profile: name, description, picture, bio, menu button, command menu in three languages, Main Mini App, privacy link | this package | all four |
| Start, payloads, hand-off, language, `/app`, `/help`, `/ping`, unknown input | acceptance checklist of WP-52 | all four; payloads on one |
| Cards, card buttons, `📞 Показать номер`, `/fav` | WP-53 | all four (photo cards and `web_app` buttons differ per client) |
| Wizard, three deal branches, review, save, starter list, tip | WP-54 | iOS and Android in full; Desktop and Web: one branch |
| Free text, voice, `/subs`, radar card, poll, edit | WP-55 | all four; voice on a phone |
| `/settings`, `/owner`, `/privacy`, deletion | WP-56 | all four; the contact share on a phone (Desktop and Web cannot share a contact the same way) |
| Push, digest, quiet hours, withdrawn card, broadcast | WP-57 | one phone |

- The lines are not copied: the document links each block to the checklist of its package and records the result.
- The pass runs with radars switched on: WP-57 has set `RADAR_CREATION_ENABLED` on both environments (DEC-51).
  The blocks of WP-54 and WP-55 could not be seen inside Telegram before that switch; WP-57 ran them first, and
  this pass repeats them with the rest of the bot.
- Who runs it: the developer who holds the relay, with their own accounts, after the production track deployed and
  synced the profile. Staging first, then production. On production the data-deletion line uses a throw-away
  account, and no broadcast is sent.
- A failed line: an issue with the screenshot; the fix goes to the package that owns the scenario (a small PR with
  its transcript); the block is run again. The package is not `DONE` with an open failed line, unless the reviewer
  accepts it in writing as a visual difference (DEC-46).
- The run is also entered in `docs/testing/verification-log.md` in its table format.

### Configuration

`backend/config/bot.php`: `dev036` (`false`). `backend/config/telegram.php`: `profile_sync_allowed` from
`TELEGRAM_PROFILE_SYNC_ALLOWED` (default `false`; `.env.example` is a shared file, separate small PR).

## Files

All paths under `backend/` unless they start with `docs/`.

- `config/telegram_profile.php`, `config/telegram.php`, `config/bot.php`, `config/analytics.php` (event names)
- `app/Telegram/Profile/{BotProfile,BotProfileSync,ProfileChange}.php`
- `app/Console/Commands/Telegram/ProfileCommand.php`
- `app/Telegram/Analytics/BotEvents.php`; one call added in each emitter named in the events table
- `lang/{ru,uz,en}/bot.php` (only if a `profile.*` key is missing)
- `tests/Feature/Bot/{ProfileSyncTest,ActionLogEventsTest,BotCoverageTest,BotInjectionTest,BotForgeryTest,BotLocaleSweepTest,InterimListTest,RadarSwitchSweepTest}.php`
- `tests/Arch/BotAnalyticsTest.php`
- `tests/Fixtures/Bot/{coverage.json,injection-corpus.json}`, `tests/Fixtures/Bot/transcripts/*.json` (the missing
  ones)
- `docs/infrastructure/telegram-webhook.md` (section "Bot profile"), `docs/testing/bot-pass.md` (new),
  `docs/testing/verification-log.md`
- Shared file, separate small PR: `.env.example` (`TELEGRAM_PROFILE_SYNC_ALLOWED=false`)

## Steps

Generators always with `--no-interaction`; tests first inside each step; Pint after every PHP edit.

1. Read the current Bot API documentation of `setMyName`, `setMyDescription`, `setMyShortDescription`,
   `setMyCommands`, `setChatMenuButton` and note the date and the limits in the PR. Read the specifications of
   WP-47 (catalogue rules) and WP-51 (transcript format, `covers`).
2. `config/telegram_profile.php`, `BotProfile`, `BotProfileSync`; the `get*` and `set*` methods on the client of
   WP-50 if any is missing; `ProfileSyncTest`.
3. `ProfileCommand` with `dump`, `diff`, `sync` and the refusals; the manual checklist section in the document.
4. `BotEvents`, the catalogue names, the calls in the emitters; `ActionLogEventsTest`, `BotAnalyticsTest`.
5. `coverage.json` from the tables below; `BotCoverageTest`. Run it; write the transcripts that are missing until it
   prints the three totals.
6. `injection-corpus.json`, `BotInjectionTest`, `BotForgeryTest`.
7. `BotLocaleSweepTest`; fix every key it finds in the package that owns it.
8. `InterimListTest`; delete what is left of the interim list. `RadarSwitchSweepTest`.
9. `docs/testing/bot-pass.md`; `make ci-backend`; PR; deploy.
10. Ask the production track for the profile sync and the BotFather actions on staging; run the pass on staging;
    then the same on production. Tick the checklist with the screenshots; the reviewer signs.

## Behaviour to reproduce

Owned: handlers BOT-001 … BOT-008; texts TXT-BOT-001 … TXT-BOT-005. Brand words in quoted legacy texts are marked.

### Profile (BOT-001 … BOT-008)

| # | Where the user sees it | Legacy | HOMI |
| - | ---------------------- | ------ | ---- |
| 1 | Chat list and profile: name and username (BOT-001) | `kvadro² [brand → :brand] · поиск жилья`, `@KvadroAppBot` [bot → :bot] | `HOMI · поиск жилья` in ru; the uz and en names are new; the username of the environment's bot |
| 2 | Empty chat before the first `/start` (BOT-002) | the trilingual description (TXT-BOT-001) with the banner (TXT-BOT-002) and the client's Start button | the same text with the brand words replaced; per-language blocks for clients that send a `language_code` |
| 3 | Profile bio (BOT-003) | TXT-BOT-003: a Russian line, the support bot, the site | the same line, `:support`, `:site`; uz and en variants |
| 4 | Menu button left of the input field (BOT-004) | `Открыть` (TXT-BOT-004), opens the Mini App | the same label, HOMI's Mini App |
| 5 | Profile → `OPEN APP` (BOT-005) | Main Mini App | manual BotFather setting per environment |
| 6 | Profile → privacy policy (BOT-006) | a link, target unknown | the landing privacy page |
| 7 | The `/` command menu (BOT-007) | ten commands with descriptions (TXT-BOT-005): `Начало`, `Открыть приложение`, `Новый радар`, `Радар`, `Избранное`, `Настройки`, `Я хозяин: подтвердить номер`, `Помощь и связь`, `Конфиденциальность`, `Проверка связи` for `/start`, `/app`, `/new`, `/subs`, `/fav`, `/settings`, `/owner`, `/help`, `/privacy`, `/ping`; English in `tb:96–105`; Uzbek never captured (Q-BOT-014) | the same ten in ru and en; Uzbek descriptions are new texts for the proofreader. The menu of a chat follows the user's bot language (WP-52); the default lists set here serve a chat before its first `/start` |
| 8 | Typing the bot's username in another chat (BOT-008) | inline mode off: no hint, no results | off |

- A second `sync` makes no write call. A profile that already matches reports "no changes".
- With `bot.dev036` on, `/ping` leaves the menus (DEV-036); the command itself still answers (WP-52).
- The description picture and the avatar are checked by eye in the pass; they cannot be read through the Bot API.

### Coverage: every handler, button and text → package

Every handler, button and text of the audit belongs to exactly one package. A text is owned by the package whose
scenario shows it; all text keys are created by WP-51. "Earlier task" names the task file the behaviour was taken
from.

**Handlers (84).** The owner follows `11b` §6.3, regrouped into the nine bot packages.

| # | Trigger (audit `04` §2) | Handler | Package | Earlier task |
| - | ----------------------- | ------- | ------- | ------------ |
| 1 | Bot profile: name and username | BOT-001 | WP-58 | KV-TG-056 |
| 2 | Empty chat before the first /start (description + description picture) | BOT-002 | WP-58 | KV-TG-056 |
| 3 | Bot profile bio (short description) | BOT-003 | WP-58 | KV-TG-056 |
| 4 | Chat menu button (left of the input field) | BOT-004 | WP-58 | KV-TG-056 |
| 5 | Bot profile → `OPEN APP` (Main Mini App) | BOT-005 | WP-58 | KV-TG-056 |
| 6 | Bot profile → Privacy Policy link | BOT-006 | WP-58 | KV-TG-056, KV-TG-048 |
| 7 | Command menu (`/`) | BOT-007 | WP-58 | KV-TG-056 |
| 8 | Inline query `@KvadroAppBot …` | BOT-008 | WP-58 | KV-TG-056 |
| 9 | Bot profile avatar | BOT-009 | WP-51 | KV-TG-013 |
| 10 | sendSticker in /start and after a radar is saved | BOT-010 | WP-51 | KV-TG-013 |
| 11 | Links to `@KvadroSupportBot` (url buttons, texts) | BOT-011 | WP-52 | KV-TG-018 |
| 12 | `/start` without payload (also the client Start button) | BOT-012 | WP-52 | KV-TG-014 |
| 13 | `/app` | BOT-013 | WP-52 | KV-TG-018 |
| 14 | `/new` | BOT-014 | WP-54 | KV-TG-028 |
| 15 | `/subs` | BOT-015 | WP-55 | KV-TG-041 |
| 16 | `/fav` | BOT-016 | WP-53 | KV-TG-027 |
| 17 | `/settings` | BOT-017 | WP-56 | KV-TG-045 |
| 18 | `/owner` | BOT-018 | WP-56 | KV-TG-046 |
| 19 | `/help` | BOT-019 | WP-52 | KV-TG-018 |
| 20 | `/privacy` | BOT-020 | WP-56 | KV-TG-048 |
| 21 | `/ping` | BOT-021 | WP-52 | KV-TG-019 |
| 22 | Unknown command (checked `/foo`) | BOT-022 | WP-52 | KV-TG-020 |
| 23 | Callback from a wizard message started earlier | BOT-023 | WP-51 | KV-TG-011, KV-TG-012 |
| 24 | Callback from an older copy of a listing card | BOT-024 | WP-53 | KV-TG-011, KV-TG-024 |
| 25 | Language button BTN-003 (welcome) or BTN-070 (/settings); Mini App `PUT /api/settings` with `locale` (inferred) | BOT-025 | WP-52 | KV-TG-017 |
| 26 | First contact of a new user | BOT-026 | WP-51 | KV-TG-007 |
| 27 | `/start s_web` | BOT-027 | WP-52 | KV-TG-015 |
| 28 | `/start s_web_<tag>` | BOT-028 | WP-52 | KV-TG-015 |
| 29 | Suffix `--v<visit>` on any `s_…` payload | BOT-029 | WP-52 | KV-TG-015 |
| 30 | `/start s_seo[_<lang>][_<slice>]` | BOT-030 | WP-52 | KV-TG-015 |
| 31 | `/start s_<source>--l<id>` | BOT-031 | WP-52 | KV-TG-016 |
| 32 | `/start s_friend` | BOT-032 | WP-52 | KV-TG-015 |
| 33 | `/start l_<id>` | BOT-033 | WP-52 | KV-TG-016 |
| 34 | `/start <unknown or malformed payload>` | BOT-034 | WP-52 | KV-TG-015 |
| 35 | `t.me/<support bot>?start=l_<id>` (support bot, not @KvadroAppBot) | BOT-035 | WP-52 | KV-TG-018 (link only; the support bot itself is not built) |
| 36 | Wizard start: `/new`, BTN-002, BTN-030 | BOT-036 | WP-54 | KV-TG-028 |
| 37 | Wizard step 1 — deal | BOT-037 | WP-54 | KV-TG-029 |
| 38 | Wizard step 2 — object | BOT-038 | WP-54 | KV-TG-029 |
| 39 | Wizard step 3 — rooms (apartment, house, apartment-or-house only) | BOT-039 | WP-54 | KV-TG-029 |
| 40 | Wizard step 4 — city, zones, districts (multi-select) | BOT-040 | WP-54 | KV-TG-030 |
| 41 | Wizard step 5 — budget | BOT-041 | WP-54 | KV-TG-031 |
| 42 | Wizard step 5a — typed-amount prompt (after BTN-019) | BOT-042 | WP-54 | KV-TG-032 |
| 43 | Text received while waiting for an amount | BOT-043 | WP-54 | KV-TG-032 |
| 44 | Wizard step 6 — listings from whom | BOT-044 | WP-54 | KV-TG-033 |
| 45 | Wizard step 7 — who will live (rent_long, rent_daily) | BOT-045 | WP-54 | KV-TG-033 |
| 46 | Wizard step 8 — pets (rent_long only) | BOT-046 | WP-54 | KV-TG-033 |
| 47 | Review screen (after the last step, or after free text BOT-054) | BOT-047 | WP-54 | KV-TG-034 |
| 48 | In-place edit of one step from review or the edit screen (BTN-026) | BOT-048 | WP-54 | KV-TG-035 |
| 49 | Relax option on the review (BTN-027) | BOT-049 | WP-54 | KV-TG-034 |
| 50 | Cancel (BTN-025) on any step, the amount prompt, the review or the edit screen | BOT-050 | WP-54 | KV-TG-028 |
| 51 | Save a new radar (BTN-028) | BOT-051 | WP-54 | KV-TG-036 |
| 52 | Starter list after save | BOT-052 | WP-54 | KV-TG-037 |
| 53 | First-radar tip (only after the user's first radar) | BOT-053 | WP-54 | KV-TG-037 |
| 54 | Text that is not a command and not an awaited amount — understood | BOT-054 | WP-55 | KV-TG-038 |
| 55 | Free text — not understood (`привет`) | BOT-055 | WP-55 | KV-TG-038 |
| 56 | Voice message | BOT-056 | WP-55 | KV-TG-039 |
| 57 | Non-text messages: photo, sticker, location, document, forwarded post, contact outside /owner | BOT-057 | WP-52 | KV-TG-020 |
| 58 | Bot added to a group chat | BOT-058 | WP-52 | KV-TG-020 |
| 59 | Listing card (from BTN-031, BTN-066; inferred also from a radar push, BOT-081) | BOT-059 | WP-53 | KV-TG-022 |
| 60 | Card in state «rented by me» (after BTN-042) | BOT-060 | WP-53 | KV-TG-024 |
| 61 | Card hide-similar submenu (after BTN-044) | BOT-061 | WP-53 | KV-TG-026 |
| 62 | Listing taken down (author request, rented, sold, deleted) | BOT-062 | WP-57 | KV-TG-054 |
| 63 | /subs — no radars | BOT-063 | WP-55 | KV-TG-041 |
| 64 | /subs — radar list (also BTN-029, BTN-060, after BTN-058) | BOT-064 | WP-55 | KV-TG-041 |
| 65 | Radar card (BTN-049; edits the list message) | BOT-065 | WP-55 | KV-TG-041 |
| 66 | Edit radar screen «Радар — что изменить?» (BTN-055) | BOT-066 | WP-55 | KV-TG-044 |
| 67 | Save an edited radar (BTN-056) | BOT-067 | WP-55 | KV-TG-044 |
| 68 | Delete confirmation (BTN-057) | BOT-068 | WP-55 | KV-TG-043 |
| 69 | Poll «Нашли жильё?» — new message after pause (after delete: not observed) | BOT-069 | WP-55 | KV-TG-040 |
| 70 | Poll step «Где нашли?» (BTN-062) | BOT-070 | WP-55 | KV-TG-040 |
| 71 | Poll answers `🎉 Да, через kvadro²`, `🔎 Ещё ищу`, `🙅 Больше не ищу` | BOT-071 | WP-55 | KV-TG-040 |
| 72 | /fav — empty | BOT-072 | WP-53 | KV-TG-027 |
| 73 | /fav — list | BOT-073 | WP-53 | KV-TG-027 |
| 74 | /settings option pressed (BTN-068…BTN-072) | BOT-074 | WP-56 | KV-TG-045 |
| 75 | /owner — not verified | BOT-075 | WP-56 | KV-TG-046 |
| 76 | /owner — `Отмена` pressed (arrives as text) | BOT-076 | WP-56 | KV-TG-046 |
| 77 | /owner — contact received (BTN-073) | BOT-077 | WP-56 | KV-TG-046 |
| 78 | /owner — already verified | BOT-078 | WP-56 | KV-TG-047 |
| 79 | Remove number (BTN-075) | BOT-079 | WP-56 | KV-TG-047 |
| 80 | Delete my data (BTN-076) | BOT-080 | WP-56 | KV-TG-049 |
| 81 | New listing matches an active radar in instant mode | BOT-081 | WP-57 | KV-TG-051 |
| 82 | Digest time of the user (09:00 / 19:00 / 12:00 / 20:00) for radars in digest mode | BOT-082 | WP-57 | KV-TG-053 |
| 83 | End of the user's quiet hours | BOT-083 | WP-57 | KV-TG-052 |
| 84 | Service-news broadcast | BOT-084 | WP-57 | KV-TG-055 |

**Buttons (76).**

| # | Button (audit `04` §4.1) | Button id | Package | Earlier task |
| - | ------------------------ | --------- | ------- | ------------ |
| 1 | web_app, primary button: `📱 Открыть kvadro²` · EN `📱 Open kvadro²` | BTN-001 | WP-52 | KV-TG-014 |
| 2 | callback button: `📡 Включить радар` · EN `📡 Turn on radar` | BTN-002 | WP-52 | KV-TG-014 |
| 3 | callback button: Two of `🇷🇺 Русский` · `🇺🇿 Oʻzbekcha` · `🇬🇧 English` (always the two other languages) | BTN-003 | WP-52 | KV-TG-014 |
| 4 | web_app, primary button: `🏠 Открыть квартиру` | BTN-004 | WP-52 | KV-TG-016 |
| 5 | web_app button: `📱 Открыть приложение` | BTN-005 | WP-52 | KV-TG-018 |
| 6 | callback button: `🔑 Снять надолго` | BTN-006 | WP-54 | KV-TG-029 |
| 7 | callback button: `🌙 Снять посуточно` | BTN-007 | WP-54 | KV-TG-029 |
| 8 | callback button: `🏷 Купить` | BTN-008 | WP-54 | KV-TG-029 |
| 9 | callback button: `Квартира`, `Дом`, `Квартира или дом`, `Комната / подселение`, `Помещение`, `Участок` (set per deal, B… | BTN-009 | WP-54 | KV-TG-029 |
| 10 | callback button: `1` `2` `3` `4+` `1–2` `2–3` `Не важно` (default `✅ Не важно`) | BTN-010 | WP-54 | KV-TG-029 |
| 11 | callback button: `Ташкент` `Ташкентская область` `Андижан` / `Наманган` `Коканд` `Фергана` (current one `✅`) | BTN-011 | WP-54 | KV-TG-030 |
| 12 | callback button: `🏛 Центр` | BTN-012 | WP-54 | KV-TG-030 |
| 13 | callback button: `🏙 Ближе к центру` | BTN-013 | WP-54 | KV-TG-030 |
| 14 | callback button: `🚇 Рядом с метро (до ~1 км)` | BTN-014 | WP-54 | KV-TG-030 |
| 15 | callback button: District name (per-city list, tb l.351-358; two per row, alphabetical) | BTN-015 | WP-54 | KV-TG-030 |
| 16 | callback button: `<Город> целиком` (e.g. `✅ Ташкент целиком`, `Фергана целиком`; legacy `Весь <город>`, reworded by DEC-54) | BTN-016 | WP-54 | KV-TG-030 |
| 17 | callback button: `Готово (N)` | BTN-017 | WP-54 | KV-TG-030 |
| 18 | callback button: `до $<amount>` presets (per city/deal/rooms, §3.6) and `✅ Не важно` | BTN-018 | WP-54 | KV-TG-031 |
| 19 | callback button: `✍️ Своя сумма` | BTN-019 | WP-54 | KV-TG-032 |
| 20 | callback button: `📊 Не дороже рынка` | BTN-020 | WP-54 | KV-TG-031 |
| 21 | callback button: `Все объявления` (default `✅`) · `Без риелторов` · `Только хозяева` | BTN-021 | WP-54 | KV-TG-033 |
| 22 | callback button: `👨‍👩‍👧 Семья` · `👨 Парень / парни` · `👩 Девушка / девушки` · `✅ Не важно` | BTN-022 | WP-54 | KV-TG-033 |
| 23 | callback button: `🐾 Не запрещены` · `🐾 Разрешены` · `✅ Не важно` | BTN-023 | WP-54 | KV-TG-033 |
| 24 | callback button: `◀️ Назад` | BTN-024 | WP-54 | KV-TG-028 |
| 25 | callback button: `✖️ Отмена` | BTN-025 | WP-54 | KV-TG-028 |
| 26 | callback button: `✏️ Сделка` `✏️ Объект` `✏️ Комнаты` `✏️ Районы` `✏️ Бюджет` `✏️ Риелторы` `✏️ Кто живёт` `✏️ Животные…` | BTN-026 | WP-54 | KV-TG-035 |
| 27 | callback button: Relax option, e.g. `✅ Вместе с риелторами` (others unknown, Q-BOT-039) | BTN-027 | WP-54 | KV-TG-034 |
| 28 | callback button: `✅ Сохранить` (primary) | BTN-028 | WP-54 | KV-TG-036 |
| 29 | callback button: `📡 Радар` | BTN-029 | WP-54 | KV-TG-036 |
| 30 | callback button: `➕ Новый радар` | BTN-030 | WP-54 | KV-TG-028 |
| 31 | callback button: `1` … `N` (five per row) | BTN-031 | WP-54 | KV-TG-037 |
| 32 | callback button: `⚡ Сразу` | BTN-032 | WP-54 | KV-TG-037 |
| 33 | callback button: `📬 Подборкой` | BTN-033 | WP-54 | KV-TG-037 |
| 34 | url button: `✉️ Написать в поддержку` (primary) | BTN-034 | WP-52 | KV-TG-018 |
| 35 | web_app, primary button: `📱 Открыть в приложении` (primary) | BTN-035 | WP-53 | KV-TG-022 |
| 36 | callback button: `📍 На карте` | BTN-036 | WP-53 | KV-TG-023 |
| 37 | url button: `🔗 Открыть оригинал` | BTN-037 | WP-53 | KV-TG-022 |
| 38 | callback button: `📷 Ещё N фото` | BTN-038 | WP-53 | KV-TG-023 |
| 39 | callback button: `⭐ В избранное` | BTN-039 | WP-53 | KV-TG-024 |
| 40 | callback button: `★ В избранном` | BTN-040 | WP-53 | KV-TG-024 |
| 41 | callback button: `Это риелтор` | BTN-041 | WP-53 | KV-TG-025 |
| 42 | callback button: `Уже сдано` | BTN-042 | WP-53 | KV-TG-024 |
| 43 | callback button: `↩️ Не сдано` | BTN-043 | WP-53 | KV-TG-024 |
| 44 | callback button: `Скрыть похожие` | BTN-044 | WP-53 | KV-TG-026 |
| 45 | callback button: `📢 Канал @<канал>` | BTN-045 | WP-53 | KV-TG-026 |
| 46 | callback button: `📍 Район <район>` | BTN-046 | WP-53 | KV-TG-026 |
| 47 | callback button: Realtor row (label unknown; «этого риелтора» in the tip text) | BTN-047 | WP-53 | KV-TG-026 |
| 48 | callback button: `✖️ Отмена` | BTN-048 | WP-53 | KV-TG-026 |
| 49 | callback button: `▶️ <название>` / `⏸ <название>` (TXT-BOT-059) | BTN-049 | WP-55 | KV-TG-041 |
| 50 | callback button: `⏸ Пауза` | BTN-050 | WP-55 | KV-TG-042 |
| 51 | callback button: `▶️ Включить` | BTN-051 | WP-55 | KV-TG-042 |
| 52 | callback button: `📬 Присылать подборкой` | BTN-052 | WP-55 | KV-TG-042 |
| 53 | callback button: `📡 Присылать сразу` | BTN-053 | WP-55 | KV-TG-042 |
| 54 | callback button: `🙉 Показать скрытое` | BTN-054 | WP-55 | KV-TG-043 |
| 55 | callback button: `✏️ Изменить` | BTN-055 | WP-55 | KV-TG-044 |
| 56 | callback button: `✅ Сохранить` (primary) | BTN-056 | WP-55 | KV-TG-044 |
| 57 | callback button: `🗑 Удалить` | BTN-057 | WP-55 | KV-TG-043 |
| 58 | callback button: `🗑 Да, удалить` (danger) | BTN-058 | WP-55 | KV-TG-043 |
| 59 | callback button: `✖️ Отмена` | BTN-059 | WP-55 | KV-TG-043 |
| 60 | callback button: `◀️ К списку` | BTN-060 | WP-55 | KV-TG-041 |
| 61 | callback button: `🎉 Да, через kvadro²` | BTN-061 | WP-55 | KV-TG-040 |
| 62 | callback button: `🏠 Да, в другом месте` | BTN-062 | WP-55 | KV-TG-040 |
| 63 | callback button: `🔎 Ещё ищу` | BTN-063 | WP-55 | KV-TG-040 |
| 64 | callback button: `🙅 Больше не ищу` | BTN-064 | WP-55 | KV-TG-040 |
| 65 | callback button: `📢 Telegram-канал` · `🛒 OLX` / `🌐 Uybor, Uysot…` · `🤝 Риелтор` / `👥 Знакомые` · `🪧 На доме, на улице`… | BTN-065 | WP-55 | KV-TG-040 |
| 66 | callback button: `<n>. <комнаты>-комн. квартира · <район> · $<цена>` | BTN-066 | WP-53 | KV-TG-027 |
| 67 | callback button: `🌙 Тихие часы` `📬 Время подборок` `🌐 Язык` `💱 Валюта` `📰 Новости сервиса` · EN `🌙 Quiet hours` `📬 Dige…` | BTN-067 | WP-56 | KV-TG-045 |
| 68 | callback button: `выкл` `22:00–08:00` `23:00–08:00` / `00:00–09:00` `23:00–07:00` · EN `off` · UZ `oʻch.` | BTN-068 | WP-56 | KV-TG-045 |
| 69 | callback button: `09:00` `09:00 и 19:00` / `12:00 и 20:00` `19:00` · EN `and` · UZ `va` | BTN-069 | WP-56 | KV-TG-045 |
| 70 | callback button: `🇷🇺 Русский` `🇺🇿 Oʻzbekcha` `🇬🇧 English` | BTN-070 | WP-56 | KV-TG-045 |
| 71 | callback button: `Доллары, $` `Сумы` · EN `Dollars, $` `Soʻm` · UZ `Dollar, $` `Sumi` | BTN-071 | WP-56 | KV-TG-045 |
| 72 | callback button: `Присылать` `Не присылать` · EN `Send` `Don’t send` · UZ `Yuborish` `Yubormaslik` | BTN-072 | WP-56 | KV-TG-045 |
| 73 | request_contact button: `📱 Поделиться номером` | BTN-073 | WP-56 | KV-TG-046 |
| 74 | reply button: `Отмена` | BTN-074 | WP-56 | KV-TG-046 |
| 75 | callback button: `🗑 Убрать номер` | BTN-075 | WP-56 | KV-TG-047 |
| 76 | callback button: `🗑 Удалить мои данные` | BTN-076 | WP-56 | KV-TG-049 |

**Texts (88).**

| # | Where shown (audit `04` §4.2) | Kind | Text id | Owner package | Also shown by |
| - | ----------------------------- | ---- | ------- | ------------- | ------------- |
| 1 | Description, empty chat (BOT-002) | profile | TXT-BOT-001 | WP-58 | — |
| 2 | Description banner (BOT-002) | image | TXT-BOT-002 | WP-58 | — |
| 3 | Bio (BOT-003) | profile | TXT-BOT-003 | WP-58 | — |
| 4 | Menu button (BOT-004) | label | TXT-BOT-004 | WP-58 | — |
| 5 | Command descriptions (BOT-007) | menu | TXT-BOT-005 | WP-58 | — |
| 6 | Welcome (BOT-012) | message | TXT-BOT-006 | WP-52 | — |
| 7 | Welcome, EN | message | TXT-BOT-007 | WP-52 | — |
| 8 | Third message of `s_<source>--l<id>` | message | TXT-BOT-008 | WP-52 | — |
| 9 | `/app` | message | TXT-BOT-009 | WP-52 | — |
| 10 | Wizard step frame | frame | TXT-BOT-010 | WP-54 | — |
| 11 | Edit-radar step header | frame | TXT-BOT-011 | WP-55 | — |
| 12 | Step 1 | prompt | TXT-BOT-012 | WP-54 | — |
| 13 | Step 2 | prompt | TXT-BOT-013 | WP-54 | — |
| 14 | Step 3 | prompt | TXT-BOT-014 | WP-54 | — |
| 15 | Step 4 | prompt | TXT-BOT-015 | WP-54 | — |
| 16 | Step 4, Tashkent | hint | TXT-BOT-016 | WP-54 | — |
| 17 | Step 4, other cities: (a) region, (b) Andijan/Namangan/Fergana with the city name, (c) Kokand | hint | TXT-BOT-017 | WP-54 | — |
| 18 | Step 5 question by deal | prompt | TXT-BOT-018 | WP-54 | — |
| 19 | Step 5 median line | hint | TXT-BOT-019 | WP-54 | — |
| 20 | Step 5 below-market explanation | hint | TXT-BOT-020 | WP-54 | — |
| 21 | Typed-amount prompt | prompt | TXT-BOT-021 | WP-54 | — |
| 22 | Typed amount not a number | error | TXT-BOT-022 | WP-54 | — |
| 23 | Step 6 | prompt | TXT-BOT-023 | WP-54 | — |
| 24 | Step 7 | prompt | TXT-BOT-024 | WP-54 | — |
| 25 | Step 8 | prompt | TXT-BOT-025 | WP-54 | — |
| 26 | Cancel | message | TXT-BOT-026 | WP-54 | WP-55 (edit cancelled) |
| 27 | Review | message | TXT-BOT-027 | WP-54 | — |
| 28 | Flow estimate | line | TXT-BOT-028 | WP-54 | — |
| 29 | Review, too broad | line | TXT-BOT-029 | WP-54 | — |
| 30 | Review, almost nothing | line | TXT-BOT-030 | WP-54 | — |
| 31 | Review, broaden options | line | TXT-BOT-031 | WP-54 | — |
| 32 | Review closing | line | TXT-BOT-032 | WP-54 | — |
| 33 | Edit screen title | message | TXT-BOT-033 | WP-55 | — |
| 34 | Radar saved | message | TXT-BOT-034 | WP-54 | WP-55 (edited radar saved) |
| 35 | Starter list | message | TXT-BOT-035 | WP-54 | — |
| 36 | First-radar tip | message | TXT-BOT-036 | WP-54 | — |
| 37 | Tip after `⚡ Сразу` | line | TXT-BOT-037 | WP-54 | — |
| 38 | Tip after `📬 Подборкой` | line | TXT-BOT-038 | WP-54 | — |
| 39 | Outdated wizard button | alert | TXT-BOT-039 | WP-51 | every package with callbacks |
| 40 | Free-text review title | message | TXT-BOT-040 | WP-55 | — |
| 41 | Parse note, deal defaulted | line | TXT-BOT-041 | WP-55 | — |
| 42 | Parse note, unknown place | line | TXT-BOT-042 | WP-55 | — |
| 43 | Free text not understood | message | TXT-BOT-043 | WP-55 | WP-52 (non-text messages and the interim free-text reply) |
| 44 | Listing card body | message | TXT-BOT-044 | WP-53 | WP-57 (radar push) |
| 45 | `📍 На карте` venue | venue | TXT-BOT-045 | WP-53 | — |
| 46 | Card, rented by me | line | TXT-BOT-046 | WP-53 | — |
| 47 | Card after takedown | message | TXT-BOT-047 | WP-57 | — |
| 48 | `⭐ В избранное` | toast | TXT-BOT-048 | WP-53 | — |
| 49 | `★ В избранном` | toast | TXT-BOT-049 | WP-53 | — |
| 50 | `📷 Ещё N фото` without photos | toast | TXT-BOT-050 | WP-53 | — |
| 51 | `Скрыть похожие` | toast | TXT-BOT-051 | WP-53 | — |
| 52 | Hide rule saved | toast | TXT-BOT-052 | WP-53 | — |
| 53 | `Это риелтор` | toast | TXT-BOT-053 | WP-53 | — |
| 54 | `Это риелтор` again | toast | TXT-BOT-054 | WP-53 | — |
| 55 | `Уже сдано` | toast | TXT-BOT-055 | WP-53 | — |
| 56 | `↩️ Не сдано` | toast | TXT-BOT-056 | WP-53 | — |
| 57 | `/subs` empty | message | TXT-BOT-057 | WP-55 | — |
| 58 | `/subs` list | message | TXT-BOT-058 | WP-55 | — |
| 59 | Radar title | label | TXT-BOT-059 | WP-55 | — |
| 60 | Radar card | message | TXT-BOT-060 | WP-55 | — |
| 61 | Delete confirmation | message | TXT-BOT-061 | WP-55 | — |
| 62 | `⏸ Пауза` | toast | TXT-BOT-062 | WP-55 | — |
| 63 | `▶️ Включить` | toast | TXT-BOT-063 | WP-55 | — |
| 64 | `📬 Присылать подборкой` | toast | TXT-BOT-064 | WP-55 | — |
| 65 | `📡 Присылать сразу` | toast | TXT-BOT-065 | WP-55 | — |
| 66 | `🙉 Показать скрытое` | toast | TXT-BOT-066 | WP-55 | — |
| 67 | `🗑 Да, удалить` | toast | TXT-BOT-067 | WP-55 | — |
| 68 | Poll | message | TXT-BOT-068 | WP-55 | — |
| 69 | Poll, where | message | TXT-BOT-069 | WP-55 | — |
| 70 | Poll, thanks | message | TXT-BOT-070 | WP-55 | — |
| 71 | Poll replies to kvadro / searching / stopped | message | TXT-BOT-071 | WP-55 | — |
| 72 | `/fav` empty | message | TXT-BOT-072 | WP-53 | — |
| 73 | `/fav` list | message | TXT-BOT-073 | WP-53 | — |
| 74 | `/settings` panel | message | TXT-BOT-074 | WP-56 | — |
| 75 | Any `/settings` option; radar save | toast | TXT-BOT-075 | WP-56 | WP-54 (radar saved), WP-55 (radar edited) |
| 76 | `/owner` intro | message | TXT-BOT-076 | WP-56 | — |
| 77 | `/owner` declined | message | TXT-BOT-077 | WP-56 | — |
| 78 | `/owner` verified, no listings | message | TXT-BOT-078 | WP-56 | — |
| 79 | `/owner` already verified | message | TXT-BOT-079 | WP-56 | — |
| 80 | Number removed | message | TXT-BOT-080 | WP-56 | — |
| 81 | `/owner` with listings found / refusals | message | TXT-BOT-081 | WP-56 | — |
| 82 | `/help` | message | TXT-BOT-082 | WP-52 | — |
| 83 | `/privacy` | message | TXT-BOT-083 | WP-56 | — |
| 84 | Delete-my-data confirmation / result | message | TXT-BOT-084 | WP-56 | — |
| 85 | `/ping` | message | TXT-BOT-085 | WP-52 | — |
| 86 | Radar push | message | TXT-BOT-086 | WP-57 | — |
| 87 | Digest | message | TXT-BOT-087 | WP-57 | — |
| 88 | Service news | message | TXT-BOT-088 | WP-57 | — |

**Totals per package.**

| Package | Handlers | Buttons | Texts |
| ------- | -------- | ------- | ----- |
| WP-50 | 0 | 0 | 0 |
| WP-51 | 4 | 0 | 1 |
| WP-52 | 18 | 6 | 6 |
| WP-53 | 7 | 15 | 14 |
| WP-54 | 19 | 28 | 27 |
| WP-55 | 13 | 17 | 21 |
| WP-56 | 10 | 10 | 10 |
| WP-57 | 5 | 0 | 4 |
| WP-58 | 8 | 0 | 5 |
| Total | 84 | 76 | 88 |

## Tests

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `ProfileSyncTest` | the fake returns the desired profile → `diff` exit 0, "no changes"; a different Russian command list → `diff` lists it, `sync` calls `setMyCommands` for `ru` once; a missing Uzbek list → set; `sync` twice → no write the second time; `APP_ENV=production` without the switch → refused, no `set*` call; with the switch and without `--approved` → refused; with both → applied; a local run against the production username → refused; `dump` → JSON without a token string; a description over the limit → validation error before any call; `dev036` on (`todo`) → `/ping` absent from every list |
| 2 | `ActionLogEventsTest` | `/start` with a tagged payload → `bot_started` with `source` and the three flags, `bot_command` with `start`; `/foo` → `bot_command` with `unknown`; a wizard to save → one `bot_callback` per press and one `bot_radar_created`; a free text → `bot_text_parsed`, and no column holds the text; an outdated button → `outcome` `stale`; an instant card, then a `403` → `bot_alert_sent`, `bot_alert_blocked`; `/owner` with the own contact → `bot_owner_verified`, no phone or hash; `📞 Показать номер` → `bot_card_action` with `op` `phone` and one `contact_disclosed` row of WP-47 with channel `bot`, neither holding the number; an unknown property → dropped; a user erased in the same update → no row; the rows are written after the Bot API calls of the update |
| 3 | `BotAnalyticsTest` (arch) | only `BotEvents` uses `ActionLogger` in the bot namespaces |
| 4 | `BotCoverageTest` | the three totals; a transcript removed from the fixture → failure naming the id; exactly the listed exceptions |
| 5 | `BotInjectionTest` | every corpus entry rendered literally in the four renderers; `FakeBotApi` accepts the HTML |
| 6 | `BotForgeryTest` | per action: foreign radar, foreign `sid`, 65 bytes, `k2:`, value outside the set → no state change |
| 7 | `BotLocaleSweepTest` | uz and en replays: no raw key, no unfilled placeholder, no legacy brand word |
| 8 | `InterimListTest` | empty list; no action bound to `InterimHandler` |
| 9 | `RadarSwitchSweepTest` | the list of marked registrations is exact; with radars off every radar entry answers `bot.radar.soon` and creates nothing, every other scenario is unchanged |

## Acceptance checklist

- [ ] `telegram:profile diff` exits 0 on the staging bot and on the production bot after the production track's sync.
- [ ] In Telegram, on each of the two bots: the name, the description with its picture before the first `/start`,
      the bio, the menu button and the avatar are HOMI's, in ru, uz and en clients.
- [ ] The `/` menu shows ten commands with descriptions in the client's language, and follows a language switch
      made in the bot.
- [ ] The profile opens the Mini App and the privacy page; inline mode shows nothing; the bot cannot be added to a
      group.
- [ ] `BotCoverageTest` prints `85/85 handlers, 76/76 buttons, 88/88 texts` and names four exceptions.
- [ ] The injection, forgery, locale-sweep, interim-list and radar-switch tests are green.
- [ ] A sample of the action log on staging after the pass shows the eleven event groups (and `contact_disclosed`
      for the numbers shown) and no text, phone, name or Telegram id in any property.
- [ ] `docs/testing/bot-pass.md` holds a complete run for staging and for production: every block, four clients,
      three languages as the table says, each line pass or an accepted difference signed by the reviewer.
- [ ] The acceptance checklists of WP-52 … WP-57 are all ticked and signed (`25` §14 item 3).
- [ ] `make ci-backend` is green.

## As built (part A, 2026-12-13)

Part A is steps 1–4 (L1), built by Codex: build `6fcbf12e`, fix round `b7f90595`. The lead fixed tests at the gate
(`70309a7e`, `503ea6d6`). After a second security pass on the fix round (no High or Medium), the lead also changed
these in `47bd33bb`:
- `VoteRealtor` keeps its earlier reply to a vote; only the event is change-only.
- A Pgsql case pins `FOR KEY SHARE`.
- `PrivacyDeleteTest` sees the real flush.
- `--by` is a short handle (`^[A-Za-z0-9._@-]{1,64}$`).
- A sync that fails on its first write logs `telegram.profile.sync_failed` with the failed setting's name.
- The string scan of the architecture test is case-insensitive and covers all four analytics names.

**Profile**
- `config/telegram_profile.php`; `App\Telegram\Profile\{BotProfile,BotProfileSync,ProfileChange}`.
- `telegram:profile dump|diff|sync` (`ProfileCommand`), with these guards:
  - outside `local` and `testing`, `sync` needs `--approved`, `TELEGRAM_PROFILE_SYNC_ALLOWED` and `--by=`;
  - locally it refuses a protected username, read from `getMe`;
  - it stops on an unset Mini App address, and outside local on an empty support contact;
  - writes are one second apart;
  - one audit line `telegram.profile.synced` holds the names of the settings changed, never their values.
- Bot API 10.5: `setMySettings` on `TelegramBot` and `FakeBotApi`. The fake is stateful for the profile getters.

**Events**
- `App\Telegram\Analytics\BotEvents`:
  - one scope per update or job, bound to one user;
  - outside a scope `add()` keeps nothing;
  - the flush runs after the replies and only for a user row that still exists, under `FOR KEY SHARE` with a 2 s
    `lock_timeout`;
  - inside a caller's transaction the batch is discarded;
  - every failure is caught and counted (`bot_events_write_failed_total`).
- The `bot_*` names are in `config/analytics.php` `events` and `server_only`. The `bot_callback.action` set equals
  the registry's callback codes (U14).
- The emitters are the ones L5 names. Events that record a change are written only when something changed (U11).
- `bot_owner_verified.outcome` is `verified` or `refused` (U10).
- To report what changed, these return it now: `FavoriteService::add|remove`, `HiddenService::record|unhide`,
  `VoteService::report|withdraw`, `RadarHideRuleService` and `OwnerVerificationService::remove`. The API's answers
  are unchanged.

**Tests**
- New: `ProfileSyncTest`, `ActionLogEventsTest` (one case per emitter), `tests/Arch/BotAnalyticsTest` (the
  directories, an app-wide allowlist and a string scan), and `tests/Pgsql/BotEventsLockTest` (U1 lock timeout; U4
  erasure race in both orders).
- `ActionLogTestDatabase::ignoreTestTransaction()` lets a test see the flush through `RefreshDatabase`'s
  transaction.

**Lead's gate on `47bd33bb`**
- Full suite: 9 712 tests, 9 556 passed, 156 skipped, 0 failed.
- Pgsql alone: 124 of 124.
- phpstan 0; Pint; `npm run check`.
- Mutations M1–M15, each caught:
  - the erased-user guard;
  - the in-transaction discard;
  - the env allowlist;
  - the audit line;
  - the support stop;
  - the two no-op mode emits;
  - the owner label;
  - the `ok` callback emit;
  - the favourite no-op;
  - an architecture import;
  - a table literal;
  - the action set;
  - an extra stale row;
  - the owner-removal no-op.
- After the re-review, three more:
  - `FOR SHARE` in place of `FOR KEY SHARE`, caught by the new Pgsql case;
  - the `sync_failed` line, caught;
  - the `--by` pattern, caught.
- One mutation survived: an unconditional `agent` emit in `VoteRealtor`. In practice it is equivalent, because a
  vote that changes nothing is reached only when the card's own vote flag is stale, which a test cannot set up.

**Production track**
- Nothing at deploy: no migration, no queue, no cron.
- Before the first `sync` on an environment: set `TELEGRAM_SUPPORT_USERNAME`. Then run `telegram:profile diff`,
  `TELEGRAM_PROFILE_SYNC_ALLOWED=true` in the vault, `telegram:profile sync --approved --by=<who>`, set the switch back
  to `false` (record both vault changes), and `diff` again, which must exit 0.
- The BotFather lines in `docs/infrastructure/telegram-webhook.md`, section "Bot profile".
- An alert on `bot_events_write_failed_total`.

## As built (part B, 2026-12-14)

**The gate.**
- `tests/Fixtures/Bot/coverage.json` and `BotCoverageTest` check that every legacy id has exactly one source: a
  transcript, a named `spec` test or one of the five L6 exceptions.
- The test prints `91/91 handlers, 76/76 buttons, 88/88 texts` and fails when:
  - an id is missing, or claimed by a transcript that does not assert it (V1, V3);
  - an owner is unknown (V4);
  - a `spec` test is absent, marked `skip` or `todo`, or does not match by its exact name (V4).
- Six `spec` ids that L6 does not name are accepted (V6).

**The remaining tests.**
- `BotInjectionTest` (SEC-REQ-020):
  - five corpus values plus handles with `/`, `?`, `#` and `+x`, and a value of about 120 characters;
  - run through the card (text, photo caption, withdrawn), the starter list, the digest, the radar card, every
    data-carrying keyboard and one end-to-end send.
- `BotForgeryTest` (SEC-REQ-011, SEC-REQ-014):
  - every op of every callback action that carries an id, with a positive control that proves its effect;
  - after each press, the allowed calls only, and an unchanged snapshot of the whole schema;
  - another user's contact request never discloses the phone (V10).
- `BotLocaleSweepTest`: all 64 transcripts are replayed in `uz` and `en` and scanned for raw keys, unfilled or glued
  placeholders and legacy brand words.
- `RadarSwitchSweepTest`: the ten `radarMarked()` registrations, plus every transcript placed in exactly one of three
  lists, with radars off.
- `InterimListTest`: L8. `InterimHandler`, its fallback branch and `bot.interim_commands` are gone.
- `ListingCardDataTest`: the post link (V12).

**Production changes.**
- `ListingCardData::postUrl()` (V12): it returns null unless the channel handle matches
  `^[A-Za-z][A-Za-z0-9_]{3,31}$` and the post id is positive. A malformed source gets no «Оригинал» button.
- The push heading is `card.radar_line` (V21). It sits behind `delivery.show_radar_title`, which is off.
- The dead key `interim.use_app` and the interim branch of `CommandFallback` are removed (L8, V19).

**`docs/testing/bot-pass.md`.** The empty pass record, with preconditions L10. On production, every button that writes
runs only on a test owner's native listing. It also sets the screenshot redaction, storage and deletion rules (V17,
F1, F2) and the sync-switch procedure (V18, F3).

**How it was built.**
- **Codex** started the build (`50cdcc58`) and ran out of quota.
- **Gemini** finished it (`5ccd2ec9`) and ran both fix rounds (V1–V20 in `4fda1e19`; W1–W9 in `1bb660dd`).
- **The lead** added V21 and made the F1–F3 document fixes.
- **Reviews:** a specification review and two security reviews, none with a High. The only Medium after the first
  round was in the pass document, and it is fixed.

**Checks on `1bb660dd`:**

| Check | Result |
| ----- | ------ |
| `php artisan test --compact --parallel` | 10 009 tests: 9 853 passed, 156 skipped, 0 failed |
| `phpstan` | 0 errors |
| Pint | passed |
| `npm run check` | passed |
| Pgsql suite, run alone | 124/124 (on `4fda1e19`; this round changed no Pgsql test) |

**Mutations.** All were caught except two equivalent mutants and two cases outside the sweep:
- **Gemini (eight):**
  - V12, V10, V9, V3;
  - W2, W3, W7, W9.
- **The lead:**
  - raw heading, two radar marks, an unfilled and a glued placeholder in `en`;
  - title escaping, which the renderer tests catch;
  - V21's revert.

Unfilled placeholders in `card.radar_line` and in the digest's "more" line survive, because no transcript renders
those texts in `en`. One sits behind a switch that is off; the other shows only after 30 rows. This is a known limit
of the sweep, not of the test.

## Handoff

### Part A (Codex build)

Implemented steps 1–4. There were no departures from L1–L10. A router rejection with no registered
action stores `outcome=stale` with the action omitted. A bare or unrecognized start uses the catalogue's
`unknown` source. A confirmed contact reply keeps WP-47's `contact_disclosed` before the reply and adds
the bot action in the batch afterward. Delivery flushes the batch after saving the outbox outcome.

Files changed, relative to `backend/` except the two documentation files

- `config/{telegram_profile,telegram,analytics}.php`
- `app/Console/Commands/Telegram/ProfileCommand.php`, `app/Telegram/Profile/{BotProfile,BotProfileSync,ProfileChange}.php`,
  `app/Telegram/Client/TelegramBot.php`, `tests/Support/Telegram/FakeBotApi.php`
- `app/Telegram/Analytics/BotEvents.php`, `app/Telegram/Updates/UpdateRouter.php`,
  `app/Jobs/Radar/DeliverRadarItems.php`, `app/Jobs/Telegram/{ParseUserQuery,TranscribeVoiceQuery}.php`
- `app/Services/Delivery/{CardSender,TelegramRadarSender}.php`, `app/Services/Telegram/LanguageSwitcher.php`
- `app/Telegram/Conversations/RadarWizard/SaveRadar.php`,
  `app/Telegram/Handlers/{StartCommand,FirstRadarTip,FoundPoll,UserQueryAnswer}.php`
- `app/Telegram/Handlers/Card/{ToggleFavourite,MarkRented,VoteRealtor,HideSimilar,ShowOnMap,ShowPhotos,ShowContact}.php`
- `app/Telegram/Handlers/Subs/{RadarEdit,RadarDelete,RadarStateActions}.php`,
  `app/Telegram/Handlers/Owner/{ContactMessage,OwnerRemoveCallback}.php`,
  `app/Telegram/Handlers/Requests/RequestAnswerCallback.php`
- `tests/Feature/Bot/{ProfileSyncTest,ActionLogEventsTest}.php`, `tests/Arch/BotAnalyticsTest.php`,
  `tests/Feature/Analytics/ActionLoggerCatalogueTest.php`
- `docs/infrastructure/telegram-webhook.md` and this handoff

Checks ran from `backend/`. Pest used the checked-in SQLite test environment, a generated `APP_KEY`,
and disposable Laravel storage. Telegram calls used `FakeBotApi`.

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` exited 2.
  Pest reported `"result":"failed","tests":9640,"passed":9463,"assertions":90846,"duration_ms":137472,"failed":21`,
  `"errors":4`, and `"skipped":152`. Twenty assertions in `StaleCallbackTest` and one in
  `UpdateRouterTest` expect zero database writes and now see the required `insert into "user_action_log"`.
  Three `PrivateMediaAccessTest` cases and the sticker file-upload case in `StickerRegistryTest` hit
  `Operation not permitted` on their hard-coded `backend/storage` paths. The earlier test assertions were kept
  as directed. The lead needs to approve adjusting their write checks and rerun the unrestricted suite.
- The full-suite rerun on the final files excluded the three private-media cases. The sticker case still
  matched the filter and hit the same sandbox restriction. Pest reported
  `"result":"failed","tests":9637,"passed":9463,"assertions":90851,"duration_ms":131995,"failed":21`,
  `"errors":1`, and `"skipped":152` with the same router assertion failures.
- `vendor/bin/phpstan analyse --memory-limit=2G` exited 1 with
  `Failed to listen on "tcp://127.0.0.1:0": Operation not permitted (EPERM)`.
  Serial retry with `--debug --no-progress --error-format=table` exited 0.
  `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test` exited 0. `{"tool":"pint","result":"passed"}`
- The focused Pest run of `ProfileSyncTest`, `ActionLogEventsTest`, `ActionLoggerCatalogueTest`, and
  `BotAnalyticsTest` exited 0.
  `{"tool":"pest","result":"passed","tests":64,"passed":64,"assertions":457,"duration_ms":2251}`
- `vendor/bin/pint --dirty --format agent` exited 1 with
  `The [--dirty] option is only available when using Git.` Pint ran on all edited PHP files.
  Git reported `fatal: gitfile does not point to a valid repository`, so branch and diff verification were unavailable.
- `make ci-backend` — not run because its OpenAPI step writes the protected contract file.
  PostgreSQL, Redis, and live Bot API checks — not run in this sandbox.

### Part A fix round (Codex)

Implemented U1–U19. The PostgreSQL lock and erasure-race tests are ready for the lead to run.
Paths in the table are relative to `backend/`.

| Decision | Status and location |
| --- | --- |
| U1 | Done in `app/Telegram/Analytics/BotEvents.php` with `FOR KEY SHARE` and a 2 s local PostgreSQL lock timeout. `tests/Pgsql/BotEventsLockTest.php` checks the counter and the sealed update while another connection holds `FOR UPDATE`. |
| U2 | Done in `BotEvents::scope()` and `flush()`. `ActionLogEventsTest.php` checks the event count, failure counter and continued caller transaction. The transaction diagnostic uses notice level. |
| U3 | Done in `BotEvents::add()`, with a regression case in `ActionLogEventsTest.php` and the scope rule for part B under Action-log events. |
| U4 | Done in `tests/Pgsql/BotEventsLockTest.php`. Both orders use `concurrently()` and check that the erased user's log rows are gone. |
| U5 | Done in `tests/Arch/BotAnalyticsTest.php`. The tests enforce the two dependency allowlists and scan PHP literals. |
| U6 | Done in `ProfileCommand.php` and `ProfileSyncTest.php`, including `prod`, an empty environment, and staging without approval. |
| U7 | Done in `ProfileCommand.php`, `BotProfileSync.php` and `ProfileSyncTest.php`. The audit records successful changes and includes partial and no-drift runs. |
| U8 | Done in `ProfileCommand.php`, `ProfileSyncTest.php`, the production handoff above, and the Telegram webhook runbook. |
| U9 | Done in `ProfileSyncTest.php`. Boundary tests cover all text sizes, command names, descriptions and command count. |
| U10 | Done in `ContactMessage.php` and `config/analytics.php`. The owner verification event has the two approved outcomes. |
| U11 | Done in the radar, owner and card handlers. Mutators expose their write result to the bot. Map analytics waits for the returned venue message. `ActionLogEventsTest.php` checks duplicate presses and a refused venue. |
| U12 | Done in `UpdateRouter.php` and `ActionLogEventsTest.php`. A valid switch-closed callback records `ok`. |
| U13 | Done in `StartCommand.php`, `config/analytics.php`, the Action-log events section above and `ActionLogEventsTest.php`. Tests pin the bare start, resumed twin, query limits, two poll steps and instant delivery. |
| U14 | Done in `HandlerRegistry::callbackActions()` and `ActionLogEventsTest.php`, which compares the populated registry and catalogue. |
| U15 | Done in `ActionLogEventsTest.php`. Emitter cases assert the exact action-log properties. |
| U16 | Done in `ActionLogEventsTest.php`. The synchronous erasure runs on `pv:dly` and checks for an empty log and an unset failure counter. |
| U17 | Done in `ActionLogEventsTest.php`. The exception case checks the `Done` ledger row, class-only diagnostic and absence of the planted text. |
| U18 | Done in `StaleCallbackTest.php` and `UpdateRouterTest.php`. The SQL exclusion is an anchored action-log insert. The row 5 test handler checks access in `accepts()`, so the router records its rejection as `stale`. |
| U19 | Done in `ActionLogEventsTest.php`. It confirms which file id reached `getFile` and asserts its absence from all action-log rows. |

Files changed, relative to `backend/` except the documentation

- `app/Telegram/Analytics/BotEvents.php`, `app/Telegram/Updates/{HandlerRegistry,UpdateRouter}.php`, and `config/analytics.php`
- `app/Console/Commands/Telegram/ProfileCommand.php` and `app/Telegram/Profile/BotProfileSync.php`
- `app/Telegram/Handlers/{StartCommand,FirstRadarTip}.php`, `app/Telegram/Handlers/Subs/RadarStateActions.php`, and
  `app/Telegram/Handlers/Owner/{ContactMessage,OwnerRemoveCallback}.php`
- `app/Telegram/Handlers/Card/{ToggleFavourite,MarkRented,VoteRealtor,HideSimilar,ShowOnMap}.php` and
  `app/Telegram/Replies/{Responder,SendVenue}.php`
- `app/Services/Owner/OwnerVerificationService.php`, `app/Services/Personal/{FavoriteService,HiddenService,ReportOutcome,VoteService}.php`,
  and `app/Services/Radar/RadarHideRuleService.php`
- `tests/Arch/BotAnalyticsTest.php`, `tests/Feature/Bot/{ActionLogEventsTest,ProfileSyncTest,StaleCallbackTest,UpdateRouterTest}.php`,
  `tests/Pgsql/BotEventsLockTest.php`, and `tests/Support/Bot/ActionLogTestDatabase.php`
- `docs/infrastructure/telegram-webhook.md` and this spec

The SQLite checks used a temporary backend with the committed test settings, a disposable key, temporary
storage, and fake Telegram replies. The action-log tests subtract Laravel's isolation transaction from the
facade's reported level. Explicit caller transactions still reach the guard. The default PHPStan run and the
direct worktree Artisan run were **not run** because the former opens a parallel worker socket and the latter
loads the unavailable local environment file. The serial and isolated alternatives exercised the same PHP sources.

U16 mutation, using the final code in the isolated backend. Removing the `$live === null` guard gave
`"tests":1,"passed":0,"assertions":7,"failed":1` (exit 1). The expected unset counter was `[]` and the observed
counter was `['_'=>1]`. Restoring the guard gave exit 0.

```text
{"tool":"pest","result":"passed","tests":1,"passed":1,"assertions":8,"duration_ms":854}
```

Checks

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --exclude-testsuite=Pgsql`
  exited 0 in the isolated SQLite backend.
  `{"tool":"pest","result":"passed","tests":9582,"passed":9550,"assertions":105995,"duration_ms":131570,"skipped":32}`
- `vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress --error-format=table` exited 0.
  `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test` exited 0. `{"tool":"pint","result":"passed"}`
- Focused Pest run of the changed feature and architecture tests, `SettingsPanelTest` and
  `RadarHideRuleServiceTest` exited 0.
  `{"tool":"pest","result":"passed","tests":242,"passed":240,"assertions":16808,"duration_ms":5701,"skipped":2}`
  The two skips are existing DEV-035 todos.
- `php -l tests/Pgsql/BotEventsLockTest.php` exited 0.
  `No syntax errors detected in tests/Pgsql/BotEventsLockTest.php`
- `vendor/bin/pint --dirty --format agent` exited 1.
  `The [--dirty] option is only available when using Git.` Pint ran on the explicit PHP paths instead.
  `git status --short --branch` failed with `fatal: gitfile does not point to a valid repository`.
- `make ci-backend` was **not run** because its OpenAPI export writes the protected contract.
  The PostgreSQL tests, Redis-backed tests and live Telegram calls were **not run** in the sandbox.

The initial isolated suite exhausted the `536870912`-byte PHP memory limit. The architecture check now parses
only candidate files. The next run surfaced the existing hide-rule service return contract and the settings
test's warning assertion. The boolean return contract is preserved and the transaction-skip diagnostic uses
notice level. A later full run before the notice fix reported one failing settings test. The final harness
included the contract fixtures, isolated storage and CLI OPcache.

### Part B (Codex build, finished by Gemini)

Finished steps 5–9 of the specification (steps 1–8 of the part B brief) on top of Codex's partial commit `50cdcc58`.

Status by brief step

| Step | Scope | Status |
| ---- | ----- | ------ |
| 1 | `tests/Fixtures/Bot/coverage.json` | Done (`50cdcc58`; audited all 255 IDs against WP-58 owner tables with 0 mismatches and the exact 5 L6 exceptions). |
| 2 | `covers` across transcripts (L7) | Done (`50cdcc58`; 64 pinned transcripts, 3 moderation transcripts keep empty `covers`, no new transcripts needed). |
| 3 | `tests/Feature/Bot/BotCoverageTest.php` | Done (`50cdcc58`; extended with exception-not-in-transcript guard and negative test failing with the ID when a transcript is removed). |
| 4 | `injection-corpus.json`, `BotInjectionTest`, `BotForgeryTest` | Done (`50cdcc58`; audited all 5 payloads across 4 renderers and all 15 callback actions). |
| 5 | `BotLocaleSweepTest` | Done (`50cdcc58`; fixed the 4 failing English cases across 4 transcripts so all 128 `uz`/`en` cases pass). |
| 6 | L8 interim deletion and `InterimListTest` | Done (`50cdcc58`; updated `docs/infrastructure/telegram-webhook.md` to remove the deleted `InterimHandler`/`bot.interim_commands` note). |
| 7 | `RadarSwitchSweepTest` (L9) | Done (added `HandlerRegistry::radarMarked()` and `RadarSwitchSweepTest.php`). |
| 8 | `docs/testing/bot-pass.md` (L10) | Done (new document with WP-57/WP-58/WP-89 preconditions, linked checklists, empty Staging and Production run tables). |

Files changed beyond `50cdcc58` (relative to `backend/` unless starting with `docs/`)

- `app/Telegram/Updates/HandlerRegistry.php` — added `radarMarked()` returning all registrations carrying `radar: true`.
- `tests/Feature/Bot/BotCoverageTest.php` — extracted `validateBotCoverage()`, prevented exceptions from being claimed by transcripts, and added a test proving a missing transcript fails naming the ID (`BOT-013`).
- `tests/Feature/Bot/RadarSwitchSweepTest.php` (new) — asserts the exact ten radar-marked registrations (L9), exercises all ten with `radar.creation_enabled` off (including pre-switch conversation preservation), checks stale-before-soon alerts on forged/stale radar callbacks, verifies step 1 of all 12 wizard/radar-screen transcripts returns `bot.radar.soon` with no radar/conversation/`llm_calls` rows, replays 42 non-radar transcripts unchanged, and verifies `card-hide-similar` refuses to save a hide rule (`card.hide.no_radar`, 0 `radar_hide_rules` rows).
- `tests/Fixtures/Bot/transcripts/{found-poll,radar-card,radar-edit,subs}.json` — fixed five `by_locale.en` radar titles (`apartment` → `flat`).
- `docs/infrastructure/telegram-webhook.md` — updated `commandFallback` row after L8 removed `InterimHandler` and `bot.interim_commands`.
- `docs/testing/bot-pass.md` (new) — manual pass document with L10 preconditions and empty Staging/Production run tables.
- `docs/migration/wave-1/WP-58-bot-profile-tests.md` — this handoff section.

Coverage totals printed by `BotCoverageTest`

```text
91/91 handlers, 76/76 buttons, 88/88 texts
BOT-009 — The avatar is set in BotFather and checked during the Telegram pass.
BOT-035 — The payload belongs to the separate support bot.
BOT-091 — The realtor waitlist notification is deferred to a later broadcast.
TXT-BOT-002 — The description picture is set in BotFather and checked during the Telegram pass.
TXT-BOT-088 — The team supplies the content for each service-news broadcast.
```

Four English locale-sweep failures

- `found-poll (en)`, `radar-card (en)`, `radar-edit (en)` and `subs (en)` failed in `Conversation::pressIn()` looking for `▶️ Rent · apartment · …`.
- Root cause: sweep expectation error in the four transcripts, not a bot defect. `RadarTitle` uses `bot.wizard.context.object.flat`, which is `flat` in `lang/en/bot.php` (consistent with `bot.subs.title.object.flat`, the captured English welcome copy, and `SubsCommandTest`'s English assertion `'Rent · flat · Tashkent · up to $800/month'`).
- Fix: updated all five hand-translated `by_locale.en` radar title strings in `found-poll.json`, `radar-card.json`, `radar-edit.json` (lines 88 and 274) and `subs.json` from `apartment` to `flat`.

Defects and departures

- Defects in production bot replies/handlers: none found. Only the four transcripts' `by_locale.en` button labels and the stale `InterimHandler` documentation line in `docs/infrastructure/telegram-webhook.md` needed correction.
- Departures:
  - Added read-only `HandlerRegistry::radarMarked()` (same pattern as U14's `callbackActions()`) so `RadarSwitchSweepTest` verifies the ten marked registrations without reflection.
  - Six non-L6-listed IDs (`BOT-058`, `BTN-054`, `TXT-BOT-029`, `TXT-BOT-030`, `TXT-BOT-066`, `TXT-BOT-071`) stay `spec` in `coverage.json` (as built in `50cdcc58`), pointing to existing Pest feature tests rather than adding runner features (`leaveChat`) or duplicate transcripts.
  - `card-hide-similar.json` is tested in its own case in `RadarSwitchSweepTest` (opening the card and submenu unchanged, then refusing to write a hide rule with `card.hide.no_radar`) because hide rules are radar writes disabled by DEC-51 (`HideSimilarTest`).

Checks (run from `backend/` in the sandbox; `backend/storage` is denied by the sandbox and loopback sockets fail with `EPERM`, so Pest and PHPStan used disposable storage `/tmp/homi-test-storage`)

- Direct `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` (without `LARAVEL_STORAGE_PATH`): exited 1 (`UnexpectedValueException: The stream or file ".../backend/storage/logs/laravel.log" could not be opened in append mode: Operation not permitted`).
- `LARAVEL_STORAGE_PATH=/tmp/homi-test-storage VIEW_COMPILED_PATH=/tmp/homi-test-storage/framework/views APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --exclude-testsuite=Pgsql`: exited 2 — 0 failures, 9 767 passed, 32 skipped, 4 sandbox errors on hard-coded `backend/storage` paths (`PrivateMediaAccessTest` ×3, `StickerRegistryTest` ×1):
  `{"tool":"pest","result":"failed","tests":9803,"passed":9767,"assertions":131160,"duration_ms":180449,"errors":4,...,"skipped":32}`
- Focused WP-58 part B run (`BotCoverageTest`, `BotForgeryTest`, `BotInjectionTest`, `BotLocaleSweepTest`, `InterimListTest`, `RadarSwitchSweepTest`, `TranscriptTest`, `BotConfigTest`) with disposable storage: exited 0:
  `{"tool":"pest","result":"passed","tests":372,"passed":372,"assertions":37290,"duration_ms":16415,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 — The avatar is set in BotFather and checked during the Telegram pass.","BOT-035 — The payload belongs to the separate support bot.","BOT-091 — The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 — The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 — The team supplies the content for each service-news broadcast."]}`
- `vendor/bin/phpstan analyse --memory-limit=2G` (without disposable storage): exited 1 (`InvalidArgumentException: Please provide a valid cache path.`). With disposable storage in parallel mode: exited 1 (`Connection to tcp://127.0.0.1:... failed: Operation not permitted (EPERM)`).
- `LARAVEL_STORAGE_PATH=/tmp/homi-test-storage VIEW_COMPILED_PATH=/tmp/homi-test-storage/framework/views LOG_CHANNEL=null vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress --error-format=table`: exited 0:
  `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test`: exited 0:
  `{"tool":"pint","result":"passed"}`
- `Pgsql` suite, `PrivateMediaAccessTest`, `StickerRegistryTest` file-upload case, and unrestricted full-suite run: **not run** in this sandbox (no PostgreSQL; `backend/storage` denied). Lead to run the unrestricted full suite and `Pgsql` gate.

### Part B fix round

Applied decisions V1–V20 on branch `feat/wp-58-bot-coverage`. Paths below are relative to `backend/` unless starting with `docs/`.

Status by decision

| Decision | Status and location |
| -------- | ------------------- |
| V1 | Done with noted departures below: dropped `BOT-011` from `transcripts/app.json` and `coverage.json`; dropped `TXT-BOT-007` from ru-only `handoff.json`, `owner-phone-closed.json`, `owner-phone-old-client.json`, `start-payloads.json`, and `coverage.json`; restored `BTN-073` and `BTN-074` to all four `owner-phone-*` transcripts asserting that reply keyboard (`owner-phone-closed.json`, `owner-phone-not-own.json`, `owner-phone-not-uz.json`, `owner-phone-old-client.json`) and `coverage.json`; added `caption_contains` on `bot.card.body.title` in `push.json` (see departure/defect below for `bot.card.radar_line`). |
| V2 | Done in `tests/Fixtures/Bot/coverage.json`: `BTN-054` `spec` now points at `tests/Feature/Bot/RadarHiddenRulesDeleteTest.php` (`clears every hide rule at once with the toast, and the card loses the 🙈 line and the button`). |
| V3 | Done in `tests/Feature/Bot/BotCoverageTest.php` (`spec` ids may not also be claimed by transcripts, with a negative test) and `transcripts/{language,settings,out-of-scope}.json`: dropped `BOT-025` from `language.json` and `settings.json`; confirmed `out-of-scope.json` does not send an out-of-flow contact and dropped `BOT-057` from it (`BOT-057` stays `spec`). |
| V4 | Done in `tests/Feature/Bot/BotCoverageTest.php`: restricted `owner` to the 10 packages in the WP-58 tables (`WP-51`…`WP-58`, `WP-88`, `WP-89`), updated `botCoverageSpecNames()` to walk each test's call chain and exclude `skip`/`todo`, computed the totals line from the validated sets, and added tests for unknown owner and `skip`/`todo` exclusion. |
| V5 | Done in `tests/Support/Bot/Transcript.php`: moved the WP-51…WP-56 transcript format doc comment onto `Transcript`, documenting `sweep` and `by_locale`. |
| V6 | Accepted as built (no changes beyond V2 for `BTN-054`). |
| V7 | Done in `tests/Feature/Bot/BotForgeryTest.php`: added `(action, op)` pairs for all `sb` verbs (`OPS`, `DEV033`, `rr`), all `CardCallback::OPERATIONS`, all `rq` verbs (`RequestMessageRenderer::ACTIONS`), `mo` (`hd`, `hdy`, `hdn`), `pv` (`dly`, `dln`), `wz` (`s1`, `bk`, `cx`, `ed`, `sv`), `tp` (`in`, `dg`) and `ln` (`f`, `s`, `n`), plus a constant-completeness test against `CardCallback::OPERATIONS`, `RequestMessageRenderer::ACTIONS` and `SubsCommand` ops. |
| V8 | Done in `tests/Feature/Bot/BotForgeryTest.php`: every foreign `(action, op)` case (and V10) runs a positive control with the actor's own id first and asserts it does not get `stale.alert`. |
| V9 | Done in `tests/Feature/Bot/BotForgeryTest.php`: malformed presses (`65 bytes` = valid payload padded to 65 bytes, `k2:` prefix, outside options) across all 15 callback actions allow only `answerCallbackQuery` (`stale.alert`) and at most one empty `editMessageReplyMarkup`, with both actor and victim rows and drafts snapshotted. |
| V10 | Done in `tests/Feature/Bot/BotForgeryTest.php`: seeded a `Given` request for the victim on stub listing `100001`; pressing `cd:<n>:ct:<victimRequestId>` answers `stale.alert`, leaks no stub phone digits in any call, writes no `contact_disclosed` row for the actor, and changes no table. |
| V11 | Done in `tests/Feature/Bot/BotForgeryTest.php`: `forgerySchemaSnapshot()` snapshots every table from `Schema::getTableListing(schemaQualified: false)` minus `telegram_updates`, `cache`, `cache_locks`, `jobs`, `failed_jobs`, monthly partitions folded into parent, and the actor's `user_action_log` rows. |
| V12 | Done in `app/Telegram/Rendering/ListingCardData.php` (`postUrl()` validates `^[A-Za-z][A-Za-z0-9_]{3,31}$` and `$sourcePostId >= 1`) and `tests/Unit/Telegram/ListingCardDataTest.php` (19 cases covering `+invite`, `share/url?url=…`, `a/b`, `x?y`, `x#y`, 33-char handle, boundaries, non-positive post ids, and valid handles). |
| V13 | Done in `tests/Fixtures/Bot/injection-corpus.json` (added `/`, `?`, `#`, `+x`, and a 120-char value ending in `&`) and `tests/Feature/Bot/BotInjectionTest.php` (keyboard `url` & `web_app.url` invariants, raw button labels on `hideSubmenu`/`radarChoice`/`RadarListKeyboard`, photo caption & withdrawn card renders, truncated starter/digest/button checks, valid-handle control, and an end-to-end `conversation()` case). |
| V14 | Done in `tests/Feature/Bot/BotLocaleSweepTest.php`: `BOT_LOCALE_PLACEHOLDER_PATTERN` catches glued placeholders (`до:price`, `to:price`, `~:median:unit`) while skipping URLs, times, and the three Artisan `owner:*` command names in moderation notices; added a pattern test and confirmed the full `uz`/`en` sweep passes. |
| V15 | Done in `tests/Feature/Bot/RadarSwitchSweepTest.php`: ten-registration dataset comes from `radarMarked()`, added a test asserting every `transcripts/*.json` is in exactly one of radar (12), non-radar (40) or named exclusions with reasons (12), and compared full `radars` DB rows before/after. |
| V16 | Done in `tests/Feature/Bot/InterimListTest.php`: added `->toHaveCount(2)` before `->each->toHaveKey(...)` on `/new` and `k1:nw`. |
| V17 | Done in `docs/testing/bot-pass.md`: restricted production `📞 Показать номер` to a native listing owned by a test owner account, required phone/name redaction on every screenshot before upload, and specified storage in the run's private team-drive folder with 90-day post-sign-off deletion. |
| V18 | Done in `docs/testing/bot-pass.md`: updated profile sync to vault toggle `true` → `sync` → `false` with both changes recorded, and broadcast to staging only, sent only to test accounts. |
| V19 | Done: removed `interim.use_app` from `lang/{ru,uz,en}/bot.php`, `tests/Fixtures/Bot/txt-keys.json` and `tests/Fixtures/Bot/translation-status.json`; removed `and that is not interim` from `app/Telegram/Handlers/UnknownCommandHandler.php`'s doc comment; replaced `998901234567` with `998000000001` in `tests/Fixtures/Bot/transcripts/start-payloads.json`. |
| V20 | Done in this spec's `Needs from the production track` row (item 4: proposed alerts on `bot_callback` `outcome=stale` per user per hour and on `contact_disclosed` rows without a `Given` request for that seeker). |

Files changed (relative to `backend/` unless starting with `docs/`)

- Production (V12, V19 only): `app/Telegram/Rendering/ListingCardData.php`, `app/Telegram/Handlers/UnknownCommandHandler.php`, `lang/{ru,uz,en}/bot.php`.
- Tests and support: `tests/Unit/Telegram/ListingCardDataTest.php` (new), `tests/Feature/Bot/{BotCoverageTest,BotForgeryTest,BotInjectionTest,BotLocaleSweepTest,InterimListTest,RadarSwitchSweepTest}.php`, `tests/Support/Bot/Transcript.php`.
- Fixtures: `tests/Fixtures/Bot/{coverage,injection-corpus,txt-keys,translation-status}.json`, `tests/Fixtures/Bot/transcripts/{app,handoff,language,out-of-scope,owner-phone-closed,owner-phone-not-own,owner-phone-not-uz,owner-phone-old-client,push,settings,start-payloads}.json`.
- Docs: `docs/testing/bot-pass.md`, `docs/migration/wave-1/WP-58-bot-profile-tests.md`.

Mutation checks (all 4 caught and restored)

- **V12** (removed `CHANNEL_HANDLE` check in `ListingCardData::postUrl()`): `ListingCardDataTest.php` exited 1 (`"tests":19,"passed":8,"assertions":19,"failed":11` — all 11 malformed handles failed); restored → 19/19 passed.
- **V10** (removed `->where('seeker_id', $ctx->user->id)` in `CardCallback::handle()` `ct` path): `BotForgeryTest.php` exited 1 (`"tests":63,"passed":61,"assertions":1983,"failed":2` — `cd:ct` and V10 test failed); restored → 63/63 passed.
- **V9** (changed `CallbackCodec::GRAMMAR` from `^k1:` to `^k[12]:`): `BotForgeryTest.php` exited 1 (`"tests":63,"passed":49,"assertions":1673,"failed":14` — 14 actions failed on `unknown version`); restored → 63/63 passed.
- **V3** (re-added `BOT-025` to `transcripts/settings.json`): `BotCoverageTest.php` exited 1 (`"tests":5,"passed":4,"assertions":4199,"failed":1` — `BOT-025 is a spec entry and must not be claimed by a transcript.`); restored → 5/5 passed.

Departures and defects found

- **V1 `push.json` / `bot.card.radar_line` (departure + production defect/mismatch reported, not fixed):** `config/delivery.php:39` sets `show_radar_title => false` (WP-57 Q-BOT-002: instant push sends the card without a radar title by default), and even when `delivery.show_radar_title` is `true`, `app/Services/Delivery/TelegramRadarSender.php:65` passes raw `RadarTitle::of($radar, $locale, noWait: true)` as `$heading` to `CardSender::send()` without wrapping it in `BotText::get('card.radar_line', ['title' => ...], $locale)`. Consequently `bot.card.radar_line` (`📡 Радар: :title`) is never emitted anywhere in `app/`. Because production edits outside V12/V19 are forbidden, `TelegramRadarSender.php` was not changed; `push.json` instead adds `caption_contains` on `bot.card.body.title` so the push caption body itself is asserted (matching WP-57's `TXT-BOT-086 = the card`), and this mismatch is escalated to the lead. **Fixed since:** `TelegramRadarSender` wraps the title in `card.radar_line`; `show_radar_title` stays off by default.
- **V1 `owner-phone-*` count (4 vs 3):** all four transcripts `owner-phone-closed.json`, `owner-phone-not-own.json`, `owner-phone-not-uz.json` and `owner-phone-old-client.json` assert the `reply_keyboard` (`bot.owner.share_number` / `bot.owner.cancel`), so `BTN-073` and `BTN-074` were added to all four and `coverage.json`.
- **V1 `start-payloads.json`:** `start-payloads.json` is also ru-only (no `locales` array), so `TXT-BOT-007` was dropped from it alongside `handoff.json`, `owner-phone-closed.json` and `owner-phone-old-client.json`.
- **V14 Artisan commands in moderation notices:** `moderation-held-review` renders literal Artisan command names `owner:release`, `owner:withdraw`, `owner:deny-phone`, so `BOT_LOCALE_PLACEHOLDER_PATTERN` skips `\bowner:(?:release|withdraw|deny-phone)\b` alongside URLs (`https?|tg|mailto|tel`) while still catching glued placeholders like `до:price` and `to:price`.

Checks (run from `backend/`; disposable `/tmp/homi-test-storage` used because sandbox denies `backend/storage` and loopback TCP sockets)

- `LARAVEL_STORAGE_PATH=/tmp/homi-test-storage VIEW_COMPILED_PATH=/tmp/homi-test-storage/framework/views APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" php artisan test --compact --exclude-testsuite=Pgsql`: exited 2 — 0 failures, 9 846 passed, 32 skipped, 4 known sandbox errors on hard-coded `backend/storage` paths (`PrivateMediaAccessTest` ×3, `StickerRegistryTest` ×1):
  `{"tool":"pest","result":"failed","tests":9882,"passed":9846,"assertions":135069,"duration_ms":265665,"errors":4,...,"skipped":32,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 — The avatar is set in BotFather and checked during the Telegram pass.","BOT-035 — The payload belongs to the separate support bot.","BOT-091 — The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 — The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 — The team supplies the content for each service-news broadcast."]}`
- Focused run (`ListingCardDataTest`, `BotCoverageTest`, `BotForgeryTest`, `BotInjectionTest`, `BotLocaleSweepTest`, `InterimListTest`, `RadarSwitchSweepTest`, `TranscriptTest`, `RuCatalogueTest`, `UzEnCatalogueTest`, `BrandWordsTest`): exited 0:
  `{"tool":"pest","result":"passed","tests":459,"passed":459,"assertions":46338,"duration_ms":25471,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 — The avatar is set in BotFather and checked during the Telegram pass.","BOT-035 — The payload belongs to the separate support bot.","BOT-091 — The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 — The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 — The team supplies the content for each service-news broadcast."]}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-test-storage VIEW_COMPILED_PATH=/tmp/homi-test-storage/framework/views LOG_CHANNEL=null vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress --error-format=table`: exited 0:
  `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test`: exited 0:
  `{"tool":"pint","result":"passed"}`
- `npm run check`: exited 0:
  `pass: All 167 files are correctly formatted (328ms, 10 threads)`
  `pass: Found no warnings or lint errors in 8 files (617ms, 10 threads)`
- Not run in sandbox: `Pgsql` suite (no PostgreSQL), unrestricted `php artisan test` on `backend/storage` (`PrivateMediaAccessTest` ×3, `StickerRegistryTest` ×1), parallel PHPStan (loopback TCP `EPERM`), `vendor/bin/pint --dirty` (worktree `.git` target outside sandbox).

### Part B second fix round

Applied decisions W1–W9 on branch `feat/wp-58-bot-coverage` (tests only; no production code changed). Paths below are relative to `backend/` unless starting with `docs/`.

Files changed

- `tests/Feature/Bot/BotForgeryTest.php` (W1–W6)
- `tests/Feature/Bot/BotInjectionTest.php` (W7, W8)
- `tests/Feature/Delivery/TelegramRadarSenderTest.php` (W9)
- `docs/migration/wave-1/WP-58-bot-profile-tests.md` (this handoff section)

Status by decision

| Decision | Status and location |
| -------- | ------------------- |
| W1 (F4) | Done in `tests/Feature/Bot/BotForgeryTest.php`: `forgerySingleAnswer()` requires `chat_id === UpdateFactory::FIRST_USER_ID` on every non-answer call; `forgeryAssertStandardForeignCalls()` restricts rejected foreign presses (and V10) to `answerCallbackQuery` plus at most one empty `editMessageReplyMarkup`; `cd:hc|hd|ha` asserts the exact `HideSimilar` card keyboard; `sb:dly` asserts one `editMessageText` free of victim radar title and id in both text and payload. |
| W2 (F5) | Done in `tests/Feature/Bot/BotForgeryTest.php`: parametric `ln:s` presses the known listing `100001` with `$victimRadar->id`, checks silent answer + single card send + `forgeryAssertOnlyAddedListingMessage()` (`radar_id === null`, rest of schema unchanged); standalone `ln:s` test adds an own-radar control setting `radar_id`, whole-schema snapshot, and silent-answer + call checks. |
| W3 (F6) | Done with departure noted below in `tests/Feature/Bot/BotForgeryTest.php`: added standalone test `does not delete another user's hide rule through the actor's own radar (W3)` with an own-rule delete positive control, whole-schema snapshot, victim rule retention check, and idempotent reply / victim-leakage checks on `sb:<own radar>:rr:<victim rule id>`. |
| W4 (F7) | Done in `tests/Feature/Bot/BotForgeryTest.php`: all 44 parametric controls (plus V10, W2, W3 standalone controls) assert their expected reply key and/or concrete state change or outgoing message (`editMessageText`, `editMessageReplyMarkup`, `sendVenue`, `sendPhoto`/`sendMediaGroup`, `sendMessage`, DB row change, draft transition, or `EraseUserFromBot` dispatch). |
| W5 (F8) | Done in `tests/Feature/Bot/BotForgeryTest.php`: `forgerySchemaSnapshot()` asserts presence of `radars`, `radar_hide_rules`, `contact_requests`, `owner_listings`, `bot_notices`, and `user_action_log`; every foreign case (parametric, V10, W2, W3) compares both actor and victim drafts; `pv:dly` asserts `EraseUserFromBot` is dispatched once by the control only and `pv:dln` asserts zero dispatches. |
| W6 (F9) | Done in `tests/Feature/Bot/BotForgeryTest.php`: completeness test asserts `callbackActions()` minus `['lg', 'nw', 'nop', 'fp', 'fl', 'st', 'ow']` equals the sorted set of actions in `forgeryForeignOpCases()`, and verifies every no-id action is registered. |
| W7 (F10) | Done with departure noted below in `tests/Feature/Bot/BotInjectionTest.php`: asserted escaped `$longQuote` (`originalText`) in the text card and escaped `$originalValue` in both the end-to-end photo caption and an end-to-end text-only card; `assertNoTgHref()` checks every rendered HTML tag (`<[^>]+>`) for `tg:` href attributes across all renderers and e2e sends. |
| W8 (F11) | Done in `tests/Feature/Bot/BotInjectionTest.php`: `assertInjectionKeyboard()` tracks `$foundWebApp` (`expectWebApp`) so `web_app` prefix checks are non-vacuous, allows the bot's own `https://t.me/<bot username>?startapp=<payload>` URL alongside validated post URLs, and renders corpus data through `HiddenRulesKeyboard`, `FavListKeyboard`, `AreaKeyboard`, `NoticeRenderer` (`RequestNew`, `RequestGiven`, `RequestExpired`), and `CabinetContactReply` (`for` valid ULID, `for` corpus `listing_id`, `windowClosed`). |
| W9 (F12) | Done in `tests/Feature/Delivery/TelegramRadarSenderTest.php`: binds `WizardReferenceFixture` with district name `Центр <& Парк` on `$this->radar`, computes expected heading via `Html::escape(BotText::plain(...))`, and asserts `substr_count($body, $escaped) === 1` and absence of `&amp;lt;` and `&amp;amp;` when `delivery.show_radar_title` is on. |

Mutation checks (all 4 caught and restored)

- **W2** (`OpenListingByNumber::handle()` line 85: changed `$ctx->user->radars()->whereKey(...)` to `Radar::query()->whereKey(...)`): `BotForgeryTest.php` exited 1 (`"tests":64,"passed":62,"assertions":3413,"failed":2` — both parametric `ln:s` and standalone W2 failed with `foreign radar id leaked into bot_listing_messages.radar_id`); restored → 64/64 passed.
- **W3** (`RadarHideRuleService::removeOne()` line 122: changed `$radar->hideRules()->whereKey($ruleId)->delete()` to `RadarHideRule::query()->whereKey($ruleId)->delete()`): `BotForgeryTest.php` exited 1 (`"tests":64,"passed":63,"assertions":3416,"failed":1` — standalone W3 failed with `W3 foreign changed database rows` showing `victim_channel` deleted from `radar_hide_rules`); restored → 64/64 passed.
- **W7** (`ListingCardRenderer::body()` line 97: changed `Html::expandableQuote($quote)->toHtml()` to `'<blockquote expandable>'.$quote.'</blockquote>'`): `BotInjectionTest.php` exited 1 (`"tests":12,"passed":5,"assertions":690,"failed":7` — `bold tag` failed with `text card: missing escaped value`, `Telegram link` failed with `text card: rendered HTML tag contains a tg: href: <a href="tg://x">`, `ampersand`/`closing quote tag`/`unclosed tag`/`long trailing ampersand` and e2e failed on HTML validation); restored → 12/12 passed.
- **W9** (`TelegramRadarSender::sendCard()` line 66: changed `BotText::plain('card.radar_line', ...)` to `BotText::get('card.radar_line', ...)`): `TelegramRadarSenderTest.php` exited 1 (`"tests":26,"passed":25,"assertions":119,"failed":1` — `on` dataset failed: `Failed asserting that 0 is identical to 1` on `substr_count($body, $escaped)`); restored → 26/26 passed.

Departures

- **W3 reply wording (`sb:<own radar>:rr:<victim rule id>`):** W3 says "The press is refused and the snapshot is unchanged." By WP-55 design (`RadarHiddenRules.php:37,72-77`, `RadarHideRuleService.php:104-106`, `RadarHiddenRulesDeleteTest.php:222-238`), `removeOne()` is intentionally idempotent (like `sb:dly`): a rule not owned by the radar deletes 0 rows and answers the `subs.rule_removed` toast plus an edit of the actor's own radar view rather than `stale.alert`. The W3 test asserts that idempotent answer, verifies the single actor-chat edit leaks no victim data, and asserts the whole-schema snapshot is unchanged (catching the W3 global-delete mutation).
- **W7 `href="tg:` check:** W7 says "No rendered HTML may contain `href="tg:`." Because `Html::escape()` uses `ENT_NOQUOTES` (`Html.php:30`, pinned by `HtmlTest.php:30`), the properly escaped corpus payload `&lt;a href="tg://x"&gt;x&lt;/a&gt;` still contains the literal substring `href="tg:` outside any HTML tag. `assertNoTgHref()` therefore extracts every real HTML tag (`<[^>]+>`) and asserts none matches `/\bhref\s*=\s*["']?tg:/i`, while `assertEscapedHtml()` also asserts the raw `<a href="tg://x">x</a>` never appears unescaped.
- **W1 / W2 `ln:s` calls:** pressing `ln:s` with a known listing and a foreign radar intentionally opens the public listing with `radar_id = null` (`OpenListingByNumber.php:26-27`), so `ln:s` asserts a silent answer, one card send to the actor's chat free of victim radar data, and an unchanged whole-schema snapshot aside from the single new `bot_listing_messages` row with `radar_id = null`.

Checks (run from `backend/` using disposable `/tmp/homi-wp58b-storage` because the sandbox denies `backend/storage`)

- `LARAVEL_STORAGE_PATH=/tmp/homi-wp58b-storage VIEW_COMPILED_PATH=/tmp/homi-wp58b-storage/framework/views APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" php artisan test --compact tests/Feature/Bot/BotForgeryTest.php tests/Feature/Bot/BotInjectionTest.php tests/Feature/Delivery/TelegramRadarSenderTest.php` — exited 0:
  `{"tool":"pest","result":"passed","tests":102,"passed":102,"assertions":5153,"duration_ms":3041}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-wp58b-storage VIEW_COMPILED_PATH=/tmp/homi-wp58b-storage/framework/views APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" php artisan test --compact tests/Feature/Bot` — exited 0:
  `{"tool":"pest","result":"passed","tests":2258,"passed":2231,"assertions":75802,"duration_ms":48050,"skipped":27,"raw":["91/91 handlers, 76/76 buttons, 88/88 texts","BOT-009 \u2014 The avatar is set in BotFather and checked during the Telegram pass.","BOT-035 \u2014 The payload belongs to the separate support bot.","BOT-091 \u2014 The realtor waitlist notification is deferred to a later broadcast.","TXT-BOT-002 \u2014 The description picture is set in BotFather and checked during the Telegram pass.","TXT-BOT-088 \u2014 The team supplies the content for each service-news broadcast."]}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-wp58b-storage VIEW_COMPILED_PATH=/tmp/homi-wp58b-storage/framework/views LOG_CHANNEL=null vendor/bin/phpstan analyse --memory-limit=2G` — exited 0:
  `{"tool":"phpstan","result":"passed","errors":0}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-wp58b-storage VIEW_COMPILED_PATH=/tmp/homi-wp58b-storage/framework/views LOG_CHANNEL=null vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress --error-format=table` — exited 0:
  `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint tests/Feature/Bot/BotForgeryTest.php tests/Feature/Bot/BotInjectionTest.php tests/Feature/Delivery/TelegramRadarSenderTest.php --format agent` — exited 0:
  `{"tool":"pint","result":"passed"}`
- `vendor/bin/pint --test` — exited 0:
  `{"tool":"pint","result":"passed"}`
- Not run / failed without disposable storage: `php artisan test` and `vendor/bin/phpstan` against default `backend/storage` (`Operation not permitted` / `Please provide a valid cache path`); `vendor/bin/pint --dirty` and `git status` (worktree `.git` target is outside the sandbox); PostgreSQL/Redis/live Telegram checks (unavailable in sandbox).
