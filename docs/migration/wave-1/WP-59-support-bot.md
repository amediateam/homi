# WP-59 — Support bot

| Field | Value |
| ----- | ----- |
| Stage | D |
| Status | WAITING: part A (two-bot pipeline, support disabled) merged as #232, part B (threads, relays, operators) as #233 (2026-12-14). Production track: the support tables migration, the support bot and its env per environment, the `telegram-support` queue, then the switch-on ("Production track" of part B and the "Support bot" runbook section); WP-70: the privacy text |
| Depends on | WP-58 (and through it WP-50, WP-51, WP-47: the webhook pipeline, the text and locale layer, the erasure and retention registries, the profile command) |
| Size | about 1 800 changed lines, M |
| Behaviour reference | `24` §8.1 (DEC-56), `25` §6 "Support bot"; answers 50 and 51 of `decisions/2026-11-14-developer-answers.md`; `10` (GAP-026: the legacy support bot was not audited, so there is no legacy behaviour to copy); WP-50 (request path, ledger, redaction, client), WP-51 (locale, texts, limits), WP-47 (registries), WP-58 (profile); `16` §4 (SEC-REQ-008, SEC-REQ-027, SEC-REQ-036, SEC-REQ-047) |
| Needs from the production track | (1) A support bot per environment, created in BotFather by the owner of the bots: one for staging, one for production; group privacy stays on; the bot is not added to any group. (2) Server env of staging and of production, separate values each: `TELEGRAM_SUPPORT_BOT_TOKEN`, `TELEGRAM_SUPPORT_WEBHOOK_URL` (`https://hook.staging.homi.uz/telegram/support/webhook`, `https://hook.homi.uz/telegram/support/webhook`), `TELEGRAM_SUPPORT_WEBHOOK_SECRET` (random, at least 32 characters), `TELEGRAM_SUPPORT_OPERATOR_IDS` (Telegram user ids of the operators, comma-separated; the product owner names them). (3) Approval of one migration with three new empty tables. (4) After the deploy: `setWebhook` for the support bot with the server-side script that track owns, `allowed_updates` `message` and `my_chat_member`. (5) Each operator presses Start in the support bot once. (6) Only after the check inside Telegram: set `TELEGRAM_SUPPORT_USERNAME` (the key exists since WP-11) — this is what makes the support buttons appear. No nginx change is expected: `location ^~ /telegram/` of the hook vhosts already covers the new path; confirm it |

## Goal

HOMI has its own support bot. A person writes to it; the bot relays the message to the private chats of the
operators and relays an operator's reply back. The support buttons of the Mini App, the main bot and the landing
lead to it. HOMI stores who talked and when, never what was said.

## Scope

In: a second bot on the webhook pipeline of WP-50 (route, secret, ledger, job, client); threads, relays and
operators; the user flow and the operator flow with four operator commands; texts in three languages; limits;
erasure and retention entries; the profile of the support bot; a status command; tests.

Out: an operators' workplace outside Telegram (the admin panel is after Wave 1, DEC-43); operators' groups or forum
topics (answer 51 chose private chats); automatic summaries or answers by a language model (legacy had summaries;
not decided for HOMI); a takedown workflow inside the bot — an operator who receives an author's request runs
`php artisan delivery:withdraw {number} --cause=takedown --by= --reason=` of WP-57 on the server; any change to the main bot's
handlers.

## Decisions that bind this package

- HOMI's own support bot, operators answer in their private chat with it (DEC-56, answers 50 and 51).
- This is not a parity item: legacy's support bot was never audited (GAP-026). The acceptance is the checklist of
  this file, not a comparison with legacy.
- One bot per environment, as for the main bot (`25` §11): a token of staging never works on production.
- Personal data (SEC-REQ-036, SEC-REQ-047): no message text, name or username is written to a table or a log. The
  ledger keeps the redacted, encrypted update only until it is processed (WP-50).
- Tests never reach Telegram: `FakeBotApi` and `UpdateFactory` of WP-50 only.
- No new dependency. Bot API facts (method and field names, limits, error descriptions) could not be confirmed
  offline: verify each against the Bot API documentation before writing it.

## Decided by the lead (2026-12-14)

A read-only check by Codex compared this specification with the code of WP-47, WP-50, WP-51, WP-56, WP-57, WP-88,
WP-89 and WP-58 part A. These decisions settle the drift it found. They override the older text below wherever the
two differ.

**Split**
- **S1. Two PRs.**
  - **Part A** makes the shared pipeline safe for two bots while support stays disabled:
    - bot selection, the route, authentication, ledger dispatch, the client selector and `copyMessage`;
    - metrics, the Telescope filters and the `--bot` option of the commands;
    - tests that the main bot behaves exactly as before.
  - **Part B** adds threads, relays, operator flows, texts, privacy, retention, profile, status and the action log,
    with the end-to-end acceptance tests.
  - The shared files (`.env.example`, `environments.md`) go in their own small PR before part A.

**Pipeline (part A)**
- **S2. A fixed bot key per route.**
  - `POST /telegram/support/webhook` sits on the hook host beside the main route and carries a fixed route default,
    `bot=support`.
  - The limiter, the secret middleware, the body limit, the metrics middleware and the controller read that key, and
    never the token.
  - The support URL must sit on the hook host with exactly that path, or boot fails.
  - When the support token, secret or URL is blank, the route answers `403` before the ledger.
  - The two bots must have different bot ids and different secrets, or boot fails.
  - Support gets the main bot's rotation window, with its own `TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS` and
    `…_ROTATED_AT` (SEC-REQ-027).
  - Tests prove both directions of isolation, including the main rotation window: a main secret never opens the
    support route, and the reverse.
- **S3. One ledger, a processor per bot.**
  - Keep the schema, unique on (`bot_id`, `update_id`).
  - `ProcessTelegramUpdateJob` resolves the processor from the row's bot id, in `handle()` and in `failed()` alike.
  - An unknown bot id ends the row as `failed`, reason `unknown_bot`, with the payload redacted.
- **S4.** WP-88's contact interception in the ledger runs only for the main bot.
- **S5. Support payloads are allow-listed.**
  - A support row keeps only:
    - the source chat and message ids;
    - the id of the message replied to;
    - the message kind;
    - the parsed command and its argument.
  - Text, captions, names and file metadata are never stored, so a retry needs no content. The relay copies the
    message with `copyMessage` from the source chat.
  - Main rows keep WP-50's redaction unchanged.
- **S6. The client knows its bot.**
  - `TelegramClient` and `TelegramBot` carry a selector, `main` or `support`. The selector survives cloning and
    serialization, and the credentials are read at call time.
  - A typed `copyMessage` returns the new `message_id`.
  - Telegram's `400 chat not found` becomes an unreachable-destination error. Its description is never logged.
- **S7. Pacing and limits.**
  - Support sends go through `TelegramPacer` keyed by the support bot id, with the same global and per-chat rates.
  - `delivery:pause` does not pause support, because support is not delivery.
  - The inbound limit of 20 messages an hour per Telegram user, the header gap and the receipt gap use their own
    `support:*` keys, never `UpdateLimits`.
- **S8. No double copies to an operator.**
  - Fan-out writes the relay row for each operator right after a successful copy.
  - A retry of the same update skips the operators that already have a relay for it.
  - A send with an unknown outcome is never repeated, by WP-46's rule.
  - `operator_ids` holds at most 10 ids. A longer list fails boot, which keeps a fan-out inside the job budget.
- **S9. Support metrics are separate series.**
  - Support gets its own series (`support_*`) for the webhook, updates, sends and health.
  - The main series keep their names and labels, so the production alerts keep working.
- **S10. Commands.**
  - `telegram:webhook` (still development only) and `telegram:health` take `--bot=main|support`, with main as the
    default.
  - The scheduler runs `telegram:health` once for each configured bot.
  - Stuck rows are counted per bot.
  - `telegram:close-abandoned` stays ledger-wide and prints a count per bot.
- **S11. Telescope and scrubbers.**
  - The Telescope filters cover `telegram_chat_id` and `operator_chat_id`.
  - The scrubbers of the job and of the Bot API exceptions cover the support token and secret.
  - Tests check both the success and the failure path: no secret, text or Telegram id may appear in any diagnostic.
- **S12.** `FakeBotApi` tells the bots apart by the token in the URL, and `copyMessage` returns `{message_id}`. Support
  tests get a route-aware helper; `UpdateFactory::post()` keeps the main route.

**Support itself (part B)**
- **S13. Configuration.**
  - Keys under `telegram.support.*`:
    - `token`, `webhook_url`, `webhook_secret`, `webhook_secret_previous`, `secret_rotated_at`, `operator_ids`;
    - `operator_locale`: fixed `ru`;
    - `limits.user_messages_per_hour`: 20;
    - `header_gap_minutes`: 30;
    - `receipt_gap_hours`: 12.
  - Support is active only when the token, the secret and the URL are all set.
  - The existing `TELEGRAM_SUPPORT_USERNAME` stays the public link of `/help`, `/reference` and the profile. It is
    published only after the environment's smoke run.
  - `telegram:support status` checks it against the support bot's `getMe`.
- **S14. Support operators are their own list,** separate from `OWNER_MODERATOR_IDS`. Whether a person is on both is
  the product owner's call.
- **S15. Texts.**
  - The support texts live in the `bot.support.*` namespace of the three `bot.php` catalogues, so WP-51's parity
    tests and `translation-status.json` cover them.
  - The operator copy is used in `ru` only, but it exists in all three catalogues; uz and en are drafts.
- **S16. Erasure.**
  - A custom thread eraser runs before `users` and finds threads by the internal user id or the Telegram id.
  - Relays go with the cascade. The registry test's allow-list records this.
  - A blocked thread keeps a minimal row: `telegram_chat_id`, `status = blocked` and `blocked_at`. `locale`,
    `chat_state` and the listing columns are nullable for it.
  - That row lasts until `/unblock`, or 12 months after the last message. The retention executor applies this, and
    WP-70 reviews it with the privacy text.
  - The restore replay also applies the eraser by Telegram id, for threads without a user row.
  - Tests:
    - a linked thread, a Telegram-only thread and a blocked thread;
    - the cascade;
    - erasure racing a relay (Pgsql).
- **S17. Retention.**
  - Relays: 90 days by `created_at`.
  - Threads: an explicit executor purges a thread that is `closed`, or that has had no message from either side for
    180 days, except blocked threads (S16).
  - `support_operators` is `kept`: it is staff configuration. A row whose id has left the configuration is removed
    by `telegram:support status --prune`.
- **S18. Action log.**
  - The events are `bot_support_opened`, `bot_support_message` and `bot_support_answered`, on the `Bot` channel
    through `BotEvents`. `kind` is a closed set: `text`, `photo`, `document`, `voice` or `other`.
  - They are registered in `events` and in `server_only`.
  - They are written only when the thread has a `user_id`. The answer is attributed to that user after it is
    delivered.
  - `ActionChannel` gets no new case. Staff actions (close, block, unblock) write no user event (WP-58 L5).
- **S19. Profile.**
  - `telegram:profile --bot=support` uses its own block of `config/telegram_profile.php`: no Mini App menu, the
    commands `/start` only.
  - The command's checks (`--approved`, `--by`, the sync switch) are the same as for main.
  - For support, `diff` and `sync` need the support token, not a published username, so the profile can be checked
    before the link goes public.
- **S20. Coverage.** When part B lands, BOT-035 (the support start payload) moves from WP-58's exceptions to a `spec`
  entry on `SupportUserFlowTest`, and the exception count drops to four.
- **S21. Corrections.**
  - The Mini App file is `frontend/app/lib/deeplinks/build.ts`.
  - The landing check waits for WP-61, because the landing is still the starter page.
  - The takedown hand-off command needs `--by` and `--reason`.

## Part A fix round decided by the lead (2026-12-14)

Two Claude reviews looked at part A (`b1647bd5` by Codex, `e20869ce` by Gemini).
- The security review found no High and one Medium (M1).
- The specification review found that the tests of S11 prove nothing, plus test gaps and code-quality points.
- The S1 shared-files PR is #230. It merges before part A.

These decisions bind the fix round.

**Security**
- **X1 (M1). The webhook command checks both hosts.**
  - `telegram:webhook` checks both `telegram.webhook.url` and `telegram.support.webhook_url` against the protected
    hosts, whatever `--bot` says.
  - `--bot=support` refuses unless support is fully configured.
  - The class docblock keeps its promise.
  - Test: the main URL is on a protected host and the support URL is blank. `info` and `delete --bot=support` exit 1,
    and no Bot API call is made.
- **X2 (L4). Token checks whenever a support token is set.**
  - The support token's checks (a non-zero bot id, different from main's) run whenever the support token is not
    blank.
  - `TelegramClient::problem('support')` refuses unless support is fully configured.
- **X3 (L5).** Telescope's `SENSITIVE_KEYS` gains the `support:` prefix. Test: a `support:limit:<id>` cache or Redis
  entry is dropped.
- **X4 (L1, I4). Main token rotation and `unknown_bot`.**
  - Rotating the main token while jobs are queued sends those jobs to `unknown_bot`. This is accepted;
    `docs/infrastructure/telegram-webhook.md` says to rotate the main token only with the `telegram` queue drained.
  - An `unknown_bot` row writes one log line with the row id and the reason, never a Telegram id, and increments
    `telegram_updates_unknown_bot_total`.

**Departures**
- **X5 (departure 1). Support only.**
  - `400 chat not found` maps to `ChatUnreachable` for the support bot only. Drop `|| $method === 'copyMessage'`.
  - Support errors keep a generic description, which is accepted for privacy.
- **X6 (departure 2). Accepted as an amendment to S3.**
  - The job's `acceptedBot` selector, with a `null` default, keeps jobs queued before the deploy working.
  - Health and close-abandoned resolve by id only, which is accepted.

**Structure**
- **X7. No pacing in the transport.**
  - Remove the paced-support path from `TelegramClient`. `call()` again throws only `TelegramException`.
  - `TelegramPacer` stays keyed by bot id.
  - Part B adds an explicit support sender beside `PaceTelegramSends`, which uses the pacer and mirrors its breaker
    bookkeeping (L3: any 4xx other than `BadRequest` and `ChatUnreachable` records a failure).
  - The part A tests of the removed path go with it. A pacer test keyed by the support bot id stays.
- **X8. One enum for the bot key.**
  - A backed enum `App\Enums\Telegram\TelegramBotKey` (`Main = 'main'`, `Support = 'support'`) replaces the bare
    strings in signatures and comparisons.
  - Route defaults and serialized payloads keep the string values, so old jobs decode.
- **X9. Code quality.**
  - The `UpdateRedactor` support methods get PHPDoc array shapes.
  - The `TelegramBotIdentity` class and method docblocks are restored or added, including `SUPPORT_CREDENTIAL_KEYS`
    as `list<string>`.
  - `TelegramClient::$bot` becomes `public private(set)`, validated through one `validKey()`.
  - The duplicated id-list parser in `config/telegram.php` is hoisted into one closure.
  - The redundant `main` branches in `HealthCommand`, `WebhookCommand` and `FakeBotApi` go.
  - `TelegramPacer` logs `telegram.breaker.open` with the bot key.
  - The `TelegramBot` method table gets a `copyMessage` row.
  - The stored-payload pass of `supportMetadata()` becomes its own small method.

**S5 amendment (for part B's flows)**
- **X10. Three more closed fields.** The support allow-list also keeps:
  - `message.chat.type` and `my_chat_member.chat.type`, from {`private`, `group`, `supergroup`, `channel`}, else
    dropped;
  - `my_chat_member.new_chat_member.status`, from {`creator`, `administrator`, `member`, `restricted`, `left`,
    `kicked`};
  - `message.from.language_code`, reduced when stored to `ru`, `uz` or `en` by WP-40's rule, never the raw tag.

  The language code is dropped after processing. Tests cover every value of each set and the reduction.

**Tests**
- **X11 (High). The S11 tests prove scrubbing.**
  - Each negated `toContain` takes one needle.
  - The support secret used has no run of 7 digits.
  - Removing `SUPPORT_CREDENTIAL_KEYS` from `TelegramException::SECRET_KEYS`, or from `describe()`, must fail a test.
  - The same rule applies at `SupportBotOperationsTest` lines 76, 85 and 148.
- **X12. Close the gaps.**
  - **Limiter:** the limiter key is asserted as a string (`support|<id>|<ip>`, main `<id>|<ip>`).
  - **Telescope:**
    - at least one assertion fails only through `containsSupportData`, not through a filter from before WP-59;
    - a positive control shows that a main entry is kept.
  - **Contact gate:** the contact gate's test uses a support update with `from.id` set and a contact attached.
  - **Command list:** every command in the redactor's list is tested, and so is an argument at its length limit.
  - **Remove weak tests:**
    - replace `expect(true)->toBeTrue()`;
    - merge the duplicates;
    - use `UpdateFactory::SUPPORT_SECRET` and one token constant;
    - remove the brittle 15-second backoff dependency.

**Constraint carried to part B**
- **PB2.** `TelegramClient::forBot()` copies the pacing hooks. The support sender must therefore be built as
  `TelegramBot::fromConfig(Support)->client()->forPacedSend(...)`, never by re-targeting a paced main client. Part B
  makes `forBot()` refuse a client that has `beforeCall` set, and tests it.
- **PB1.** A support send's unreachable error never dispatches `Events\Telegram\ChatUnreachable`, because that event
  marks a main-bot user as blocked and drops their radar outbox. Support gets its own exception subclass or its own
  path, with a test.

## Part B fix round decided by the lead (2026-12-14)

Two Claude reviews looked at Codex's part B build (`dda7abbe`). The security review found:
- one High: on Redis an answer loops for ten minutes, then reports an error;
- three Medium: a locked `users` row across Bot API calls, `leaveChat` feeding the breaker, and copies outliving
  erasure.

The specification review found that two specified behaviours survive a one-line break, and that a normal blocked
thread older than 90 days cannot be unblocked.

These decisions bind the round.

**Sending**
- **Y1 (H1). The send record reads the same on every cache store.**
  - `SupportSender` stores a non-numeric marker (for example `sent:<message_id>`, `ambiguous`) and parses it back.
    A numeric string from Redis or a raw int from the array store must read the same way.
  - Tests:
    - `SupportSender` on a cache store that returns strings, as Redis does;
    - two operators where the answer's echo to the second one defers: one copy to the user, no `failed` row, no error
      text to the operator, the echo arrives on the retry.
- **Y2 (M1). Short transactions; nothing locked across a Bot API call.**
  - A short transaction checks that the ledger row is still there (locked, L6), upserts the thread and commits. It
    takes the `users` row only `FOR KEY SHARE` and holds no lock past the commit.
  - Every send happens outside any transaction.
  - Each relay row is written in its own short transaction right after its send. That transaction checks the thread
    again: a missing thread or a foreign-key violation after erasure stops the fan-out quietly.
  - Pgsql tests:
    - a main-bot update of the same user completes while a support relay is in flight;
    - an erasure that commits before the support job takes its first lock recreates no thread;
    - the existing race tests stay green.
- **Y3 (M2). `leaveChat` never feeds the breaker.**
  - A `my_chat_member` update whose new status is `left` or `kicked` calls nothing.
  - A 4xx answer to `leaveChat` is caught and recorded as nothing: no breaker failure, no retry, and the row ends
    `done`.
  - The runbook says to turn "Allow Groups" off in BotFather.
  - Test: a `left` update makes no Bot API call; a 403 on `leaveChat` records no breaker failure.
- **Y4 (I7). A pacer slot never leaks.** When the send record refuses the send, any slot already reserved is released.
  Test: a refused send leaves the pacer's counters unchanged.
- **Y5 (L4). `support.no_operator` is logged only when every operator is unreachable or blocked.** A `BadRequest` on
  every copy (the user deleted the message) tells the user nothing went wrong on HOMI's side: it is logged at info
  without the error alert.
- **Y6 (I6). An operator whose chat is unreachable is marked.** The operator's `support_operators.chat_state` becomes
  `blocked`; `telegram:support status` shows it, and the next successful send clears it.

**Operators**
- **Y7 (L3, spec review). `/unblock t_<n>` works for any blocked thread.**
  - A minimised blocked row is deleted, as now.
  - A full row becomes `open`, with `blocked_at` set to null.
  - Test: a thread blocked for more than 90 days, with no relays left, is unblocked.
- **Y8 (L5). Staff actions are logged.**
  - `/close`, `/block`, `/unblock` and `/unblock t_<n>` each write one info log line `support.staff_action`. The line
    holds `action`, `thread_id` and `operator`, the operator's configured Telegram id. That is staff configuration,
    not a user's data.
  - No user event and no new table (S18 stands).
  - The runbook says how long the logs are kept.

**User flow**
- **Y9. The receipt follows the relayed messages.** It is due when the user's last **relayed** message is older than
  `receipt_gap_hours`, so a `/start l_<n>` before the first question no longer hides the receipt.
- **Y10. A plain `/start` clears the thread's listing number,** so the header never shows a stale listing.
- **Y11 (I3). The listing context stays format-checked only.** HOMI does not look the listing up. Operators see the
  number the user's link carried, and they check it themselves. Accepted.

**Storage and retention**
- **Y12 (L7). PostgreSQL CHECK constraints.** The migration has not been deployed, so it is edited in place. On
  `pgsql` only, it adds:
  - `support_threads.status` limited to its enum values;
  - `chat_state` limited to its enum values;
  - `status = 'blocked'` requires `blocked_at`.

  A Pgsql test inserts a bad row and expects the constraint to refuse it.
- **Y13 (S17 amended). A closed thread waits 30 days.**
  - A closed thread is purged once neither side has written for **30 days**, not at the next nightly run.
  - Any other thread is purged after 180 days, and blocked threads keep S16's rule.
  - Tests cover both edges.
- **Y14 (L2). Cache loss can only duplicate.** After `cache:clear` or a Redis restart, an `answer` or a notice can be
  sent twice; it never goes to a wrong recipient. Relay rows (Y2) keep the fan-out exact. Accepted.
  - The runbook warns against `cache:clear` on a server while support runs.
  - The runbook names `delivery:resume` or a targeted `cache:forget` for lifting a delivery pause.
- **Y15 (L1). Support stays on the `telegram` queue in this package.** A separate `telegram-support` queue with its
  own Horizon supervisor is a shared-file change for the production track, raised in the handoff before support is
  enabled. Y2 shortens every support job.

**Privacy outside HOMI**
- **Y16 (M3). Copies in operators' accounts.** Copies and headers stay in the operators' Telegram accounts after
  HOMI's erasure and retention. HOMI does not call `deleteMessage` in this package.
  - The runbook section gives the operator procedure for an erasure request: the operator deletes the chat with that
    person in each operator account.
  - The handoff asks WP-70 to name Telegram and the operators' accounts as processors in the privacy text.

**Tests (spec review)**
- **Y17.**
  - **`/block`:** later user messages are not copied; assert no new `copyMessage` and no new relay rows.
  - **Operators:**
    - a non-operator's `/unblock t_5` keeps no argument in the ledger;
    - a former operator's text reply reaches nobody as an answer;
    - a user's `/close` is relayed as text.
  - **`SupportPrivacyTest`:** drop the vacuous `telescope_entries` claim, because Telescope is off in tests.
  - **Add:**
    - the blocked notice again after 24 hours;
    - "unavailable" when every send fails;
    - document, voice and video kinds;
    - the header content (HOMI user or guest, locale);
    - the "answered" notice's text;
    - erasure followed by a new message opening a new thread;
    - a blocked Telegram-only thread on erasure;
    - no events for `/block` and `/unblock`;
    - `telegram:support status` output with no message text;
    - two operators answering at once (Pgsql).
  - **Exact values:** `SupportStatusCommandTest` asserts exact values, not substrings like `'601'`.

**Code quality**
- **Y18.**
  - **Split the processor.** `SupportUpdateProcessor` is split into `SupportUserFlow` and `SupportOperatorFlow`; the
    processor only dispatches. Long parameter lists become a small readonly value object.
  - **Docblocks:**
    - class docblocks on every new class;
    - `@property` for `source_update_id` and `purpose`;
    - array shapes on `SupportFlow`;
    - the inline comment in `SupportRelayService` moved into PHPDoc.
  - **Constants:**
    - named constants for the 23 s budget and the two TTLs;
    - the untyped closure parameter in `PruneSupportThreads` typed.

**Runbook**
- **Y19.** A "Support bot" section in `docs/infrastructure/telegram-webhook.md` covers:
  - **Setup:**
    - the route and the env keys;
    - the nginx `location ^~ /telegram/` check;
    - the BotFather steps: Allow Groups off, privacy on;
    - the operator cap of 10, which fails boot;
    - operator onboarding: every operator presses Start, then `telegram:support status`, with `--prune` when the list
      changes;
    - `telegram:profile diff` and `sync --bot=support --approved --by=` before `TELEGRAM_SUPPORT_USERNAME` is
      published.
  - **Running it:**
    - `/unblock t_<n>`;
    - the takedown hand-off `delivery:withdraw {n} --cause=takedown --by= --reason=`;
    - Y14's cache warning;
    - Y16's erasure procedure;
    - the alerts: `support_breaker_open_total`, `support_updates_processed_total{result="failed"}`,
      `support.no_operator` per hour.
- **Y20. Accepted as built.** A header and its copy to one operator cost one job release, because of the per-chat
  pacing.

## Part B security re-review decided by the lead (2026-12-14)

A Claude security re-review checked the fix round (`915f9966..0ecad6cd` and the lead's `af8d3fbd`). It found no
High. H1, M1, M2, L3 and L5–L7 are closed, and L1, L2 and L4 stay accepted. M3 is still accepted, but the operator
procedure behind it could not be carried out: after an automatic erasure no one learns of it, and a copy cannot be
tied to a person.

These decisions bind the last round.

- **R1 (M-1). Erasure tells staff which thread to clean up.**
  - `SupportThreadEraser::eraseThreads()` writes one info line `support.thread_erased` for each thread it deletes or
    minimises. The line holds only `thread_id`: no Telegram id, no user id, no text. It is written after the commit
    (`DB::afterCommit`), so a rolled-back erasure writes nothing. The restore replay writes it too.
  - The runbook's erasure procedure starts from that line. The support lead checks it daily in the server log. In every
    operator account, the lead deletes the header with that thread number and the copies under it.
  - The WP-70 processor note stands (Y16).
  - Tests:
    - erasing a linked thread and a blocked thread each writes the line, with only `thread_id`;
    - a thread of another person writes none.
- **R2 (L-A). `leaveChat` still honours a flood wait.**
  - `ignoreClientErrors` swallows only 400 and 403.
  - A 429 extends the pacer's pause by its `retry_after` without counting a breaker failure, and the step is deferred
    the way any 429 is.
  - A 401 follows the ordinary failure path without feeding the breaker. The update fails and shows in
    `support_updates_processed_total{result="failed"}`.
  - The main bot's pacing does not change.
  - Tests:
    - a 429 on `leaveChat` sets the pause and records no breaker failure;
    - a 401 on `leaveChat` fails the update.
- **R3 (L-B). A header refused everywhere is HOMI's fault.**
  - When the header is refused (`BadRequest`) for every reachable operator, the fan-out writes
    `support.header_refused` at error level, once per update, with `thread_id` only.
  - The user still gets "unavailable".
  - Test: a header refused for every operator logs the error once and sends "unavailable".
- **R4 (I-1). Accepted: a send that was already under way can still go out.** Sends happen outside transactions (Y2).
  An erasure that commits between the thread read and a send lets that one send go out:
  - an answer to the erased person's own chat, or
  - a header or a copy to one operator.

  The recipient is always the right one, and the fan-out stops after that send.
- **R5 (I-2). The staff action is logged before the reply.** `support.staff_action` is written right after the
  command's transaction commits and before any reply, so a crash between them does not lose the line.
- **R7 (follow-up check, Low). Accepted: the operator clean-up is best effort.** A header goes to an operator only
  after `header_gap_minutes`. A thread's later copies can therefore arrive without a header, or below another
  thread's header, so a clean-up by thread number can miss a copy.
  - The runbook calls the procedure best effort.
  - Exact deletion means keeping each relay's operator message ids for a `deleteMessage` after erasure. It is left to a
    later package, if WP-70's privacy text requires it.
- **R6. The pacer's claim stays local.** `TelegramPacer::reserve()` documents that `$claim` runs under the pacer lock.
  It may make no network or database call and must not call the pacer again.

## Design

### Two bots on one pipeline

WP-50 built the pipeline for one bot. This package gives every piece a bot key, `main` or `support`; `main` is the
default everywhere, so no caller of WP-50 … WP-58 changes.

| Piece of WP-50 | Change |
| -------------- | ------ |
| `TelegramBotIdentity` | `for(string $bot = 'main'): self`; the token comes from `telegram.bot.token` or `telegram.support.token` |
| `TelegramClient`, `TelegramBot` | constructed with the bot key (never with the token; the token is still read from config at call time); `TelegramBot::fromConfig(string $bot = 'main')`. The container singleton `TelegramBot` stays the main bot. New wrapper `copyMessage` |
| Route | a second route `POST /telegram/support/webhook`, name `hooks.telegram.support`, in the same domain group and with the same middleware as `hooks.telegram`, each parameterised with `support` |
| `VerifyTelegramSecretToken` | takes the bot key as a middleware parameter; for `support` it compares with `telegram.support.webhook_secret`. The secret of one bot is refused on the route of the other (`403`). No previous-secret window for the support bot |
| Limiter `telegram-webhook` | the key uses the bot id of the route's bot |
| `UpdateLedger::accept()` | second parameter `string $bot = 'main'`; `bot_id` and the list of allowed updates come from that bot (`support`: `message`, `my_chat_member`) |
| `ProcessTelegramUpdateJob` | already carries `$botId`. It asks `App\Telegram\Updates\UpdateProcessorResolver::for(int $botId): UpdateProcessor`, which returns the bound `UpdateProcessor` (the router of WP-51) for the main bot and `SupportUpdateProcessor` for the support bot; an unknown bot id marks the row `failed` |
| `telegram:webhook`, `telegram:health`, `telegram:profile` | option `--bot=main\|support` (default `main`); `telegram:health` checks the support bot too when its token is set |

While `telegram.support.token` is blank the support route answers `403` to everything (unconfigured secret), the
health check skips the bot, and `GET /reference` carries no support name, so no support button is shown anywhere.

### Configuration

`backend/config/telegram.php`, block `support` (the key `support.username` exists since WP-11):

| Config key | Env name | Default |
| ---------- | -------- | ------- |
| `support.token` | `TELEGRAM_SUPPORT_BOT_TOKEN` | blank |
| `support.webhook_url` | `TELEGRAM_SUPPORT_WEBHOOK_URL` | blank; must be on the host of `telegram.webhook.host` |
| `support.webhook_secret` | `TELEGRAM_SUPPORT_WEBHOOK_SECRET` | blank |
| `support.operator_ids` | `TELEGRAM_SUPPORT_OPERATOR_IDS` | empty list; parsed from a comma-separated string, positive integers only |
| `support.operator_locale` | — | `ru` |
| `support.limits.user_messages_per_hour` | — | 20 |
| `support.header_gap_minutes` | — | 30 |
| `support.receipt_gap_hours` | — | 12 |

### Tables

One migration, `create_support_tables`.

| Table | Columns |
| ----- | ------- |
| `support_threads` | `id`; `telegram_chat_id` bigint, unique — the person's private chat with the support bot; `user_id` nullable, foreign key to `users`, `nullOnDelete`; `locale` string 5; `listing_number` unsigned bigint, null; `status` string 16 (`open`, `closed`); `chat_state` string 16 (`active`, `blocked`); `blocked_at` timestampTz null; `last_user_message_at`, `last_operator_message_at` timestampTz null; timestamps |
| `support_relays` | `id`; `thread_id` foreign key, `cascadeOnDelete`; `operator_chat_id` bigint; `operator_message_id` bigint; `created_at`. Unique (`operator_chat_id`, `operator_message_id`); index `thread_id` |
| `support_operators` | `telegram_user_id` bigint primary key; `chat_state` string 16 (`unknown`, `active`, `blocked`); `last_seen_at` timestampTz null; timestamps |

A relay row means: "this message in this operator's chat belongs to this thread". It is what turns an operator's
reply into an answer to the right person. Enums `App\Enums\Support\{ThreadStatus,ChatState}` (run
`php artisan make:enum Support/ThreadStatus --string`; the folder `app/Enums` exists, so the class lands in
`App\Enums\Support`). Models `SupportThread`, `SupportRelay`, `SupportOperator` with factories.

`user_id` is a lookup, not a sign-up: when a HOMI user with the same Telegram id exists (the identity columns of
WP-40) the thread points at it; the support bot never creates a `users` row. Use a read-only lookup on
`UserResolver` (`findByTelegramId(int $id): ?User`; add it if WP-40 has none).

### `SupportUpdateProcessor` (`App\Telegram\Support`)

Implements `UpdateProcessor`. It receives the redacted update of WP-50: user and chat objects carry only ids and
`language_code`; the message body is present until the job finishes.

1. Not a private chat → `leaveChat` and stop (the support bot serves private chats only).
2. `my_chat_member` → set `chat_state` on the thread, or on the operator row when the sender is an operator.
3. The sender's id is in `support.operator_ids` → operator flow. Otherwise → user flow.

**User flow.**

| Step | Rule |
| ---- | ---- |
| Thread | `SupportThread::firstOrCreate` on `telegram_chat_id` (`createOrFirst`, race-safe); a `closed` thread becomes `open`; `locale` is the HOMI user's language when `user_id` is set, else from `language_code` by the resolver of WP-40 (`uz`, `en`, otherwise `ru`); `last_user_message_at` is set |
| `/start`, `/start l_<number>` | the payload `l_<number>` (positive integer, the form `supportUrl()` of the Mini App builds — see "Files", WP-21) stores `listing_number`; any other payload is ignored. Answer `support.welcome`. Nothing is relayed |
| Blocked thread | `blocked_at` set → answer `support.blocked` at most once per 24 hours (cache key per thread), relay nothing |
| Limit | more than `user_messages_per_hour` messages in the last hour (`RateLimiter`, key per thread) → answer `support.too_many` once per hour, relay nothing |
| Kind | text, photo, document, voice, video are relayed; anything else (sticker, contact, location, poll, …) → answer `support.unsupported`, relay nothing |
| Relay | for every operator whose `chat_state` is not `blocked`: when the last relay of this thread to that operator is older than `header_gap_minutes` (or there is none), first `sendMessage` the header; then `copyMessage` the person's message into the operator's chat. Every sent message gives one `support_relays` row. `ChatUnreachable` (the operator blocked the bot or the account is gone) or a `BadRequest` that says the chat was not found (the operator never pressed Start) sets that operator's `chat_state` to `blocked` and continues with the others; the exception classes are those of WP-50 |
| Nobody reachable | no operator configured, or every send failed → answer `support.unavailable`, log `support.no_operator` at `error` level with the thread id only (it raises the existing error alert) |
| Receipt | when at least one relay succeeded and the previous message of this person is older than `receipt_gap_hours` (or this is the first) → answer `support.received`; otherwise no answer |

The header, in the operators' language: thread number, the person's language, `HOMI user #<id>` or "not a HOMI
user", the listing number when the thread has one. No name, no username, no phone: the redacted update does not
contain them and the header must not look them up.

**Operator flow.**

| Message of an operator | Effect |
| ---------------------- | ------ |
| `/start`, `/help` (not a reply) | upsert `support_operators` with `chat_state = active`; answer `support.operator.hello` (how to answer, the four commands) |
| A reply to a relayed message (`reply_to_message.message_id` found in `support_relays` for this chat) | `copyMessage` the operator's message to the thread's `telegram_chat_id`; set `last_operator_message_at`; then tell every other reachable operator: `sendMessage` `support.operator.answered` (thread number) and `copyMessage` the answer, each with a relay row, so they can continue the same thread. When the person has blocked the bot (`ChatUnreachable`) → set the thread's `chat_state` and answer `support.operator.user_unreachable` |
| `/close` as a reply | thread `closed`; answer `support.operator.closed`. The person is told nothing; their next message reopens the thread |
| `/block`, `/unblock` as a reply | set or clear `blocked_at`; answer `support.operator.blocked` or `support.operator.unblocked` |
| `/who` as a reply | answer the header again |
| Anything that is not a reply, or a reply to a message without a relay row | answer `support.operator.hint` |

An operator id never gets a thread of its own. `failed()` of the processor answers `support.error` to the sender
inside a `try` that swallows and logs.

### Texts

`backend/lang/{ru,uz,en}/support.php`, rendered with `BotText`, `BotLocale` and `Html` of WP-51 (no second text
layer). Operator texts are rendered in `support.operator_locale`. Russian values:

| Key | ru |
| --- | -- |
| `welcome` | «Здравствуйте! Это поддержка :brand. Напишите вопрос одним сообщением — оператор ответит здесь.» |
| `received` | «Сообщение получено. Оператор ответит в этом чате.» |
| `unavailable` | «Сейчас не можем принять сообщение. Попробуйте, пожалуйста, позже.» |
| `too_many` | «Слишком много сообщений подряд. Подождите немного — мы уже читаем предыдущие.» |
| `unsupported` | «Мы принимаем текст, фото, документы, голосовые и видео. Отправьте, пожалуйста, в одном из этих видов.» |
| `blocked` | «Переписка с поддержкой приостановлена.» |
| `error` | «Что-то пошло не так. Попробуйте ещё раз.» |
| `operator.hello` | «Вы оператор поддержки :brand. Отвечайте реплаем на сообщение пользователя. Команды реплаем: /close — закрыть, /block и /unblock — остановить и вернуть переписку, /who — кто пишет.» |
| `operator.header` | «Обращение №:number · язык :locale · :who:listing» |
| `operator.answered` | «Оператор ответил в обращении №:number:» |
| `operator.hint` | «Ответьте реплаем на сообщение пользователя.» |
| `operator.user_unreachable` | «Пользователь остановил бота: ответ не доставлен.» |
| `operator.closed`, `operator.blocked`, `operator.unblocked` | «Обращение №:number закрыто.» / «Переписка №:number остановлена.» / «Переписка №:number возобновлена.» |

The uz and en values of the seven user-facing keys are written in this package and marked for proofreading in
`backend/tests/Fixtures/Bot/translation-status.json` (the file of WP-51; Q-BOT-014). The operator keys exist in
`ru` only; the catalogue parity test of WP-51 gets an allow-list entry for the `operator.*` group.

### Profile, status, action log

- `backend/config/telegram_profile.php` gets a block `support`: name `:brand · поддержка` (per language), a
  description and a short description from `support.php` (`profile.*` keys), one command `/start`, the default menu
  button. `telegram:profile diff --bot=support` and `sync --bot=support` follow the rules of WP-58.
- `php artisan telegram:support status`: one line per configured operator (id, `chat_state`, `last_seen_at`), the
  number of open threads and of threads without an operator answer for more than 24 hours. No names, no text.
- Action log (WP-47): `ActionChannel` gains the case `Support`; events `support_thread_opened`,
  `support_message_relayed`, `support_reply_sent` are added to `config/analytics.php` with no properties other than
  `kind` (the message kind). They are recorded only when the thread has a `user_id`.

### Erasure and retention

- `config/erasure.php`: `support_threads` by `user_id` and by the Telegram id of the erased user — strategy
  `delete` (relays go with the cascade). The «Удалить мои данные» of the main bot (WP-56) thereby removes the
  person's support thread. A **blocked** thread is the exception: its row stays with `telegram_chat_id` and
  `blocked_at` only (`user_id`, `locale`, the listing and every other column cleared, its relays deleted), so that
  deleting one's data does not lift a block. Legacy's privacy text says the same since legacy landing release
  `d9bbbc696337` («Если вас заблокировали в боте поддержки, после удаления остаётся только Telegram ID с отметкой о блокировке — и
  больше ничего», `$KVADRO_ROOT/demo/landing/site/privacy.html:69`); WP-70 writes HOMI's sentence
  (*added by the landing intake; the integrator's reading of legacy's text — the review of this package confirms
  it*).
- `config/retention.php`: `support_relays` older than 90 days by `created_at` → `delete`; `support_threads` with
  status `closed`, or without a message from either side for 180 days → `delete`.
- The registry tests of WP-47 must pass with the three new tables (`support_operators` holds staff ids, not users:
  it is listed in the allow-list with that reason).
- Note for the privacy text (Q-SEC-021, product owner): messages sent to the support bot are passed to the
  operators' Telegram accounts and are not stored by HOMI.

## Files

New:

- `backend/database/migrations/<date>_create_support_tables.php`
- `backend/app/Models/{SupportThread,SupportRelay,SupportOperator}.php` with factories
- `backend/app/Enums/Support/{ThreadStatus,ChatState}.php`
- `backend/app/Telegram/Support/{SupportUpdateProcessor,SupportRelayService,SupportOperators,SupportHeader}.php`
- `backend/app/Telegram/Updates/UpdateProcessorResolver.php`
- `backend/app/Console/Commands/Telegram/SupportStatusCommand.php`
- `backend/lang/{ru,uz,en}/support.php`
- `backend/tests/Feature/Support/{SupportWebhookTest,SupportUserFlowTest,SupportOperatorFlowTest,SupportPrivacyTest,SupportStatusCommandTest}.php`,
  `backend/tests/Pgsql/SupportThreadRaceTest.php`

Changed:

- `backend/config/telegram.php` (block `support`), `backend/config/telegram_profile.php`,
  `backend/config/erasure.php`, `backend/config/retention.php`, `backend/config/analytics.php`
- `backend/routes/hooks.php` (the second route)
- `backend/app/Http/Middleware/VerifyTelegramSecretToken.php`,
  `backend/app/Http/Controllers/Webhooks/TelegramWebhookController.php`,
  `backend/app/Jobs/Telegram/ProcessTelegramUpdateJob.php`, `backend/app/Providers/AppServiceProvider.php` (the
  limiter key)
- `backend/app/Telegram/Client/{TelegramClient,TelegramBot,TelegramBotIdentity}.php`,
  `backend/app/Telegram/Updates/UpdateLedger.php`
- the three commands `telegram:webhook`, `telegram:health`, `telegram:profile` (option `--bot`)
- `backend/app/Enums/Analytics/ActionChannel.php`; `backend/app/Services/Identity/UserResolver.php` (the lookup, if
  missing)
- `backend/tests/Fixtures/Bot/translation-status.json`; `backend/phpunit.xml` (test values of the four support keys)
- `frontend/app/lib/telegram/build.ts` only if `supportUrl(username, number)` of WP-21 does not already build
  `https://t.me/<username>?start=l_<number>`: align it and its test
- `docs/infrastructure/telegram-webhook.md`: section "Support bot" (route, env keys, operator onboarding, the
  commands)
- Shared files, in a small separate PR merged first: `backend/.env.example` (the four `TELEGRAM_SUPPORT_*` keys,
  blank) and their names in `docs/infrastructure/environments.md`

## Steps

1. Read WP-50 "Request path", "Ledger", "Redaction and encryption", "The job", "Bot API client"; WP-51 "Locale,
   text and formatting"; WP-47 on the two registries; the skills `.claude/skills/laravel-best-practices/` and
   `.claude/skills/laravel-testing/`; the agent rules in `.ai/agents/telegram-bot-engineer.md`.
2. The shared-file PR for the env keys.
3. Tests first: `SupportWebhookTest` (the route, the two secrets, the ledger keeps the two bots apart). See them
   fail.
4. The bot key through the client, the identity, the middleware, the ledger, the controller and the job;
   `UpdateProcessorResolver`. Run the whole suite of WP-50 … WP-58: nothing of the main bot may change.
5. Migration, enums, models, factories.
6. `SupportUpdateProcessor` with the user flow; then the operator flow; texts in `ru`; then `uz` and `en`.
7. Erasure and retention entries; the `ActionChannel` case and the three events.
8. Profile block and the `--bot` option of the three commands; `telegram:support status`.
9. `vendor/bin/pint --dirty --format agent`, `composer types:check`, `php artisan test --compact`,
   `make test-pgsql`.
10. Ask `.ai/agents/security-reviewer.md` for a review of the diff (personal data, the second secret, operator
    authority).
11. After merge and deploy: the production track's steps of the field table on staging, then the check inside
    Telegram below; repeat on production; only then `TELEGRAM_SUPPORT_USERNAME`.

## Behaviour to reproduce

There is no legacy behaviour (GAP-026). Rules that must hold:

- Only a Telegram id listed in `support.operator_ids` can answer a person, close or block a thread. A person who
  replies to the bot's own messages, or who sends `/close`, is in the user flow.
- An operator's answer reaches exactly the person whose message was replied to — resolved by the relay row of that
  operator's chat, never by text or by "the last thread".
- Nothing a person or an operator wrote is in any table after the job has finished, and never in a log line.
- The two bots are separate: an update of one is never processed by the handlers of the other, and the same
  `update_id` on both gives two ledger rows.
- A failure to reach one operator does not stop the relay to the others.

Edge cases:

- The first two messages of a new person arrive together: one thread (`SupportThreadRaceTest`).
- Two operators answer the same message at the same moment: the person gets both answers; each operator is told
  about the other's.
- An operator is removed from `support.operator_ids`: their next message is handled as a user's; old relay rows of
  their chat no longer give authority (the id check comes first).
- A person deletes their data in the main bot: the thread and its relays disappear; a later message opens a new
  thread.
- A person blocks the support bot: the operator who answers is told; the thread keeps `chat_state = blocked` until
  a `my_chat_member` update or a new message arrives.

## Tests

Pest, `FakeBotApi`, `UpdateFactory`; feature tests (they need the application).

- `SupportWebhookTest`: the support route with the support secret → `200` and a row with the support `bot_id`; with
  the main secret → `403`; the main route with the support secret → `403`; blank support token → `403`; an
  `edited_message` on the support route → `200`, no row; the same `update_id` on both routes → two rows.
- `SupportUserFlowTest`: `/start` → `support.welcome`, nothing relayed; `/start l_51358` stores the number;
  `/start l_abc` stores nothing; a text with two reachable operators → two headers and two copies, four relay rows,
  `support.received`; a second text within the gaps → two copies, no header, no receipt; a photo is copied; a
  sticker → `support.unsupported`; the 21st message in an hour → `support.too_many` once; a blocked thread →
  `support.blocked` once per day; one operator unreachable → marked `blocked`, the other still served; no operator
  → `support.unavailable` and one `error` log `support.no_operator`; a group chat → `leaveChat`; locale from the
  HOMI user, from `language_code` `uz` and `en`, default `ru`.
- `SupportOperatorFlowTest`: a reply → the person receives the copy, the other operator receives the notice and a
  copy with relay rows; a reply by the second operator to that copy reaches the same person; a non-reply →
  `support.operator.hint`; `/close` then a new user message → `open` again; `/block` → later user messages are not
  relayed; `/unblock`; `/who` → the header; the person blocked the bot → `support.operator.user_unreachable`; a
  former operator's reply is handled as a user message and reaches nobody as an answer.
- `SupportPrivacyTest`: after a full exchange no column of the three tables, of `telegram_updates` and of the
  action log contains the message texts used; no log record contains them or a name; `ErasureService` for the user
  deletes the thread and its relays; the retention rules delete what they name; the registry tests of WP-47 pass.
- `SupportStatusCommandTest`: the output lists operators and counts, and contains no text of a message.
- `SupportThreadRaceTest` (group `pgsql`, helper `concurrently()` of WP-03): ten parallel first messages of one
  person → one thread.
- The suites of WP-50 … WP-58 stay green without a change to their assertions.

## Acceptance checklist

- [ ] A person's message reaches every reachable operator; an operator's reply reaches that person; the other
      operators see that it was answered.
- [ ] Only configured operator ids can answer, close, block and unblock.
- [ ] `/start l_<number>` from the Mini App's support button shows the listing number in the header.
- [ ] No message text, name or username is stored or logged (`SupportPrivacyTest`); the erasure of a user removes
      their thread.
- [ ] The main bot is unchanged: its suites pass untouched; a support secret does not open the main route and the
      reverse.
- [ ] With a blank support token nothing is reachable and no support button is shown.
- [ ] `make ci-backend` exits 0; the `pgsql` group is green; no dependency was added.
- [ ] The security review has no open finding.
- [ ] Inside Telegram on staging, then on production: a real exchange between a test account and two operators,
      both directions, with a photo; `/close`, `/block`, `/unblock`; `telegram:support status` shows both
      operators `active`.
- [ ] `TELEGRAM_SUPPORT_USERNAME` is set on that environment after its check, and the support buttons of the Mini
      App, the main bot and the landing open the support bot.

## Handoff

### Part A (Codex build, finished by Gemini)

**Files changed (Codex commit `b1647bd5` + Gemini completion/fixes):**
- `backend/config/telegram.php` (Codex added `telegram.support.*`; Gemini hardened `operator_ids` parsing to match `admin_user_ids` — string-only, rejects `+`/leading-zero/booleans, deduplicates)
- `backend/routes/hooks.php`, `backend/routes/console.php` (Codex)
- `backend/app/Casts/EncryptedJsonPayload.php` (Codex added unused support envelope methods; Gemini removed dead code, restoring WP-50 implementation)
- `backend/app/Telegram/Client/TelegramBotIdentity.php` (Codex; Gemini added URL port/non-ASCII/backslash checks, constant-time `hash_equals` secret overlap check, and safe `operator_ids` array check)
- `backend/app/Telegram/Client/{TelegramBot,TelegramClient,TelegramException}.php` (Codex)
- `backend/app/Http/Middleware/{VerifyTelegramSecretToken,LimitTelegramBody,RecordWebhookMetrics}.php` (Codex)
- `backend/app/Http/Controllers/Webhooks/TelegramWebhookController.php` (Codex)
- `backend/app/Providers/AppServiceProvider.php` (Codex; Gemini replaced `Limit::none()` on inactive support with isolated `support|<bot_id>|<ip>` bucket so inactive support stays flood-throttled)
- `backend/app/Providers/TelescopeServiceProvider.php` (Codex; Gemini widened `containsSupportData()` to match word-bounded `telegram_chat_id` / `operator_chat_id` in plain text as well as JSON keys)
- `backend/app/Telegram/Updates/{UpdateLedger,UpdateProcessorResolver}.php`, `backend/app/Telegram/Support/SupportUpdateProcessor.php` (Codex)
- `backend/app/Telegram/Updates/UpdateRedactor.php` (Codex; Gemini fixed `supportMetadata()` so raw content keys take precedence over any caller-supplied `kind` key and required positive message/reply ids)
- `backend/app/Jobs/Telegram/ProcessTelegramUpdateJob.php` (Codex; Gemini trimmed secrets in `describe()` before scrubbing)
- `backend/app/Services/Delivery/TelegramPacer.php`, `backend/app/Services/Telegram/Metrics/MetricLabels.php` (Codex)
- `backend/app/Console/Commands/Telegram/{HealthCommand,CloseAbandonedUpdates}.php` (Codex), `WebhookCommand.php` (Codex; Gemini enforced `/telegram/support/webhook` path on `set --bot=support`)
- `backend/tests/Support/Telegram/{FakeBotApi,UpdateFactory}.php` (Codex; Gemini trimmed support token in `FakeBotApi::identityFor()` and extracted `UpdateFactory::SUPPORT_SECRET`)
- `backend/tests/Feature/Support/{SupportWebhookTest,SupportBotOperationsTest}.php` (Codex; Gemini added missing S1–S12 edge-case tests)

**Build steps 1–9 & S1–S12 status:**
- **S1 / Scope:** Done (Codex + Gemini) — support stays disabled by default, no migration, no frontend/OpenAPI/dependency changes, main bot unchanged.
- **Step 1 / S13 (part A) & S8 (operator cap):** Done (Codex, refined by Gemini — `operator_ids` parser, URL port/ASCII validation, constant-time secret comparison, verified no secret in boot errors).
- **Step 2 / S2 (route, middleware, rotation window):** Done (Codex, refined by Gemini — isolated rate-limiter key even when inactive; verified both-direction secret and rotation-window isolation).
- **Step 3 / S3, S4, S5 (ledger, job, resolver, placeholder, `unknown_bot`):** Done (Codex, refined by Gemini — removed dead code in `EncryptedJsonPayload`, fixed `kind` detection precedence in `UpdateRedactor::supportMetadata()`, trimmed secrets in `ProcessTelegramUpdateJob::describe()`).
- **Step 4 / S6 (client selector, `copyMessage`, `chat not found`):** Done (Codex, verified by Gemini).
- **Step 5 / S7 (pacer per bot, no `DeliveryPause`, no inbound limits):** Done (Codex, verified by Gemini).
- **Step 6 / S9 (`support_*` metric series, main series unchanged):** Done (Codex, verified by Gemini).
- **Step 7 / S10 (`--bot` on webhook/health, scheduler, per-bot stuck/close-abandoned):** Done (Codex, refined by Gemini — support path guard in `WebhookCommand::setWebhook()`).
- **Step 8 / S11 (Telescope filters and scrubbers):** Done (Codex, refined by Gemini — word-bounded `telegram_chat_id`/`operator_chat_id` matching across all entry types).
- **Step 9 / S12 (`FakeBotApi`, `UpdateFactory::postSupport`):** Done (Codex, refined by Gemini).

**Departures and reasons:**
- `TelegramException::fromAnswer()` maps `400 chat not found` to `ChatUnreachable` for `bot === 'support'` (all methods) and `method === 'copyMessage'` only, keeping `BadRequest` for main's other methods so existing WP-50 tests (`TelegramExceptionMappingTest`, `TelegramClientTest`) stay green unchanged.
- `ProcessTelegramUpdateJob` carries an optional `$acceptedBot` selector (default `null`) alongside `$botId` so existing WP-50 test `WebhookLedgerTest` ("keeps the same update_id of two bots apart and processes both", which rotates `telegram.bot.token` before running queued main jobs) stays green unchanged while still preventing any reassigned bot id from crossing between main and support.
- `UpdateRedactor::beforeSupportStore()` strictly implements S5's message allow-list (`chat.id`, `message_id`, `reply_to_message.message_id`, `kind`, and allow-listed `command`/`l_<id>` `argument`). Part B will need to decide whether to extend `beforeSupportStore()` with closed non-PII enums (`my_chat_member.new_chat_member.status`, `chat.type`, `from.language_code` tag) for `SupportUpdateProcessor`.

**Checks (from `backend/`):**
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views APP_KEY=base64:... php artisan test tests/Feature/Support --compact`
  → `{"tool":"pest","result":"passed","tests":54,"passed":54,"assertions":417,"duration_ms":1076}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views APP_KEY=base64:... php artisan test --compact`
  → `{"tool":"pest","result":"failed","tests":9766,"passed":9606,"assertions":106624,"duration_ms":166336,"errors":4,"skipped":156}` (0 failures; 156 `Pgsql` tests skipped on SQLite; all 4 errors are pre-existing tests hardcoding `backend/storage/framework/testing` — 3 in `PrivateMediaAccessTest`, 1 in `StickerRegistryTest` — which is read-only in this sandbox; lead to re-run full suite + `make test-pgsql` outside sandbox).
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views vendor/bin/phpstan analyse --memory-limit=2G -c <scratch/phpstan-single.neon>` (single-process `maximumNumberOfProcesses: 0`, because default parallel mode opens loopback TCP blocked by sandbox)
  → `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test`
  → `{"tool":"pint","result":"passed"}`

### Part A fix round

**Files changed:**
- `backend/app/Enums/Telegram/TelegramBotKey.php` (new backed enum `Main = 'main'`, `Support = 'support'` with `tryFromMixed()` and `isSupport()`, X8)
- `backend/config/telegram.php` (hoisted duplicated id-list parser into `$positiveIdList`, X9)
- `backend/routes/hooks.php`, `backend/routes/console.php` (`TelegramBotKey`, route defaults kept as string values, X8)
- `backend/app/Telegram/Client/TelegramBotIdentity.php` (token id checks run whenever support token is non-blank, X2; `TelegramBotKey`, X8; restored/added class and method docblocks including `SUPPORT_CREDENTIAL_KEYS` as `list<string>`, X9)
- `backend/app/Telegram/Client/TelegramClient.php` (`problem()` refuses support unless fully configured, X2; removed `callPacedSupport()` and transport pacing branch, X7; `public private(set) TelegramBotKey $bot`, single `tryFromMixed()` in `__unserialize()`, string value kept in `__serialize()`, X8/X9)
- `backend/app/Telegram/Client/TelegramBot.php` (`TelegramBotKey` in `fromConfig()`, string value kept in `__serialize()`, `Copying` / `copyMessage` row in method table, X8/X9)
- `backend/app/Telegram/Client/TelegramException.php` (`400 chat not found` maps to `ChatUnreachable` for `TelegramBotKey::Support` only, dropped `|| $method === 'copyMessage'`, X5/X8)
- `backend/app/Services/Telegram/Metrics/MetricLabels.php` (`TelegramBotKey` in `forBot()`, X8)
- `backend/app/Providers/TelescopeServiceProvider.php` (added `support:` to `SENSITIVE_KEYS`, X3)
- `backend/app/Telegram/Updates/UpdateRedactor.php` (PHPDoc array shapes on support methods, extracted stored-payload pass `afterSupportProcessing()` + `storedSupportKind()`, X9; allow-listed `chat.type`, `my_chat_member.new_chat_member.status`, and WP-40 reduced `message.from.language_code` dropped after processing, X10)
- `backend/app/Telegram/Updates/{UpdateLedger,UpdateProcessorResolver}.php` (`TelegramBotKey`, kept `acceptedBot` null default, X6/X8)
- `backend/app/Jobs/Telegram/ProcessTelegramUpdateJob.php` (`unknown_bot` logs `telegram.update.unknown_bot` with `row_id`/`reason` only and increments `telegram_updates_unknown_bot_total` in `handle()` and `failed()`, X4; `?TelegramBotKey` constructor storing `?string` for serialized compatibility, X6/X8; calls `afterSupportProcessing()`, X9)
- `backend/app/Services/Delivery/TelegramPacer.php` (`TelegramBotKey` in `forBot()`, X8; logs `telegram.breaker.open` with `'bot' => 'support'` for support while keeping main's context unchanged, X9)
- `backend/app/Console/Commands/Telegram/WebhookCommand.php` (checks both `telegram.webhook.url` and `telegram.support.webhook_url` against protected/non-ASCII hosts regardless of `--bot`, refuses `--bot=support` unless configured, updated docblock, X1; `TelegramBotKey` and removed redundant `main` `allowedUpdates()` branch, X8/X9)
- `backend/app/Console/Commands/Telegram/{HealthCommand,CloseAbandonedUpdates}.php` (`TelegramBotKey`, removed redundant `main` `allowedUpdates()` branch, `afterSupportProcessing()`, X8/X9)
- `backend/tests/Support/Telegram/{FakeBotApi,UpdateFactory}.php` (`TelegramBotKey`, removed redundant `main` `allowedUpdates()` branch, single `SUPPORT_TOKEN` constant and digit-free `SUPPORT_SECRET`, X8/X9/X11/X12)
- `backend/tests/Feature/Support/{SupportWebhookTest,SupportBotOperationsTest}.php` (tests for X1–X12: single-needle `not->toContain`, digit-free support secrets, limiter key strings, Telescope `containsSupportData` + positive controls, explicit contact gate, full command list + `PHP_INT_MAX` argument limit, all closed X10 sets + reduction, removed transport-pacing test, kept support `TelegramPacer` test, removed `expect(true)->toBeTrue()`, merged duplicates, dynamic `jobs.available_at` loop)
- `docs/infrastructure/telegram-webhook.md` (added main token rotation rule with drained `telegram` queue, X4)

**Departures and reasons:**
- **X9 (`TelegramPacer::logOpening`):** added `'bot' => $this->bot->key->value` only when `$this->bot->isSupport()`, leaving `main`'s log context `['reason' => 'failure_threshold', 'count' => $count]` unchanged because `backend/tests/Feature/Delivery/TelegramPacerTest.php:104` asserts that exact context array for `main` and existing Delivery tests must pass unchanged.

**Mutation checks (all 6 killed and restored):**
- X1 (removed `TELEGRAM_WEBHOOK_URL` from `WebhookCommand` host loop): `SupportBotOperationsTest` failed (5 failures).
- X11 (removed `...TelegramBotIdentity::SUPPORT_CREDENTIAL_KEYS` from `TelegramException::SECRET_KEYS`): `SupportBotOperationsTest:391` failed (`support-webhook-synthetic-secret-ABCDEF` not scrubbed).
- X11 (removed `...TelegramBotIdentity::SUPPORT_CREDENTIAL_KEYS` from `ProcessTelegramUpdateJob::describe()`): `SupportBotOperationsTest:393` failed (`support-webhook-synthetic-secret-ABCDEF` not scrubbed).
- X10 (stored raw `$languageCode` in `UpdateRedactor::beforeSupportStore()`): `SupportWebhookTest` failed (8 failures across `uz-UZ`, `uz-Latn`, `en-GB`, `EN`, `ru-RU`, `de`, `fr-CA`).
- X3 (removed `support:` from `TelescopeServiceProvider::SENSITIVE_KEYS`): `SupportBotOperationsTest:379` failed (`support:limit:<id>` kept).
- X12 (set `$prefix = ''` in `AppServiceProvider` `telegram-webhook` limiter): `SupportWebhookTest:148` failed (`expected 'support|987654321|10.0.0.5', actual '987654321|10.0.0.5'`).

**Checks (from `backend/`):**
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views APP_KEY=base64:... php artisan test --compact tests/Feature/Support`
  → `{"tool":"pest","result":"passed","tests":115,"passed":115,"assertions":667,"duration_ms":1655}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views APP_KEY=base64:... php artisan test --compact`
  → `{"tool":"pest","result":"failed","tests":9827,"passed":9667,"assertions":106878,"duration_ms":141772,"errors":4,"skipped":156}` (0 failures; 156 `Pgsql` skipped on SQLite; all 4 errors are pre-existing tests writing to read-only `backend/storage/framework/testing` in sandbox — 3 in `PrivateMediaAccessTest`, 1 in `StickerRegistryTest`; lead to re-run outside sandbox + `make test-pgsql`)
- `vendor/bin/phpstan analyse --memory-limit=2G` (default parallel mode blocked by sandbox loopback TCP `EPERM`)
  → `{"tool":"phpstan","result":"failed","errors":1,"general_errors":["Some parallel worker jobs have not finished. while running parallel worker"]}`
- `LARAVEL_STORAGE_PATH=/tmp/homi-storage VIEW_COMPILED_PATH=/tmp/homi-storage/framework/views vendor/bin/phpstan analyse --memory-limit=2G -c <scratch/phpstan-single.neon>` (single-process `maximumNumberOfProcesses: 0`)
  → `{"tool":"phpstan","result":"passed","errors":0}`
- `vendor/bin/pint --test`
  → `{"tool":"pint","result":"passed"}`

### As built (part A)

**How it was built:**
- **Codex:** checked the specification against the code (giving S1–S21), then started the build. Its credits ran out
  at `b1647bd5`.
- **Gemini:** finished the build (`e20869ce`) and did the fix round X1–X12 (`55cea627`).
- **Claude reviews:**
  - security: no High; M1 fixed by X1;
  - specification: the S11 tests proved nothing, fixed by X11;
  - security re-review of the round: no High or Medium.

**The lead's changes at the gate:**
- **F1.** A support row that fails for good is stripped of its language code, command and argument once its
  processor's `failed()` has run (`stripFailedSupportPayload()`).
- **F3.** A serialized client or `TelegramBot` whose `bot` key is present but unknown refuses
  (`TelegramBotKey::fromSerialized()`). A payload without the key is still the main bot's.
- **F4, F6.** The runbook lines on token rotation and on a bad support token stopping the boot.
- **F7.** The refusal text is asserted.
- **F2.** Carried to part B as PB2.
- **Accepted departure (X9).** The `telegram.breaker.open` log gets `bot` only for support, so main's context stays
  as WP-57 pinned it.

**Checks on the merged branch** (main with #230 and #231, plus the gate fixes):
- full suite: 10 126 tests (9 970 passed, 156 skipped, 0 failed);
- Pgsql: 124/124 when run alone;
- `tests/Feature/Support`: 117/117 on SQLite and on PostgreSQL;
- phpstan 0, Pint, `npm run check`.

**Mutations, 15 of 15 caught:**
- X1 (main and support URL);
- X2 (same id; `problem()`);
- X3;
- X4 (metric; log);
- X5;
- X11 (exception keys; `describe()`);
- X12;
- F1 (no strip; strip before the handler);
- F3;
- F7.

**Main bot:** no route, response code, limiter key, metric name, log context or job payload of the main bot changed.
The redundant `main` branches removed under X9 do not change any output.

### Part B (build)

#### Implementation and test coverage

| Step | Built | Coverage |
| --- | --- | --- |
| 5 | Additive migration for threads, per-operator relays and operators. Models, factories and local/test seeders. | The SQLite flow and privacy tests exercise all three tables. PostgreSQL first-message and erasure races are written in `tests/Pgsql/SupportThreadRaceTest.php`. |
| 6 | User intake, operator reply routing and commands, trilingual texts and the paced support sender. | `SupportUserFlowTest` covers thread opening, valid and invalid listing context, header and receipt gaps, photos and unsupported kinds, partial retries and ambiguous copies, the hourly limit, group departure, membership, locales, unreachable operators and exhausted fan-out. `SupportOperatorFlowTest` covers reply chains, removed operators, `/close`, `/block`, `/unblock`, `/who`, reopening and a user who has stopped the bot. The sender tests cover breaker bookkeeping on 401, PB1 and PB2. |
| 7 | Erasure, restore replay, both retention windows and the three server-side Bot action events. | `SupportPrivacyTest` covers linked and Telegram-only threads, the relay cascade, the minimal block, Telegram-only replay, relay expiry, closed/idle/blocked thread expiry and keeping staff. The action-log test checks user attribution, the closed `kind`, delivery ordering and the absence of events for staff actions. The privacy and Telescope tests exercise message text, captions, names, usernames and failure diagnostics. |
| 8 | Separate support profile, token-only profile access, status and staff pruning, BOT-035 coverage and Telescope checks for `support:` cache keys. | `SupportStatusCommandTest` covers token-only sync, token refusal on diff/sync, matching and mismatched usernames, operator states, pruning and unanswered counts. The existing coverage and locale checks exercise the new fixture entries. |

#### Files

- Schema and models. `backend/database/migrations/2026_12_14_025320_create_support_tables.php`, `backend/app/Enums/Support/{ThreadStatus,ChatState}.php`, `backend/app/Models/Support{Thread,Relay,Operator}.php` and the three associated files in each of `backend/database/factories/` and `backend/database/seeders/`.
- Processing and delivery. `backend/app/Telegram/Support/{SupportUpdateProcessor,SupportRelayService,SupportOperators}.php`, `backend/app/Telegram/Updates/UpdateRedactor.php`, `backend/app/Services/Delivery/SupportSender.php`, `backend/app/Telegram/Client/TelegramClient.php`, `backend/app/Jobs/Telegram/ProcessTelegramUpdateJob.php`, `backend/app/Services/Identity/UserResolver.php` and `backend/config/telegram.php`.
- Privacy and retention. `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php`, `backend/app/Services/Owner/PersonalWrites.php`, `backend/app/Console/Commands/Privacy/ReplayErasures.php`, `backend/app/Console/Commands/Telegram/PruneSupportThreads.php`, `backend/config/{erasure,retention}.php` and `backend/routes/console.php`.
- Events, copy and operations. `backend/config/analytics.php`, `backend/lang/{ru,uz,en}/bot.php`, `backend/config/telegram_profile.php`, `backend/app/Telegram/Profile/BotProfileSync.php` and `backend/app/Console/Commands/Telegram/{ProfileCommand,SupportStatusCommand}.php`.
- New tests and fixtures. `backend/tests/Feature/Support/Support{UserFlow,OperatorFlow,Privacy,StatusCommand}Test.php`, `backend/tests/Pgsql/SupportThreadRaceTest.php`, `backend/tests/Support/Telegram/SupportFlow.php` and the BOT-035, Russian key map and translation status entries in `backend/tests/Fixtures/Bot/{coverage,txt-keys,translation-status}.json`.

Existing test updates authorised for this build:

- `backend/tests/Feature/Support/SupportWebhookTest.php`. Replaced the placeholder's empty API assertion and the paired dispatch mock with real welcome, unavailable and failed replies. Kept processor routing, main-bot isolation, the ledger status and metrics assertions. The existing after-processing redaction test now advances the clock between jobs to allow paced sends while keeping the same allow-list assertion.
- `backend/tests/Feature/Support/SupportBotOperationsTest.php`. Added Telescope assertions for all four support gap keys and added caption, name and username to the failed-job diagnostic assertions. The injected diagnostic fault still exercises the job's scrubbing path.
- `backend/tests/Feature/Bot/BotCoverageTest.php`. BOT-035 leaves the exception list. The fixture names the listing-context test and the report shows four exceptions.
- `backend/tests/Feature/Privacy/ErasureServiceTest.php`. Added `support_threads => 0` to the complete receipt. Relays remain registered through the cascade allow-list.
- `backend/tests/Feature/Analytics/ActionLoggerCatalogueTest.php`. Added the three support names to the ordered server-only registry. The Russian catalogue key map and uz/en translation status registries gain only the support keys.

#### Implementation decisions and verification boundaries

- S5/X10 and S16. A minimized blocked thread has no relay to reply to. Configured operators can use `/unblock t_<thread number>` for such a row. Only a private configured operator's bounded numeric thread argument is stored during processing, and it is stripped with the other commands. Unblocking removes the minimal row. When minimizing a block, `blocked_at` also becomes its retention anchor, preserving the latest activity date without keeping another field.
- S7/S8/X7/PB2. Each support conversation call reserves its own paced slot. A definite 429 releases the update. The shared `support:send:` reservation is written before the HTTP call and lives for one hour, beyond the job's ten-minute retry window. A confirmed copy also has a database relay key scoped to ledger row, destination and purpose. Cache loss during a pending update can remove the reservation for a send with unknown outcome. Profile and status use their own method-limited client for control-plane calls so the token can be tested before webhook activation.
- PB1. Unreachable handling remains inside the support conversation and updates the support thread or staff row. The main-bot event is untouched.
- S1–S4, S6, S9–S15 and S17–S21 retain the binding decisions. X1–X6, X8–X9 and X11–X12 retain part A behavior and its accepted departures. Bot API calls reuse the repository's typed methods and fake. External Bot API documentation and a live exchange were outside this offline run.
- The migration creates three empty tables and adds a foreign key to `users`. PostgreSQL takes the brief lock required to install that foreign key. There is no data backfill. The reverse migration drops relays, threads and operators after support is disabled and the data has been handled by the production track.

#### Checks from `backend/`

SQLite used a generated `APP_KEY` and a temporary `LARAVEL_STORAGE_PATH` and `VIEW_COMPILED_PATH`. PostgreSQL was excluded from the full SQLite run.

- Tests first, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php`, against the placeholder. `{"tool":"pest","result":"failed","tests":14,"passed":0,"assertions":38,"duration_ms":852,"failed":5}` plus 9 errors from missing implementation and the initial fixture.
- `php artisan test --compact tests/Feature/Support tests/Feature/Privacy tests/Feature/Bot/BotCoverageTest.php tests/Feature/Telegram/RuCatalogueTest.php tests/Feature/Telegram/UzEnCatalogueTest.php tests/Feature/Analytics/ActionLoggerCatalogueTest.php tests/Feature/Identity/TelegramUserCreationTest.php tests/Unit/Telegram/BrandWordsTest.php`. `{"tool":"pest","result":"passed","tests":328,"passed":328,"assertions":12393,"duration_ms":8101}`. Coverage output was `91/91 handlers, 76/76 buttons, 88/88 texts`, with four exceptions.
- `php artisan test --compact --exclude-group=pgsql`. `{"tool":"pest","result":"failed","tests":10031,"passed":9995,"assertions":139208,"duration_ms":205120,"errors":4,"skipped":32}`. Zero assertion failures. Three `PrivateMediaAccessTest` errors said `Unable to create a directory ... storage/framework/testing/private-disk. mkdir(): Operation not permitted`. The `StickerRegistryTest` error said `file_put_contents(): Failed to open stream: Operation not permitted`. These tests use hard-coded storage paths, as in the part A sandbox runs.
- `vendor/bin/phpstan analyse --memory-limit=2G -c <scratch>/phpstan.neon --no-progress`, with `parallel.maximumNumberOfProcesses: 0` because loopback workers require network access. `{"tool":"phpstan","result":"passed","errors":0}`.
- `vendor/bin/pint --test`. `{"tool":"pint","result":"passed"}`. File-scoped Pint ran after PHP edits. `vendor/bin/pint --dirty --format agent` reported `The [--dirty] option is only available when using Git.` Both `git status --short` and `git log -1 --oneline` returned `fatal: gitfile does not point to a valid repository` in this worktree.
- `make test-pgsql` and Redis/live checks, not run in the offline sandbox. `make ci-backend`, not run because it exports the out-of-scope OpenAPI snapshot and requires working Git metadata. Independent security review and the staging and production exchanges remain open.

#### Production track

Apply the migration and restart Horizon. Confirm daily `privacy:purge-operational`, daily `telegram:support-prune` at 04:35 Asia/Tashkent and the per-bot health schedule. Set `TELEGRAM_SUPPORT_BOT_TOKEN`, `TELEGRAM_SUPPORT_WEBHOOK_URL`, `TELEGRAM_SUPPORT_WEBHOOK_SECRET` and `TELEGRAM_SUPPORT_OPERATOR_IDS` independently for staging and production. Set the previous-secret and rotation timestamp keys only for a rotation. Preserve BotFather group privacy and register the webhook for `message` and `my_chat_member`.

Have each operator press Start. Verify `telegram:support status` and smoke-test with two operators, a photo and the staff commands on staging, then in production. Set `TELEGRAM_SUPPORT_USERNAME` after each environment passes and verify the Mini App and main-bot links. The landing check is with WP-61. Route `support.no_operator` to the existing error alert and check `support_health_last_run_timestamp`, `support_updates_stuck`, failed results in `support_updates_processed_total`, errors in `support_send_total` and `support_breaker_open_total`.

### Part B fix round

- Y1 done — `backend/app/Services/Delivery/SupportSender.php:163`. `backend/tests/Feature/Support/SupportUserFlowTest.php:227`, `reads send records identically on a cache store that returns strings for numbers`, covers raw ints, numeric strings and the markers. `backend/tests/Feature/Support/SupportOperatorFlowTest.php:57`, `retries a deferred answer echo on a string-returning cache store without duplicating the user copy or failing`, covers the end-to-end retry.
- Y2 done — `backend/app/Services/Identity/UserResolver.php:71`, `backend/app/Telegram/Support/SupportUserFlow.php:177` and `backend/app/Telegram/Support/SupportRelayService.php:206`. Intake locks the user only `FOR KEY SHARE`, then the thread and surviving ledger row. Each confirmed relay is saved in its own transaction. An erasure during a send stops further fan-out even when the send has no confirmed result. `SupportUserFlowTest`: `keeps every Bot API call outside any new database transaction`; `records each completed relay before the next copy and stops fan-out when the thread disappears`. `SupportThreadRaceTest`: `lets a main-bot update of the same user complete while a support relay is in flight`; `recreates no thread when erasure commits before the support job takes its first lock`. PostgreSQL, not run.
- Y3 done — `backend/app/Telegram/Support/SupportUpdateProcessor.php:58`, `backend/app/Services/Delivery/SupportSender.php:78` and `backend/app/Services/Delivery/TelegramPacer.php:155`. `SupportUserFlowTest`: `ignores left and kicked group membership updates and never feeds the breaker on leaveChat 4xx`; `leaves the next breaker probe available after leaveChat is refused`. The BotFather step is part of Y19.
- Y4 done — `backend/app/Services/Delivery/SupportSender.php:124` claims under the pacer lock and `backend/app/Services/Delivery/TelegramPacer.php:194` restores the slot on refusal. `SupportUserFlowTest`: `leaves pacer counters unchanged when the send record refuses a send`.
- Y5 done — `backend/app/Telegram/Support/SupportRelayService.php:92` classifies refusals by method and `backend/app/Telegram/Support/SupportUserFlow.php:118` logs info only for an all-copy refusal. `SupportUserFlowTest`: `logs info without unavailable or no_operator when every copy returns BadRequest, and sends unavailable without no_operator when every send fails`; `reports unavailable when a rejected copy is mixed with an unreachable operator or the headers are rejected`.
- Y6 already present — `backend/app/Telegram/Support/SupportRelayService.php:90` and `backend/app/Telegram/Support/SupportRelayService.php:184`, `backend/app/Telegram/Support/SupportOperatorFlow.php:297`, `backend/app/Console/Commands/Telegram/SupportStatusCommand.php:42`. `SupportUserFlowTest`: `marks an operator blocked when unreachable and clears it on the next successful send`; `SupportOperatorFlowTest`: `marks an operator blocked if replying to them fails with ChatUnreachable`; `SupportStatusCommandTest`: `reports exact operator states including blocked, prunes removed operators, verifies username and hides message text`.
- Y7 already present — `backend/app/Telegram/Support/SupportOperatorFlow.php:108`. `backend/tests/Feature/Support/SupportOperatorFlowTest.php:176`, `unblocks a full thread blocked for over 90 days with no relays left via /unblock t_<n>`; `backend/tests/Feature/Support/SupportPrivacyTest.php:154`, `lets a configured operator remove an erased block by thread number`.
- Y8 done — `backend/app/Telegram/Support/SupportOperatorFlow.php:279`. `SupportOperatorFlowTest`: `accepts staff commands only as replies in an authorized chat, logs them and stops blocked user messages`; `unblocks a full thread blocked for over 90 days with no relays left via /unblock t_<n>`; `records support events for the linked user after delivery, with only a closed message kind and none for staff actions`. Log retention is in Y19.
- Y9 done — `backend/app/Telegram/Support/SupportUserFlow.php:230` uses the last `message` relay and caches the decision per update. `SupportUserFlowTest`: `opens a support thread from a listing start payload without relaying`; `measures the receipt gap from the relay even when the previous receipt was delayed`.
- Y10 already present — `backend/app/Telegram/Support/SupportUserFlow.php:84`. `SupportUserFlowTest`: `clears the thread listing number on a plain start command so later headers are not stale`.
- Y11 already present — `backend/app/Telegram/Updates/UpdateRedactor.php:143` validates the `l_` argument and `backend/app/Telegram/Support/SupportUserFlow.php:84` stores it without a lookup. `SupportUserFlowTest`: `opens a support thread from a listing start payload without relaying`; `formats operator headers for guests and linked HOMI users with locale and listing without personal names`.
- Y12 already present — `backend/database/migrations/2026_12_14_025320_create_support_tables.php:54`. `SupportThreadRaceTest`, `enforces PostgreSQL CHECK constraints on support_threads and support_operators`, asserts SQLSTATE `23514` for each violation and permits a minimized block. PostgreSQL, not run.
- Y13 done — `backend/app/Console/Commands/Telegram/PruneSupportThreads.php:37` and `backend/app/Console/Commands/Telegram/PruneSupportThreads.php:64`. `backend/tests/Feature/Support/SupportPrivacyTest.php:97`, `prunes expired relays, closed threads and inactive threads using the applicable windows`, checks one second before and at both the 30-day and 180-day cutoffs, and keeps the blocked and relay rules covered.
- Y14 done — `backend/app/Services/Delivery/SupportSender.php:98` and `backend/app/Telegram/Support/SupportRelayService.php:169`. `SupportOperatorFlowTest`, `duplicates only the correctly addressed answer when the array cache is lost before an echo retry`, checks recipient identity and one notice and echo. Cache and pause guidance is in Y19.
- Y15 done — `backend/app/Jobs/Telegram/ProcessTelegramUpdateJob.php:73`. `SupportWebhookTest`, `deduplicates and reports each bot in its own series`, asserts the support job is queued on `telegram`. Production handoff asks for a dedicated supervisor before switch-on.
- Y16 done — `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php:72` erases HOMI's records. `backend/tests/Feature/Support/SupportPrivacyTest.php:56`, `opens a new support thread when a user writes again after erasure`, asserts that erasure sends no `deleteMessage`. Staff erasure steps are in Y19.
- Y17 done — `backend/app/Telegram/Support/SupportUserFlow.php:66` and `backend/app/Telegram/Updates/UpdateRedactor.php:148` are pinned by the blocked-user and ledger tests below. The coverage list names every Y17 test. The PostgreSQL two-operator test awaits the lead's run.
- Y18 done — `backend/app/Telegram/Support/SupportUpdateProcessor.php:48` dispatches through readonly `backend/app/Telegram/Support/SupportUpdate.php:10` to the two flows. `backend/app/Models/SupportRelay.php:16` describes both properties, `backend/tests/Support/Telegram/SupportFlow.php:26` and `:47` document payload shapes, and `backend/app/Telegram/Support/SupportRelayService.php:162` documents the relay result. The budget and TTLs are named in `backend/app/Services/Delivery/SupportSender.php:28` and the flows. `backend/app/Console/Commands/Telegram/PruneSupportThreads.php:36` types the query closure. `SupportWebhookTest`, `dispatches support in handle and failed while the main processor stays separate`, and the flow tests exercise the split.
- Y19 done — `docs/infrastructure/telegram-webhook.md:738`. Compared the setup and operations checklist against Y19, the support configuration and command signatures. Staging and production smoke checks, not run.
- Y20 done — `backend/app/Telegram/Support/SupportRelayService.php:69` sends the header before the independently paced copy. `SupportUserFlowTest`, `releases once between the header and copy for one operator`, checks the one-second release, the subsequent copy and one row per send.

#### Files changed

- `docs/migration/wave-1/WP-59-support-bot.md` — incremental audit and check results.
- `backend/app/Services/Delivery/{SupportSender,TelegramPacer}.php` — release the slot on a refused claim and leave the breaker probe available after `leaveChat`.
- `backend/app/Telegram/Support/SupportRelayService.php` — distinguish copy refusals from other failures, write successful relay rows immediately and stop after erasure.
- `backend/app/Telegram/Support/SupportUserFlow.php` — measure the receipt gap from the relay even when the previous receipt was delayed.
- `backend/app/Console/Commands/Telegram/PruneSupportThreads.php` — apply the inclusive 30-day and 180-day cutoffs.
- `backend/app/Telegram/Support/SupportOperatorFlow.php` and `backend/tests/Support/Telegram/SupportFlow.php` — document status replies and payload shapes.
- `backend/tests/Feature/Support/SupportUserFlowTest.php` — cover cache formats, `leaveChat`, pacer slots, failure classification, receipt timing and relay transactions.
- `backend/tests/Feature/Support/{SupportOperatorFlow,SupportStatusCommand}Test.php` — verify cache loss, former-operator routing and exact status output.
- `backend/tests/Feature/Support/SupportPrivacyTest.php` — verify erasure sends no Telegram deletion and pin both retention boundaries.
- `backend/tests/Feature/Support/SupportWebhookTest.php` — pin the shared job queue.
- `backend/tests/Pgsql/SupportThreadRaceTest.php` — assert the competing main-bot write and require overlap between both operators' copies.
- `docs/infrastructure/telegram-webhook.md` — support setup, operations, retention, erasure and alerts. Replace the general cache clear in the delivery pause instructions with targeted commands.

#### Y17 coverage

- Blocked messages and the 24-hour repeat: `backend/tests/Feature/Support/SupportOperatorFlowTest.php:100`, `accepts staff commands only as replies in an authorized chat, logs them and stops blocked user messages`. Asserts the repeat notice, unchanged copy count and unchanged relay count.
- Ledger authorization: `backend/tests/Feature/Support/SupportWebhookTest.php:459`, `stores an unblock thread argument only for a configured operator in a private chat`. Checks the actual `t_5` update of a non-operator.
- Former operator: `backend/tests/Feature/Support/SupportOperatorFlowTest.php:100`, `accepts staff commands only as replies in an authorized chat, logs them and stops blocked user messages`. Asserts no user copy, answer notice, or answer relay for the former operator.
- User `/close`: `SupportUserFlowTest`, `relays a user close command as ordinary text without closing the thread or logging a staff action`.
- Privacy diagnostics: `backend/tests/Feature/Support/SupportPrivacyTest.php:129`, `keeps support conversation content out of storage and logs`. The vacuous `telescope_entries` assertion was already removed. The live filter checks remain in `SupportBotOperationsTest`.
- Unavailable: `backend/tests/Feature/Support/SupportUserFlowTest.php:316`, `logs info without unavailable or no_operator when every copy returns BadRequest, and sends unavailable without no_operator when every send fails`.
- Message kinds: `SupportUserFlowTest`, `relays document, voice and video messages with closed action-log kinds`.
- Header: `SupportUserFlowTest`, `formats operator headers for guests and linked HOMI users with locale and listing without personal names`.
- Answered notice: `backend/tests/Feature/Support/SupportOperatorFlowTest.php:38`, `delivers an answer and routes further replies to the copies made for other operators`.
- Reopening after erasure: `backend/tests/Feature/Support/SupportPrivacyTest.php:56`, `opens a new support thread when a user writes again after erasure`.
- Blocked Telegram-only erasure: `backend/tests/Feature/Support/SupportPrivacyTest.php:31`, `erases linked and Telegram-only threads with their relays and minimizes a blocked thread`, with the unlinked and blocked case.
- No user events on staff commands: `SupportOperatorFlowTest`, `records support events for the linked user after delivery, with only a closed message kind and none for staff actions`. Covers reply `/block`, reply `/unblock` and `/unblock t_<n>`.
- Status privacy and exact values: `backend/tests/Feature/Support/SupportStatusCommandTest.php:19`, `reports exact operator states including blocked, prunes removed operators, verifies username and hides message text`. Asserts the entire output and checks for a synthetic private message.
- Concurrent answers: `backend/tests/Pgsql/SupportThreadRaceTest.php:265`, `delivers both answers and echoes when two operators answer the same thread at once`. Both user copies reach the fake Bot API before either can complete. PostgreSQL, not run.

#### Mutations

- Y1 caught — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'reads send records identically'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":2,"duration_ms":426,"failed":1}`. Failed asserting that 0 is null. Restored and verified.
- Y3 caught — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'ignores left and kicked'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":3,"duration_ms":438,"failed":1}`. Bot API calls were sent. Failed asserting that two arrays are identical. --- Expected +++ Actual @@ @@ -Array &0 [] +Array &0 [ +    0 => 'leaveChat', +] Restored and verified.
- Y4 caught — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'leaves pacer counters unchanged'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":4,"duration_ms":369,"failed":1}`. Failed asserting that two arrays are identical. --- Expected +++ Actual @@ @@  Array &0 [      0 => 1797239624909, +    1 => 1797239624909,  ] Restored and verified.
- Y7 caught — `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php --filter 'unblocks a full thread'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":4,"duration_ms":447,"failed":1}`. Failed asserting that two variables reference the same object. --- Expected +++ Actual @@ @@ -App\Enums\Support\ThreadStatus Enum #4612 (Open, 'open') +App\Enums\Support\ThreadStatus Enum #4610 (Blocked, 'blocked') Restored and verified.
- Y9 caught — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'opens a support thread from a listing start'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":7,"duration_ms":421,"failed":1}`. No call of sendMessage matched. Calls: sendMessage, sendMessage, sendMessage, copyMessage, copyMessage Restored and verified.
- Y13 caught — `php artisan test --compact tests/Feature/Support/SupportPrivacyTest.php --filter 'prunes expired relays'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":6,"duration_ms":391,"failed":1}`. Expecting null not to be null . Restored and verified.
- Y17 (a) caught — `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php --filter 'accepts staff commands only as replies'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":16,"duration_ms":439,"failed":1}`. Failed asserting that 6 is identical to 2. Restored and verified.
- Y17 (b) caught — `php artisan test --compact tests/Feature/Support/SupportWebhookTest.php --filter 'stores an unblock thread argument only'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":5,"duration_ms":367,"failed":1}`. Expecting […] not to have key 'argument'. Restored and verified.
- Y1 caught on the string-returning store (repeat) — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'reads send records identically'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":2,"duration_ms":457,"errors":1}`. The second read threw SendDeferred instead of returning the saved message ID. Restored and verified.
- Y2 not run — the PostgreSQL race tests require a PostgreSQL service. The lead runs them.

#### Departures

- Production track: before enabling support, review a dedicated `telegram-support` queue and Horizon supervisor. This package uses the shared `telegram` queue.
- WP-70: name Telegram and the operators' Telegram accounts as processors in the privacy text.
- `backend/AGENTS.md` and the generated `.agents/skills/` are absent in this checkout. The canonical save-session skill calls for Git and shared-memory changes outside the delegated scope. This handoff records the session.
- The repository's PHPStan runner starts a loopback worker even with `maximumNumberOfProcesses: 1`. The scratch configuration uses `0` to run in process.

#### Checks from `backend/`

- Baseline `php artisan test --compact tests/Feature/Support` → `{"tool":"pest","result":"passed","tests":162,"passed":162,"assertions":1063,"duration_ms":2570}`.
- Tests first, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'rejected copy'` → `{"tool":"pest","result":"failed","tests":2,"passed":0,"assertions":4,"duration_ms":478,"failed":2}`. Both failed because no `support.unavailable` call matched.
- `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php tests/Feature/Support/SupportStatusCommandTest.php` → `{"tool":"pest","result":"passed","tests":30,"passed":30,"assertions":204,"duration_ms":987}`.
- `php artisan test --compact tests/Feature/Support tests/Feature/Delivery tests/Feature/Owner` → `{"tool":"pest","result":"passed","tests":924,"passed":924,"assertions":4876,"duration_ms":16387}`.
- Tests first, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'records each completed relay'` → `{"tool":"pest","result":"failed","tests":2,"passed":1,"assertions":14,"duration_ms":504,"failed":1}`. An ambiguous copy after erasure caused another header send.
- `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php tests/Feature/Support/SupportOperatorFlowTest.php` → `{"tool":"pest","result":"passed","tests":35,"passed":35,"assertions":275,"duration_ms":1149}`.
- Tests first, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'next breaker probe'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":3,"duration_ms":473,"failed":1}`. `leaveChat` occupied the probe.
- `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'send records|leaveChat'` → `{"tool":"pest","result":"passed","tests":3,"passed":3,"assertions":26,"duration_ms":481}`.
- Tests first, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'measures the receipt gap'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":3,"duration_ms":464,"failed":1}`. The receipt count was 1 instead of 2.
- `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php` → `{"tool":"pest","result":"passed","tests":30,"passed":30,"assertions":202,"duration_ms":1009}`.
- Tests first, `php artisan test --compact tests/Feature/Support/SupportPrivacyTest.php --filter 'prunes expired relays'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":8,"duration_ms":432,"failed":1}`. The thread remained at the 30-day cutoff. After the fix → `{"tool":"pest","result":"passed","tests":1,"passed":1,"assertions":15,"duration_ms":405}`.
- `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php tests/Feature/Support/SupportWebhookTest.php` → `{"tool":"pest","result":"passed","tests":97,"passed":97,"assertions":560,"duration_ms":1526}`.
- `php artisan test --compact tests/Feature/Support tests/Feature/Privacy` → `{"tool":"pest","result":"passed","tests":290,"passed":290,"assertions":1625,"duration_ms":5005}`.
- `php artisan test --compact tests/Feature/Support tests/Feature/Privacy tests/Feature/Bot tests/Feature/Telegram` → `{"tool":"pest","result":"failed","tests":3089,"passed":3060,"assertions":84442,"duration_ms":60105,"errors":1,"skipped":28}`. No assertion failures. `StickerRegistryTest.php:64`: `file_put_contents(): Failed to open stream: Operation not permitted` on the hard-coded storage path. Coverage output: `91/91 handlers, 76/76 buttons, 88/88 texts`.
- `php artisan test --compact --exclude-group=pgsql` → `{"tool":"pest","result":"failed","tests":10055,"passed":10019,"assertions":139502,"duration_ms":156351,"errors":4,"skipped":32}`. No assertion failures. Three `PrivateMediaAccessTest` cases failed at `tests/Feature/Media/PrivateMediaAccessTest.php:29` with `Unable to create a directory ... storage/framework/testing/private-disk. mkdir(): Operation not permitted`. `StickerRegistryTest.php:64` failed with `file_put_contents(): Failed to open stream: Operation not permitted`. Both tests use hard-coded paths inside `backend/storage`.
- `php artisan test --compact tests/Feature/Delivery tests/Feature/Owner` → `{"tool":"pest","result":"passed","tests":760,"passed":760,"assertions":3799,"duration_ms":15846}`.
- `vendor/bin/phpstan analyse --memory-limit=2G` → not run in parallel because workers require a loopback listener. `vendor/bin/phpstan analyse --memory-limit=2G -c <scratch>/phpstan-single.neon --no-progress` → `{"tool":"phpstan","result":"passed","errors":0}`.
- `vendor/bin/pint --test` → `{"tool":"pint","result":"passed"}`. File-scoped Pint ran after PHP edits and after restoring each mutation.
- `php -l tests/Pgsql/SupportThreadRaceTest.php` → `No syntax errors detected in tests/Pgsql/SupportThreadRaceTest.php`.
- `make test-pgsql`, Redis integration and live Telegram checks → not run. The sandbox has no access to these services.
- `make ci-backend` → not run. Its OpenAPI check rewrites the out-of-scope snapshot and calls Git.

### Part B re-review round

- R1 done — `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php:100`, `backend/tests/Feature/Support/SupportPrivacyTest.php:32`. Tests `erases linked and Telegram-only threads with their relays and minimizes a blocked thread`, `does not log a support thread erasure that rolls back`, and `replays an erasure against a restored Telegram-only thread and its ledger update`.
- R2 done — `backend/app/Services/Delivery/SupportSender.php:191`, `backend/app/Services/Delivery/TelegramPacer.php:241`, `backend/tests/Feature/Support/SupportUserFlowTest.php:296`. Tests `defers a flood-limited leaveChat and pauses support sends without feeding the breaker` and `fails an unauthorized leaveChat update without feeding the breaker`.
- R3 done — `backend/app/Telegram/Support/SupportRelayService.php:119`, `backend/app/Telegram/Support/SupportUserFlow.php:130`, `backend/tests/Feature/Support/SupportUserFlowTest.php:412`. Test `reports unavailable when a rejected copy is mixed with an unreachable operator or the headers are rejected` covers header refusal on retry and the presence of an unreachable operator.
- R4 done as accepted — `backend/app/Telegram/Support/SupportOperatorFlow.php:202`, `backend/app/Telegram/Support/SupportRelayService.php:41`. Existing `records each completed relay before the next copy and stops fan-out when the thread disappears` at `backend/tests/Feature/Support/SupportUserFlowTest.php:557` covers the operator fan-out stop. PostgreSQL race coverage remains for the lead.
- R5 done — `backend/app/Telegram/Support/SupportOperatorFlow.php:138` and `:195`, `backend/tests/Feature/Support/SupportOperatorFlowTest.php:179`. Test `logs the committed staff action before attempting a reply that throws` covers all four command forms.
- R6 done — `backend/app/Services/Delivery/TelegramPacer.php:55` documents the locked cache claim. Existing `leaves pacer counters unchanged when the send record refuses a send` exercises the claim path.

#### Files changed

- `backend/app/Services/Privacy/Erasers/SupportThreadEraser.php`, `backend/tests/Feature/Support/SupportPrivacyTest.php` — committed erasure notifications and regression coverage.
- `backend/app/Services/Delivery/{SupportSender,TelegramPacer}.php`, `backend/tests/Feature/Support/SupportUserFlowTest.php` — isolate `leaveChat` flood waits and verify update outcomes. Document the claim lock in `TelegramPacer`.
- `backend/app/Telegram/Support/{SupportRelayService,SupportFanOutResult,SupportUserFlow}.php` — classify global header refusal and log once before sending unavailable.
- `backend/app/Telegram/Support/SupportOperatorFlow.php`, `backend/tests/Feature/Support/SupportOperatorFlowTest.php` — log committed actions before writing reply state and sending the reply.
- `docs/infrastructure/telegram-webhook.md` — daily erasure cleanup procedure and the header-refusal alert.
- `docs/migration/wave-1/WP-59-support-bot.md` — decision status and evidence.

#### Mutations

- R1, omit log — `php artisan test --compact tests/Feature/Support/SupportPrivacyTest.php --filter 'erases linked'` → `{"tool":"pest","result":"failed","tests":4,"passed":0,"assertions":16,"duration_ms":526,"failed":4}`. Empty log list in all four cases. Restored.
- R1, log before commit — `php artisan test --compact tests/Feature/Support/SupportPrivacyTest.php --filter 'erasure that rolls back'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":5,"duration_ms":376,"failed":1}`. One unexpected `MessageLogged` event. Restored.
- R2, swallow 429 — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'flood-limited leaveChat'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":2,"duration_ms":437,"failed":1}`. Failed asserting that null is identical to 'retry_after'. Restored.
- R2, swallow 401 — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'unauthorized leaveChat'` → `{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":2,"duration_ms":382,"failed":1}`. Exception [App\Telegram\Updates\UpdateProcessingFailed] not thrown. Restored.
- R3, omit log — `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'reports unavailable when a rejected copy'` → `{"tool":"pest","result":"failed","tests":3,"passed":1,"assertions":16,"duration_ms":497,"errors":2}`. Both header cases reported the missing `error` call. Restored.
- R5, move both logs after the reply — `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php --filter 'logs the committed staff action'` → `{"tool":"pest","result":"failed","tests":4,"passed":0,"assertions":20,"duration_ms":567,"failed":4}`. Empty log list for all four command forms. Restored.

#### Departures

- R4 is accepted as implemented. The test for fan-out stopping after erasure is pre-existing.
- R5 already logged before sending the reply. The change moves the log before the reply-state cache write as well, and the mutation moves it after a throwing reply to verify the originally reported failure mode.
- Generated `backend/AGENTS.md` and `.agents/skills/` are absent. The canonical `save-session` skill calls for Git and shared-memory edits outside this delegation. This section is the session handoff.
- The test runs use SQLite, the array cache, the synchronous queue, and temporary Laravel storage. Test diagnostics below omit machine-specific paths.

#### Checks from `backend/`

- R1, `php artisan test --compact tests/Feature/Support/SupportPrivacyTest.php --filter 'erases linked|erasure that rolls back|replays an erasure'` → tests first, five failures for missing log entries. Corrected test setup for the CLI replay after observing the simulated webhook's shared request ID. After the fix, `{"tool":"pest","result":"passed","tests":6,"passed":6,"assertions":49,"duration_ms":611}`.
- R2, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'flood-limited leaveChat|unauthorized leaveChat'` → two failures for the missing pause and missing processing exception. After the fix, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'leaveChat|unauthorized support send'` → `{"tool":"pest","result":"passed","tests":5,"passed":5,"assertions":37,"duration_ms":512}`.
- R3, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'reports unavailable when a rejected copy'` → both header cases failed through the missing log expectation. After the fix, `php artisan test --compact tests/Feature/Support/SupportUserFlowTest.php --filter 'reports unavailable when a rejected copy|every copy returns BadRequest|never dispatches the main-bot unreachable event'` → `{"tool":"pest","result":"passed","tests":5,"passed":5,"assertions":34,"duration_ms":561}`.
- R5, `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php --filter 'logs the committed staff action'` → all four cases failed because the reply marker was already present at log time. After the fix, `php artisan test --compact tests/Feature/Support/SupportOperatorFlowTest.php --filter 'logs the committed staff action|accepts staff commands|unblocks a full thread'` → `{"tool":"pest","result":"passed","tests":6,"passed":6,"assertions":70,"duration_ms":772}`.
- `php artisan test --compact tests/Feature/Support tests/Feature/Privacy` after restoring all six mutations → `{"tool":"pest","result":"passed","tests":300,"passed":300,"assertions":1713,"duration_ms":5503}`.
- `php artisan test --compact tests/Feature/Support tests/Feature/Privacy tests/Feature/Delivery tests/Feature/Bot tests/Feature/Telegram` → `{"tool":"pest","result":"failed","tests":3642,"passed":3613,"assertions":87249,"duration_ms":72911,"errors":1,"skipped":28}`. Exit 2. `tests/Feature/Telegram/StickerRegistryTest.php:64`: `file_put_contents(): Failed to open stream: Operation not permitted`. Coverage output: `91/91 handlers, 76/76 buttons, 88/88 texts`.
- `php artisan test --compact --exclude-group=pgsql` → `{"tool":"pest","result":"failed","tests":10065,"passed":10029,"assertions":139596,"duration_ms":160985,"errors":4,"skipped":32}`. Exit 2. Three `tests/Feature/Media/PrivateMediaAccessTest.php:29` errors while creating `storage/framework/testing/private-disk`: `mkdir(): Operation not permitted`. One `tests/Feature/Telegram/StickerRegistryTest.php:64` error: `file_put_contents(): Failed to open stream: Operation not permitted`. All four cases use hard-coded paths under `backend/storage`.
- `php artisan test --compact tests/Feature/Owner` → `{"tool":"pest","result":"passed","tests":217,"passed":217,"assertions":1079,"duration_ms":6584}`.
- `vendor/bin/phpstan analyse --memory-limit=2G` → not run with workers because they require a loopback listener. `vendor/bin/phpstan analyse --memory-limit=2G -c <scratch>/phpstan-single.neon --no-progress` with `maximumNumberOfProcesses: 0` → `{"tool":"phpstan","result":"passed","errors":0}`.
- `vendor/bin/pint --test` → `{"tool":"pint","result":"passed"}`. File-scoped `vendor/bin/pint <files> --format agent` ran after each PHP edit and after each mutation was restored. `--dirty` was not run because it invokes Git.
- `make test-pgsql`, Redis integration and live Telegram → not run. The services are not available in the sandbox.
- `make ci-backend` → not run. Its OpenAPI check rewrites the snapshot and invokes Git.

### As built (part B)

**How it was built:**
- **Codex** built part B (`dda7abbe`).
- **Claude reviews of the build:** security found H1, M1–M3 and L1–L7; the specification review found test gaps.
  Both became Y1–Y20 (`915f9966`).
- **Fix round:**
  - Gemini started it (`cd15d84d`); its quota ran out with no report.
  - Codex audited Y1–Y20 against the code and finished the round (`0ecad6cd`).
- **Claude security re-review of the round:** no High.
  - H1, M1, M2, L3 and L5–L7 are closed; L1, L2 and L4 stay accepted.
  - The new findings M-1, L-A, L-B, I-1 and I-2 became R1–R6 (`b13f822b`), which Codex built (`32fc5107`).
  - Follow-up check of `32fc5107`: M-1, L-A, L-B and I-2 are closed, with no new risk. A Low on the operator clean-up became R7, accepted as best effort.

**The lead's change at the gate:**
- **G1.** The test of erasure during a fan-out also covers a copy that fails as unreachable or refused while the
  thread is erased (`af8d3fbd`).
  - The loop's thread check after a caught failure had survived a mutation.
  - Without that check, an erased person was sent the "unavailable" notice.

**Checks on the branch** (main with #234 merged, plus the gate fix and R1–R6; code as at `32fc5107`, the later commits change docs only):
- full suite: 10 195 tests (10 033 passed, 162 skipped, 0 failed);
- Pgsql: 130/130 when run alone;
- `tests/Feature/Support` and `tests/Feature/Privacy` on PostgreSQL: 300/300;
- phpstan 0, Pint, `npm run check`.

**Mutations: 27 of 27 caught by the lead, all re-run on the final code.**

| Decision | Mutation | Catching test |
| --- | --- | --- |
| Y1 | read the send record as `int` only | the string-store retry tests |
| Y2 | one transaction around the fan-out (PostgreSQL) | `lets a main-bot update of the same user complete while a support relay is in flight` |
| Y2 | no ledger-row check in the intake (PostgreSQL) | `recreates no thread when erasure commits before the support job takes its first lock` |
| Y2 | no thread check after a caught send failure | the erasure fan-out test, `unreachable` and `refused` cases (G1) |
| Y3 | call `leaveChat` for a `left` update | the `left` / `kicked` test |
| Y3 | let `leaveChat` feed the breaker | `leaves the next breaker probe available after leaveChat is refused` |
| Y4 | no slot release on a refused send | `leaves pacer counters unchanged when the send record refuses a send` |
| Y5 | treat an all-copies `BadRequest` as unavailable | the `BadRequest` / every-send-fails test |
| Y5 | `noOperator` on any undelivered fan-out | the same test and its mixed-failure dataset |
| Y6 | no `blocked` mark on an unreachable operator | the reachability tests |
| Y7 | full blocked rows filtered out of `/unblock t_<n>` | `unblocks a full thread blocked for over 90 days …` |
| Y8 | `support.staff_action` at debug level | the staff command tests |
| Y10 | a plain `/start` keeps the listing number | `clears the thread listing number on a plain start command …` |
| Y12 | no `blocked_at` CHECK (PostgreSQL) | `enforces PostgreSQL CHECK constraints …` |
| Y13 | closed threads purged with no age check | `prunes expired relays, closed threads and inactive threads …` |
| Y17 | a blocked user's message copied | `… stops blocked user messages` |
| Y17 | any sender's `t_` argument stored | `stores an unblock thread argument only for a configured operator …` |
| R1 | no `support.thread_erased` line | the erasure tests |
| R1 | the line written before the commit | `does not log a support thread erasure that rolls back` |
| R2 | 429 on `leaveChat` swallowed | the rate-limited `leaveChat` test |
| R2 | 401 on `leaveChat` swallowed | `fails an unauthorized leaveChat update without feeding the breaker` |
| R2 | 429 on `leaveChat` feeds the breaker | both `leaveChat` failure tests |
| R3 | no `support.header_refused` line | the rejected-header datasets |
| R5 | staff line written after a reply that throws | the throwing-reply staff test |
| R1 | an extra field in the `support.thread_erased` context | the erasure tests |
| R3 | `chat_id` added to the `support.header_refused` context | the rejected-header datasets |
| R3 | the refusal logged under another name | the rejected-header datasets |

Codex's Y9 mutation was caught in its own run; the lead did not repeat it.

**Main bot:**
- `TelegramPacer::reserve()` gained `$claim` and `$feedBreaker`; `recordFloodWait()` is new and only support calls it.
- With the defaults (`null`, `true`), the main bot's admission, breaker and probe handling is unchanged.
- Every test under `tests/Feature/{Bot,Telegram,Delivery,Owner}` passes. The only change there is the authorised one
  from the build: BOT-035 leaves the exception list of `BotCoverageTest`.

**For the production track:**
- One additive migration: `support_threads`, `support_relays` and `support_operators`, with PostgreSQL CHECK
  constraints.
- Before support is enabled:
  - a dedicated `telegram-support` queue with its own Horizon supervisor (Y15);
  - the WP-70 privacy text that names Telegram and the operators' accounts as processors (Y16);
  - a daily check of `support.thread_erased` by the support lead (R1).
- Setup, operations and alerts are in the "Support bot" section of `docs/infrastructure/telegram-webhook.md`.
  The alerts include `support.header_refused`.
