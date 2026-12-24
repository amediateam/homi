# Telegram webhook, update ledger and Bot API client

Purpose: how HOMI's bot receives updates, what it stores, how it calls the Bot API, and what the production track
does to switch it on. The application side is WP-50 (`docs/migration/wave-1/WP-50-bot-webhook-client.md`); this file
describes the code as built. Webhooks, env values, nginx, cron and alerting on the servers are the production track's
(`docs/handoff/parallel-work.md` §1). Each environment has its own bot (dev, staging, production; DEC-40). The bot
answers nothing yet: updates are stored and completed without any effect until WP-51 binds its router.

## Bot API version

Checked against core.telegram.org on 2026-12-05: **Bot API 10.5** (2026-11-22).

- **Buttons.** `InlineKeyboardButton` and `KeyboardButton` carry `style` since 9.4 (`danger`, `success`, `primary`).
  `InlineKeyboardButton.url` accepts "HTTP or tg:// URL"; `FakeBotApi` refusing anything but `https` is HOMI's own
  rule, not Telegram's.
- **HTML tags** (`parse_mode: HTML`): `b strong i em u ins s strike del span.tg-spoiler tg-spoiler a tg-emoji tg-time
  code pre blockquote`, and `<blockquote expandable>`.
- **Limits.** Message text 1 to 4 096 characters after entity parsing; caption 0 to 1 024; `callback_data` 1 to 64
  bytes; `answerCallbackQuery` text 0 to 200; `setMyCommands` at most 100 commands, a command 1 to 32 characters of
  `a-z 0-9 _`, its description 1 to 256; `setMyDescription` 0 to 512; `setMyShortDescription` 0 to 120;
  `sendMediaGroup` 2 to 10 items. Entity offsets and lengths are in UTF-16 code units; the pages do not say which unit
  the text limits count, so `FakeBotApi` counts UTF-16 code units (never more lenient than code points).
- **Webhook.** `secret_token` 1 to 256 characters of `A-Z a-z 0-9 _ -` (HOMI requires at least 32); `max_connections`
  1 to 100, default 40; an omitted `allowed_updates` keeps the previous setting. `WebhookInfo` fields: `url`,
  `has_custom_certificate`, `pending_update_count`, `ip_address`, `last_error_date`, `last_error_message`,
  `last_synchronization_error_date`, `max_connections`, `allowed_updates`.

## Request path

```text
Telegram → nginx hook.* (only /telegram/* and /up, client_max_body_size 1m)
  → POST /telegram/webhook   route hooks.telegram, bound to the host of TELEGRAM_WEBHOOK_URL
  1. group `hooks`: RecordWebhookMetrics → throttle:telegram-webhook (bot id + client address) → bindings
  2. VerifyTelegramSecretToken   X-Telegram-Bot-Api-Secret-Token, hash_equals, fail closed
  3. LimitTelegramBody           > 1 MB → 413; not application/json → 415
  4. TelegramWebhookController → UpdateLedger::accept()
        UpdateRedactor::beforeStore → EncryptedJsonPayload::seal → insertOrIgnore → ProcessTelegramUpdateJob (afterCommit)
```

- **No route without a URL.** An environment without `TELEGRAM_WEBHOOK_URL` registers no webhook route at all: `404`
  on every host, whatever `Host` header a request sends. The host is read when the routes are registered; a later
  `route:cache` needs the env present at cache time.
- **Secret.** The configured secret must be 32 to 256 characters of `A-Z a-z 0-9 _ -`; otherwise every request is
  refused. A previous secret is accepted only for 300 s after `TELEGRAM_WEBHOOK_SECRET_ROTATED_AT` (an absolute ISO
  8601 time, not in the future), and never while the current secret is malformed.
- **Limiter.** `telegram-webhook`: 3 000 requests a minute per bot id and client address.
- **Body.** The framework decodes a JSON body when it captures the request, before any middleware runs; the secret
  check is the first middleware to act on the request, and nginx caps the body at 1 MB before PHP sees it. No global
  middleware is changed. The controller reads the raw content itself.
- **Telescope** keeps no webhook request in any environment, failed ones included, and no Bot API request.

| Case | Status | Body | Side effect |
| ---- | ------ | ---- | ----------- |
| New update of an allowed type | 200 | `{"ok":true}` | one row `received`, one job |
| Same (`bot_id`, `update_id`) again | 200 | `{"ok":true,"duplicate":true}` | none; the job is queued again only while the row is still `received` |
| Type outside `allowed_updates` | 200 | `{"ok":true}` | none |
| Body not an object, no positive integer `update_id` | 400 | `{"ok":false}` | none |
| Secret missing, wrong, another environment's, malformed or not configured | 403 | error body without detail | none |
| Correct secret on another host | 404 | — | none |
| Body over 1 MB | 413 | — | none |
| Media type not JSON | 415 | — | none |
| Over the limiter | 429 | — | none |
| Store impossible (database down, ledger key or phone pepper missing, bot token blank) | 5xx | — | none; Telegram delivers the update again later |
| A handler throws later | 200 (already answered) | — | row `failed` after three exceptions |

Every answer of the group is counted in `webhook_requests_total{status}`.

## Ledger

Table `telegram_updates`: one row per (`bot_id`, `update_id`); `bot_id` is the digits of the token before `:`.
Columns besides the ids: `update_type`, `chat_id`, `from_user_id` (the sender), `payload` (text: the encrypted,
redacted update), `status`, `error`, `processed_at`, timestamps.

| State | Meaning | Next |
| ----- | ------- | ---- |
| `received` | stored, its job queued | `processing` when the job claims it |
| `processing` | a job runs it | `done`; back to `received` on an exception of the processor; re-claimed after 60 s by a re-delivered job (a killed worker) |
| `done` | processed; payload reduced to ids, types and dates | pruned after the retention |
| `failed` | three exceptions, the job's ten-minute window ran out, or closed by `telegram:close-abandoned` (`error` = `abandoned`) | pruned after the retention |

- **Cabinet contact (WP-88).** In a private contact update, the winning `insertOrIgnore` calls
  `ContactInterceptor` inside the same database transaction. The interceptor receives the sender, the contact's
  ownership id and the shared number in request memory. `PhoneWindow` checks strict access and can confirm an
  eligible draft or published window, including one opened before the cabinet was switched off. The encrypted ledger keeps the usual `is_own` and
  `phone_hmac` plus the outcome marker `cabinet: {listing_id, result, reason}` when the window takes the contact.
  Neither the number nor the contact's name or Telegram id is in the marker or job. A failed transaction rolls back
  both writes. A duplicate never calls the interceptor. Processing removes the whole contact from the ledger row.
- **The job** `ProcessTelegramUpdateJob(botId, updateId)` on the `telegram` queue (the support bot's updates on
  `telegram-support`, run by `supervisor-telegram-support`, one process): unlimited releases within ten
  minutes of its dispatch (`retryUntil`), at most three exceptions, timeout 25 s, back-off 2 s and 10 s. Updates of
  one chat run in `update_id` order: a job waits (release 1 s) while an earlier row of the chat, inserted within the
  last ten minutes, is `received` or `processing`. An atomic `UPDATE … WHERE status = 'received' OR (processing and
  older than 60 s)` lets one run at a time. A failure after the processor ran is never put back to `received`. A
  repeated delivery of a row still `received` re-arms it (`created_at` becomes now) and queues its job again; a job
  that fails leaves a row another job has just claimed. Delivery is at least once: a done write that fails after the
  handlers ran can be re-claimed after 60 s, so handlers stay idempotent on their target state.
- **Errors.** A processor's exception is replaced by `UpdateProcessingFailed`, which carries the original's class and
  `file:line` only, with no previous exception: `failed_jobs`, Horizon, the log, Telescope and `error` never see what
  the processor said. Other failures (`error` from `describe()`) keep the class and at most 200 scrubbed characters.
- **`telegram:close-abandoned`**, every five minutes: a row still `received` or `processing` 15 minutes after it
  arrived or was re-armed (the job's window plus five) becomes `failed` (`abandoned`) and loses its text.
- **Prune.** `model:prune --model=App\Models\TelegramUpdate` daily at 03:30 Asia/Tashkent deletes rows older than
  `TELEGRAM_UPDATES_RETENTION_DAYS` (blank, zero, negative or anything but whole days = 14).
- **Erasure.** `TelegramUpdate::forUser($telegramId)` matches `chat_id` or `from_user_id` (group messages, groups the
  user added the bot to, taps on inline messages); `scopeForChat()` stays for the packages that name it. Other users'
  ids inside a stored update (`reply_to_message.from`) go with the prune; a contact keeps no id since WP-56 (`is_own`).
- **Queries** of the ledger and the job run through `PersonalWrites::run()`: a failed query is reported without its
  bindings (they hold Telegram ids).

## Stored data

- **Before the insert** (`UpdateRedactor::beforeStore()`): every user or chat object, at any depth, keeps only `id`,
  `type`, `is_bot`, `language_code`, `is_premium` and `has_username`; forward fields become `is_forwarded: true`; a
  contact becomes `{is_own, phone_hmac}` — whether its `user_id` was the message's own `from.id` (WP-56, security
  review S10: no third party's Telegram id is stored) and the HMAC-SHA-256 of the normalised number with
  `PHONE_HMAC_PEPPER`; a last pass
  drops every name-like key left (`first_name`, `last_name`, `username`, `title`, `vcard`, `phone_number`, …).
- **Encryption.** The payload is encrypted with its own key, `TELEGRAM_UPDATES_ENCRYPTION_KEY` (`aes-256-cbc`), which
  may not equal `APP_KEY`. Rotating it makes the stored rows unreadable: unprocessed ones end `failed`. Rotate when
  the `telegram` and `telegram-support` queues are empty.
- **After processing** (`afterProcessing()`): an allow-list keeps ids, types, dates, statuses, the redacted user and
  chat objects and a `kind` naming the content that was there. Texts, captions, media, contacts, locations,
  keyboards, `callback_query.data`, invite links and payments are gone. A `failed` row keeps its redacted, encrypted
  payload until the prune, so a failure can be studied.
- `chat_id` and `from_user_id` are clear text (ordering and erasure need them). They are personal data: never a log
  field, never a metric label.

## Env keys

All in `backend/.env` of each environment, values only in the password manager; names in
`docs/infrastructure/environments.md`.

| Key | Use |
| --- | --- |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` | the environment's bot |
| `TELEGRAM_WEBHOOK_URL` | `https://hook.<env>/telegram/webhook`; blank = no webhook route |
| `TELEGRAM_WEBHOOK_SECRET` | 32 to 256 characters of `A-Z a-z 0-9 _ -` |
| `TELEGRAM_WEBHOOK_SECRET_PREVIOUS`, `TELEGRAM_WEBHOOK_SECRET_ROTATED_AT` | during a rotation only |
| `TELEGRAM_UPDATES_ENCRYPTION_KEY` | `base64:` + 32 random bytes (`php artisan key:generate --show`); blank = every stored type answers 5xx |
| `TELEGRAM_UPDATES_RETENTION_DAYS` | blank = 14 |
| `PHONE_HMAC_PEPPER` | at least 32 random bytes, never changed once hashes are stored; blank or short = every stored type answers 5xx |
| `TELEGRAM_WEBHOOK_MAX_CONNECTIONS` | 1 to 100; blank, not a whole number or outside the range = 40 |
| `TELEGRAM_API_BASE_URL`, `TELEGRAM_HTTP_TIMEOUT`, `TELEGRAM_HTTP_CONNECT_TIMEOUT` | the client; blank = `https://api.telegram.org`, 15 s, 5 s |
| `TELEGRAM_CONVERSATION_TTL` | seconds a conversation lives after its last update, at most 86 400; blank, zero, negative, larger or not whole seconds = 1 800 |
| `TELEGRAM_STICKER_SET` | a public sticker set for `welcome` (index 0) and `radar_saved` (index 1); blank = no sticker |

The metrics driver and the conversation store have no env key: `redis` everywhere except `APP_ENV=testing` (`array`).

## Bot API client

`backend/app/Telegram/Client/`. One client for every outbound call (WP-43's minimal client moved here).

- `TelegramClient::call(string $method, array $params = [], array $files = []): mixed` posts JSON to
  `{base_url}/bot<token>/<method>` (multipart when files are given, nested values as JSON) and returns `result`.
  `downloadFile(string $filePath): string` reads `{base_url}/file/bot<token>/<path>`; a path that is not relative
  letters, digits, `_ . - /` is refused before any request.
- **Body.** Encoded before the first attempt (`{}` without parameters): a value JSON cannot hold (invalid UTF-8) is
  an `InvalidArgumentException` naming the method only; in a multipart body a text field or a file name that is not
  valid UTF-8 is one naming the method and the field. Nothing is sent and nothing is counted.
- **Retries.** At most `telegram.http.retries` (2) more attempts, and only while the time since the first attempt,
  the wait and a whole request timeout fit `telegram.http.retry_budget` (22 s, below a job's 25 s); a slow first
  failure is therefore not retried. One request's timeout is `telegram.http.timeout` (15 s) but never more than the
  budget, so a misconfigured timeout cannot outlive the job.
  - A connection error or a `5xx` is retried, 200 ms × the attempt apart, only for a method that is safe to repeat:
    names starting with `get`, `set`, `delete` or `edit`, and `downloadFile` — except `deleteMessage` and
    `deleteMessages`, whose repeat after a delete that went through answers "message to delete not found". Any other
    method (`send…`, `forward…`, `copy…`, `answer…`, `pin…`, `stop…`, …) may have reached the chat already and is
    sent once.
  - A `429` of any method (Telegram refused it, nothing was done) is retried after its `retry_after` when that is at
    most `telegram.http.max_retry_after` (5 s) and fits the budget (a 5 s wait fits after a first attempt of up to
    2 s: 2 + 5 + 15 = 22); otherwise `TooManyRequests` is thrown at once,
    with no sleep. `retry_after` is capped at 3 600 s; an interactive reply decides with
    `TooManyRequests::fitsInteractiveWait()`, bulk senders release their job (WP-57).
  - `withoutRetries()` sends once (the share of WP-43, and every bulk sender).
- **Token.** Read from the configuration at each call; never a property, never in a serialised job (`TelegramClient`
  and `TelegramBot` serialise to nothing and resolve again). A blank or malformed token and a Bot API address that is
  not a bare `https` origin fail closed before anything is sent. Every message is scrubbed: token-shaped text, the
  configured token and webhook secrets (also URL-encoded once or more: `%3A`, `%253A`, … in either case), and every
  run of seven or more digits. A Telegram description is kept only up to its second colon or its first `"` or `«`,
  whichever comes first (`Bad Request: can't parse entities: …` keeps `Bad Request: can't parse entities`;
  `Bad Request: Wrong text "Ivan: …"` keeps `Bad Request: Wrong text`; an apostrophe does not cut): what follows
  quotes the request. The exception class is still chosen from the whole description. A transport failure names its
  class and the address with `/bot***`, never the HTTP client's message, and is never chained. Telescope keeps no Bot API
  request; Pulse groups its address without the token.
- `TelegramBot` (singleton) wraps the methods below with typed answers; parameters are arrays shaped as the Bot API
  expects.

| Group | Methods |
| ----- | ------- |
| Messages | `sendMessage`, `sendPhoto`, `sendMediaGroup`, `sendSticker`, `sendVenue`, `deleteMessage` |
| Edits | `editMessageText`, `editMessageCaption`, `editMessageMedia`, `editMessageReplyMarkup` |
| Callbacks and reactions | `answerCallbackQuery`, `setMessageReaction` |
| Files | `getFile`, `downloadFile` |
| Stickers | `getStickerSet` |
| Chats | `leaveChat` |
| Commands and menu | `setMyCommands`, `getMyCommands`, `deleteMyCommands`, `setChatMenuButton`, `getChatMenuButton` |
| Profile | `getMe`, `getMyName`, `setMyName`, `getMyDescription`, `setMyDescription`, `getMyShortDescription`, `setMyShortDescription` |
| Webhook | `setWebhook`, `getWebhookInfo`, `deleteWebhook` |
| Sharing | `savePreparedInlineMessage` |

| Telegram answer | Exception (`App\Telegram\Client\Exceptions\…`) | `telegram_send_total` result |
| --------------- | --------- | ------ |
| `429` (`retry_after`; 30 s when absent) | `TooManyRequests` | `429` |
| `403` "bot was blocked by the user", "user is deactivated", "bot was kicked" | `ChatUnreachable` | `403` |
| any other `403` | `TelegramException` (the base class) | `403` |
| `400` "message is not modified" / "message to edit not found" / "message can't be edited" / "query is too old" | `MessageNotModified` / `MessageNotFound` / `MessageCantBeEdited` / `QueryTooOld` (all extend `BadRequest`) | `400` |
| any other `400` | `BadRequest` | `400` |
| `401`, or `404` (an unknown token) | `Unauthorized` | `401` |
| `5xx` after the retries | `ServerError` | `5xx` |
| connection failure after the retries | `TransportError` | `transport` |
| another `4xx` (`409`, …), or a `2xx` that is not a Bot API answer | `TelegramException` | `400` / `transport` |
| `200` with `ok: false` | the class of its `error_code` | as that code |
| not sent (token or address not configured) | `TelegramException` (`not sent: …`) | not counted |

A failed download maps `401` to `Unauthorized`, a `5xx` to `ServerError` and any other status (also `404`) to
`BadRequest`.

## Metrics

The WP-88 ledger records `cabinet_contact_total{result}` for each returned cabinet outcome (`set`, `not_own`,
`not_uz` or `rejected`). The cabinet prompt counts `no_window` when it replies to a contact after the window closes.
`cabinet_contact_seconds` is a gauge holding the latency of the latest completed confirmation, measured from the
start of its window.

`BotMetrics` (`App\Services\Telegram\Metrics`): one Redis hash per metric on the default connection, key
`<redis prefix>ops:metrics:<metric>`, field = the sorted `label=value` pairs joined by commas (`_` without labels).
Label names are limited to `method`, `result`, `status`, `type`, `cause`, `reason`, `kind` and `feature`. The `cause` and `reason`
values come from fixed lists. A value is at most 64 characters of
`A-Z a-z 0-9 _ . -` with no run of four digits, so a chat id, a user id or a phone can never become a label (the
code throws). A Redis error loses the metric and logs `telegram.metrics.unavailable` with the exception class.

| Metric | Kind | Set by |
| ------ | ---- | ------ |
| `webhook_requests_total{status}` | counter | `RecordWebhookMetrics` |
| `webhook_ack_seconds` | histogram | `RecordWebhookMetrics`, after the answer was sent. A histogram keeps the fields `<labels>\|le=<bound>` and `<labels>\|sum` (milliseconds); the endpoint makes the cumulative buckets of them |
| `telegram_updates_processed_total{type,result}` | counter | the ledger (`duplicate`, `ignored` for a type outside the list), the job (`done`; `ignored` while the null processor of WP-50 is bound; `failed`), `telegram:close-abandoned` (`failed`). `type` is a Bot API update type, else `other` |
| `telegram_send_total{method,result}` | counter | `TelegramClient`, once per call that was sent |
| `notice_moderator_unreachable_total` | counter | Configured moderators skipped at dispatch because they have no reachable HOMI chat. The warning contains only the count. |
| `moderation_hold_total` | counter | A confirmed `mo` callback that changed a listing to held. |
| `moderation_cover_failed_total` | counter | A moderation cover original could not be read or decoded. The notice was rendered as text. |
| `bot_notice_total{kind,result="stale"}` | counter | A moderation notice dropped because the listing no longer fits its occasion. Its claim is removed. |
| `telegram_webhook_pending_updates`, `telegram_webhook_last_error_age_seconds` (`-1` without an error), `telegram_webhook_url_ok`, `telegram_webhook_allowed_updates_ok`, `telegram_updates_stuck`, `telegram_health_last_run_timestamp` | gauges | `telegram:health` |

## Handler registry

The ledger job hands each stored update to `UpdateRouter` (WP-51), bound as the `UpdateProcessor` by
`TelegramServiceProvider`. Handlers are registered by the package that owns them in that provider's `handlers()`, the
factory of the registry singleton. While the registry is empty — as at the end of WP-51 — the router sends nothing of
its own (no notice, no outdated-button alert) and answers every button silently. WP-52, WP-53, WP-54, WP-55, WP-56 and WP-88 register:

| Registration | Handler | Behaviour (specification: WP-52) |
| ------------ | ------- | --------------------------------- |
| `command('start')` | `StartCommand` | sticker and welcome; payload attribution; listing hand-off; `BotCommandList::syncChat()`. For a sender allowed to use the enabled cabinet, `owner_new` and `owner-new` offer the owner form and `owner_phone` offers the share keyboard for an open window or the app when the window is closed (WP-88) |
| `command('app')`, `command('help')`, `command('ping')` | `AppCommand`, `HelpCommand`, `PingCommand` | section 5 and 6; `/ping` details only for `telegram.admin_user_ids` |
| `command('fav')`, `callback('fl')` | `FavCommand` | the favourites list and its pages (WP-53) |
| `command('new')`, `callback('nw')` | `NewRadarCommand` | radar mark: starts the radar wizard (WP-54); «скоро» while radars are off (DEC-51) |
| `command('subs')`, `callback('sb')` | `SubsCommand` | radar mark: the radar list, the card, pause, resume, mode, hidden rules, delete and the edit's entry (WP-55); every `sb` operation answers «скоро» while radars are off |
| `command('settings')`, `callback('st')`, `callback('nop')` | `SettingsCommand`, `SettingsCallback` | the settings panel as a new message (`SettingsPanelRenderer`: quiet hours, digest, language, currency, service news; section headers `k1:nop` unless `bot.dev035` is on) and its saves (WP-56) |
| `command('owner')`, `callback('ow')` | `OwnerCommand`, `OwnerRemoveCallback` | a verified user: the status TXT-BOT-079 with `🗑 Убрать номер`; otherwise the intro with the reply keyboard (`request_contact`, `Отмена`) and the conversation `Owner` awaiting `contact`; the removal (WP-56) |
| `input(Owner, 'contact')` | `OwnerCancelInput` | while the intro is open: a contact → `ContactMessage::verifyIn()`, the only place a contact is stored: the sender's own (`contact.is_own`, not forwarded, not `via_bot`) stores the keyed hash, the date and `consent_version` in `owner_verifications` and answers TXT-BOT-078 with the reply keyboard removed; any other contact → `owner.not_own_contact`, the conversation stays. Any text (`Отмена`, a typed phone number, a phrase), a voice or other content → TXT-BOT-077, the reply keyboard removed, the conversation over — never WP-55's query (WP-56, L4) |
| `input(OwnerPhone, 'contact')` | `OwnerPhoneCancelInput` | a marked contact gets the cabinet reply; an unmarked contact gets the window-closed reply. Any non-contact message cancels and removes the keyboard without starting query processing. Commands run as usual (WP-88) |
| `label('owner.cancel')` | `OwnerCancelInput` | `Отмена` (in any language) after the conversation expired: TXT-BOT-077 with the reply keyboard removed (WP-56, R1) |
| `message(Contact)` | `ContactMessage` | a cabinet marker takes precedence here and in the `Owner` and `OwnerPhone` awaited inputs and writes no owner verification (WP-88). Outside those conversations, an unmarked own contact opens `/owner`; another person's contact gets `owner.not_own_contact` (WP-56, S6) |
| `command('privacy')`, `callback('pv')` | `PrivacyCommand`, `PrivacyDeleteCallback` | both `blockFree` (S2). The policy (`PrivacyText`: `bot.privacy.text` with the language-model sentence of the gateway's state, the analytics sentence of `analytics.posthog.host` and the support paragraph — `privacy.support`, or `privacy.support_bot` once the support bot is configured —, cut into messages of at most 4 096 characters between paragraphs, `🗑 Удалить мои данные` under the last) and the deletion (WP-56) |
| `commandFallback` | `CommandFallback` | delegates to `UnknownCommandHandler` (nothing while `bot.dev027` is off) |
| `callback('lg')` | `LanguageCallback` | `LanguageSwitcher` (settings, then the chat's command menu), then the view of the origin argument (none: `WelcomeLanguageView`, the welcome edited in place) |
| `callback('wz')` | `Wizard` | radar mark: every step of the radar wizard, the review and the save (WP-54); the edit screen and the edit save of a saved radar (WP-55) |
| `callback('fp')` | `FoundPoll` | no radar mark: the answers of the poll «Нашли жильё?», which exists only after a pause or a delete (WP-55) |
| `callback('tp')` | `FirstRadarTip` | radar mark: the first-radar tip's mode choice (WP-54) |
| `callback('cd')`, `callback('ln')` | `CardCallback`, `OpenListingByNumber` | the card buttons and the card sends (WP-53) |
| `input(WizardNew, 'amount')`, `input(WizardEdit, 'amount')` | `TypedAmountInput` | radar mark: the typed budget of the wizard (WP-54) |
| `message(Text)` | `FreeTextQuery` | radar mark: a text that is no command and no awaited input is a search description (WP-55, BOT-054, BOT-055); queues `ParseUserQuery` on the `llm` queue and answers nothing itself; a text starting with `/` (another bot's command) gets nothing. The job answers 👌 and the review «Вот что я понял — проверьте» as a new message, or the not-understood reply (TXT-BOT-043) on any refusal. «скоро» while radars are off, and nothing reaches a language model |
| `message(Voice)` | `VoiceQuery` | radar mark: a voice of at most `bot.voice.max_seconds` (60) and `bot.voice.max_bytes` (1 MB) queues `TranscribeVoiceQuery` on the `llm` queue (`getFile`, the download into memory, the transcription, then the parse of the text); a longer or larger one answers `voice.too_long` and downloads nothing (WP-55, BOT-056) |
| `message(ChatMember)` | `ChatMemberHandler` | chat reachability (`kicked` → `blocked`, `member` → `active`) |
| `messageFallback` | `NonTextMessageHandler` | a service message: nothing; other content (a photo, a sticker, a video note, an audio file, …; a contact is `ContactMessage`'s since WP-56): the not-understood reply, at most `bot.limits.out_of_scope_per_minute` a user and minute. Texts and voices are WP-55's handlers since part B |
| `nonPrivate` | `GroupChatHandler` | no reply, no user; a button answered silently; added to a chat (also by an anonymous admin; `restricted` only with `is_member`) or any later update from a group or supergroup → `leaveChat`, at most once in ten minutes per chat and 20 a minute per bot; a refused leave (other than "not a member") is tried again on the next update |

Rows with the radar mark answer «скоро» while radars are off (DEC-51); the others are not radar entries. The chat's command menu is set by the queued job `SyncChatCommands` (queue `telegram`), which
`BotCommandList::syncChat()` dispatches — from `/start`, the language switch and the listener
`SyncBotCommandsOnLocaleChange` (a locale change in the Mini App) — so no handler waits on `setMyCommands`. One queued
run per user (`ShouldBeUniqueUntilProcessing`), never two at once (`WithoutOverlapping`, released after 5 s, lock
expiring after 40 s), `timeout` 28 s (the client's budget is 22 s, the supervisor's timeout 30 s), 8 tries. A run
reads the user fresh, does nothing when the chat is not `active` or already shows the list, else calls once with no
transaction open and records the two columns conditionally; a record that lost queues one forced run. While
`supervisor-telegram` runs one process, a slow `setMyCommands` holds the processing of updates behind it.

| Step | What happens | Exit |
| ---- | ------------ | ---- |
| 1 | `IncomingUpdate` from the stored payload and its `UpdateKind`: `Command`, `Text`, `Voice`, `Contact`, `Callback`, `ChatMember`, `OtherMessage`, `Ignored` | `Ignored` (no `from`, a bot sender — but a group's or channel's `my_chat_member` from `GroupAnonymousBot` is `ChatMember` —, an unsupported type): nothing |
| 2 | A chat other than `private` → the non-private handler if one is registered (WP-52); a button of an inline message (no chat) is answered silently. No user is created | — |
| 2a | A button pressed by a Telegram id no user has (erased, or never seen): the outdated alert in the client's language and the pressed message's keyboard removed; no user is created — only a message or a command creates one (WP-56, security review S13). While no handler is registered: the silent answer only | — |
| 3 | The actor (`UserResolver::fromBotUpdate()`; a membership update only finds a known user) and `BotContext` | — |
| 4 | Per-user limits (`UpdateLimits`), counted for a blocked user too | dropped with or without a notice |
| 5 | Access guard: a blocked user gets the silent answer of a button, nothing else — except a command or a callback action registered `blockFree` (`/privacy`, `pv`; WP-56, S2), which runs once the limits pass | — |
| 6 | Dispatch (table below) | — |
| 7 | `Responder` runs the replies the handler returned, in order | — |
| 8 | Callback guarantee: one silent `answerCallbackQuery` when nothing answered; never a second answer; `QueryTooOld` is ignored | — |

| # | Update | Goes to |
| - | ------ | ------- |
| 1 | A command with a registered `CommandHandler` | that handler, with the payload after the command |
| 2 | Any other command of this bot | the command fallback, if registered; else nothing, logged once |
| 3 | A callback that `CallbackCodec::decode()` reads, whose action has a handler and whose `accepts()` is true | that handler (or `bot.radar.soon`, below) |
| 4 | Any other callback | `StaleCallbackHandler` (below) |
| 5 | `Text`, `Voice`, `Contact` while the current conversation has `awaiting` set and an input handler is registered for its kind and `awaiting` | that input handler |
| 5a | `Text` equal to a label registered with `label(key, class)` in any of `ru`, `uz`, `en` (`owner.cancel`, WP-56 R1) | that handler — before row 6 and the radar switch |
| 6 | `Text`, `Voice`, `Contact`, `OtherMessage` with a registered `MessageHandler` for the kind | that handler |
| 7 | Any other private message | the message fallback, if registered; else nothing |
| 8 | `ChatMember` | its `MessageHandler`, if registered |

`HandlerRegistry` (one instance per application): `command(name, class, radar, blockFree)`, `commandFallback(class)`,
`callback(action, class, radar, blockFree)`, `message(UpdateKind, class)`, `input(ConversationKind, awaiting, class)`,
`label(catalogue key, class)`, `messageFallback(class)`, `nonPrivate(class)`. `blockFree` cannot be combined with
`radar`. A command, an action, a message kind or an input registered twice
throws at boot. Contracts in `App\Telegram\Handlers\Contracts`: `CommandHandler::handle(ctx, payload)`,
`CallbackHandler::accepts(ctx, payload)` (argument validation, no side effect) and `handle(ctx, payload)`,
`MessageHandler::handle(ctx, update)` (also for inputs), `NonPrivateHandler::handle(update, bot)`. A handler returns a
list of replies. Its exception goes to the job, which retries, and after the last attempt `UpdateRouter::failed()`
sends `bot.common.error` at most once in ten minutes per chat. A retry runs the handler again: `handle()` must be
idempotent per ledger row (written against the target state) and return the same replies, of which the responder
sends only those not yet done (below).

**Radar switch (DEC-51).** `command()`, `callback()`, `message()`, `input()` and the two fallbacks take `radar: true`.
While `radar.creation_enabled` is anything but `true`, a marked registration is not called: the user gets one new
message `bot.radar.soon` (a button its silent answer first; the pressed message is not edited), no conversation is
opened and nothing is written. A text or a voice gets it at most once a minute per user, a command, a contact and a
button every time. The switch applies to a selected registration only: a button whose `accepts()` is false is outdated
(row 4) whatever the switch.

## Reply conventions

Replies are readonly objects in `App\Telegram\Replies`, run in order by `Responder::send(BotContext, replies)`. A text
given as a string is escaped; an `HtmlString` (from `BotText::get()` or `Html`) is sent as it is. Texts are cut to
4 096 UTF-16 units, captions to 1 024, the text of an answer to 200.

| Reply | Bot API call |
| ----- | ------------ |
| `SendMessage(text, keyboard?, silent = false)` | `sendMessage`, `parse_mode: HTML`; `silent` = `disable_notification`; `->forConversation($conversation)` writes the sent `message_id` into that conversation while it is still the current one |
| `EditMessage(text, keyboard?, messageId?)` | `editMessageText` on the pressed message (or the conversation's message) |
| `EditKeyboard(keyboard?, messageId?)` | `editMessageReplyMarkup`; `null` removes the keyboard |
| `Toast(text)`, `Alert(text)`, `SilentAnswer` | `answerCallbackQuery` with text, with `show_alert: true`, or empty |
| `SendSticker(name)` | `sendSticker` through `StickerRegistry` |
| `React(emoji)` | `setMessageReaction` on the user's message |
| `SendVenue(latitude, longitude, title, address)`, `SendMediaGroup(photos, caption?)` | `sendVenue`, `sendMediaGroup`; a photo is a Telegram `file_id` or an `https` address on the host of `filesystems.disks.public.url` (`MEDIA_PUBLIC_URL`), anything else throws when the reply is built |

| Outcome | Responder |
| ------- | --------- |
| A second `Toast`, `Alert` or `SilentAnswer` for one button, or an answer to an update that is not a button | throws under tests; skipped with the warning `bot.reply.answer_skipped` otherwise |
| `MessageNotModified` | success; the button is still answered |
| `MessageNotFound`, `MessageCantBeEdited` on an edit | `info` `bot.reply.edit_skipped`, next reply |
| `QueryTooOld` on an answer | ignored; the button counts as answered |
| `ChatUnreachable` (`403` blocked, deactivated, kicked) | the event `App\Events\Telegram\ChatUnreachable(userId)`; the remaining replies are dropped. The router's own notices raise it too |
| A refused sticker | skipped with one warning `bot.sticker.skipped` per sticker, reason and day; a refused set (400) or an index past its end is cached as a miss for a day, a 5xx is not; `telegram:assets:refresh` clears the misses and the warnings; the next reply is sent |
| Any other failure | thrown: the job retries. The replies done are recorded per ledger row (`bot:replies:<row id>`, one hour: the count and the `message_id` of each send), so a retry sends only the rest; an answer already given counts as given, and a skipped `forConversation` send still writes its recorded `message_id` |

| Convention | Rule | Source |
| ---------- | ---- | ------ |
| Edit or new | A callback edits the message it came from. A new message is sent only for: the wizard step after a typed amount, a card opened by number or from `/fav`, the starter list, the first-radar tip, the venue, the photo album, the poll — and two answers legacy does not have: the number shown by `📞 Показать номер` (WP-53) and `bot.radar.soon` | BR-BOT-001 |
| Toast | `answerCallbackQuery` with text: TXT-BOT-048 … TXT-BOT-056, TXT-BOT-062 … TXT-BOT-067, TXT-BOT-075 | BR-BOT-002 |
| Alert | `show_alert`: TXT-BOT-039 only | BR-BOT-002 |
| Silent | 14 kinds: wizard step buttons, `✏️`, `◀️ Назад`, `✖️ Отмена`, the welcome language buttons, `✏️ Изменить`, `🗑 Удалить` (first step), `◀️ К списку`, poll answers, number buttons, `📍 На карте`, `📷` (on success), `🗑 Убрать номер`, `/settings` headers | BR-BOT-002 |
| Selected option | prefix `✅ `; in the district list every ticked item | BR-BOT-003 |
| Button styles | `primary`: BTN-001, BTN-035, BTN-004, BTN-034, BTN-028, BTN-056; `danger`: BTN-058; all others default | BR-BOT-004 |
| Reply keyboard | `/owner` and the cabinet phone prompt | BR-BOT-005 |
| Unchanged re-render | "message is not modified" counts as success and the callback is still answered | BR-BOT-076 |
| Numbers and time | `ru` `18 657`, `$1 000`; `en` `18,662`; Asia/Tashkent | BR-BOT-008 |

Keyboards (`App\Telegram\Keyboards`). `InlineKeyboard`: `row()`, `callback(label, data)` (data of the grammar below,
at most 64 bytes, checked when the button is added), `url(label, url)` (`https` on the allow-list of `Html`: `t.me`, the
Mini App's host, the site's host — never `http`, `tg://` or another host), `webApp(label, url)` (the Mini App's address
or a path under it, without a `.` or `..` segment, a backslash or an encoded dot or slash), `primary()`, `danger()`
(the field `style`, Bot API 9.4, one per button; a client without it shows a default button), `selected(bool)` (prefix
`✅ `), `maxPerRow(n)`. `ReplyKeyboard`: `requestContact(label)`, `text(label)`,
`remove()`; `TelegramArchTest` allows it in `App\Telegram\Handlers\Owner` only. Labels are plain text
(`BotText::plain()`).

## callback_data registry

```text
k1:<action>[:<arg>]{0,4}      whole string at most 64 bytes (UTF-8)
action  [a-z]{2,4}
arg     [A-Za-z0-9_-]{1,26}
```

`k1` is the grammar's version and `:` the only separator; one regular expression checks the whole string before it is
split. Listing numbers, dictionary ids and amounts travel in base 36 (`CallbackCodec::toBase36()` / `fromBase36()`,
lower case, no leading zero); a radar travels as its ULID. `CallbackCodec::encode(action, ...args)` refuses what it
would not decode; `decode(data)` gives a `CallbackPayload` (action, arguments) or null. An action belongs to exactly
one handler. A handler never trusts an id: it finds a radar through the actor's relations and a listing through the
listing source, and "not found" and "not yours" look the same (SEC-REQ-014). Buttons that change a state carry the
target state (`fv:1`, `fv:0`). There is no legacy decoder: a legacy button is outdated.

| Action | Data | Registered by |
| ------ | ---- | ------------- |
| `lg` | `k1:lg:<ru, uz or en>[:<origin>]`; no origin = the welcome, `s` = the `/settings` panel (`SettingsLanguageView`: the toast `Сохранил ✅` and the pressed panel re-rendered, both in the new language) | WP-52; WP-56 adds `s` |
| `nw` | `k1:nw` (start a wizard) | WP-52 with `InterimHandler`, then WP-54 |
| `wz` | `k1:wz:<sid>:<op>[:<value>]`; operations `s1:<rl, rd or sl>`, `s2:<object>`, `s3:<1, 2, 3, 4p, 12, 23 or any>`, `ct:<city>`, `zn:<center, near_center or metro>`, `ds:<district>`, `wc`, `dn`, `s5:<amount or any>`, `bm`, `am`, `s6:<any, na or ow>`, `s7:<fa, me, wo or any>`, `s8:<nf, al or any>`, `bk`, `cx`, `ed:<step>`, `rx:<position>` (the position of the relax option in the flow the review rendered; its code is checked again against a fresh flow), `sv` (the review of a new radar, or the edit screen `edit_screen` of a saved radar, WP-55) | WP-54; WP-55 in edit mode |
| `tp` | `k1:tp:<radar>:<in or dg>` (first-radar tip) | WP-54 |
| `ln` | `k1:ln:<listing number>:<f, s or n>[:<radar>]` — send a card (`OpenListingByNumber`): `f` from the `/fav` list, `s` from a starter list (only `s` may carry the radar), `n` the number button | WP-53; WP-54, WP-57 |
| `fl` | `k1:fl:<page>` (`/fav` paging, page from 1 in base 36; `FavCommand`, which edits the same message) | WP-53 |
| `cd` | `k1:cd:<listing number>:<op>[:<value>]` (`CardCallback`); operations `map` and `ph` (no value), `ct` (optional request ULID for a given notice, WP-89), `fv:<1 or 0>` and `rt:<1 or 0>` (the state the press sets), `ag:1` (`ag:0` only while `bot.dev010` is on), `hs`, `hx` (submenu, cancel), `hc[:<radar>]`, `hd[:<radar>]`, `ha[:<radar>]` (a hide rule; the radar, an upper-case ULID, once the radar choice named it). Any other operation or value is outdated; the channel, district and author are read from `listing_refs`, never from the data | WP-53 |
| `sb` | `k1:sb:0:ls` (the radar list, `/subs` edited into the pressed message) and `k1:sb:<radar>:<op>[:<rule>]` (`SubsCommand`, radar mark); operations `op` (card), `ps`, `on`, `dg`, `in` (pause, resume, digest, instant), `ra` (clear the hide rules; with `bot.dev033` on: ask first), `ed` (edit), `dl`, `dly`, `dln` (delete, confirm, cancel); with `bot.dev033` on also `hr` (the rule list), `rr:<rule id in base 36>` (remove one rule), `ray` (clear them all, confirmed). The radar is an upper-case ULID found through the actor's radars: an unknown or foreign key is outdated, except `dly`, which answers the toast and the list again (a second confirm deletes nothing). The writes (`ps`, `on`, `dg`, `in`, `ra` with `bot.dev033` off, `ray`, `rr`, `dly`) count against the radar-write bucket the bot shares with the API's `v1-radars` (`RadarWriteLimit`, 30 a minute, SEC-REQ-027): over it the toast `common.slow_down`, nothing written; a retried row is not counted again. A decided press is kept per ledger row (`bot:sb:row:<row>`) and the latest row per user and radar (`bot:sb:latest:<user>:<radar>`) | WP-54 with `InterimHandler` (`0:ls`, `<radar>:op`), then WP-55 |
| `fp` | `k1:fp:<p or d>:<hm, el, se or st>` (the answer, the trigger pause or delete) and `k1:fp:w:<tg, ol, si, ag, fr, st or ot>` (where; fills the latest `elsewhere` row); no radar column, no radar mark. An answer `p`/`d` needs the user's open poll — that trigger on that message (`bot:fp:open:<user>` = `<p or d>:<message id>`, written once the poll is sent, cleared by the answer; a retried row that sends the poll again reopens it only while its earlier poll is still the open one, `bot:fp:sent:<row>`, one hour); any other `p`/`d` press (an older poll once a newer one was sent or any poll answered, the other trigger, a forged answer on another message) gets the outdated alert, loses that message's keyboard and stores nothing; a place `w` needs no open poll. One answer per poll message and presser (the marks of a user's polls in one key, `bot:fp:marks:<user>`, message id → stage, 31 days, and the 30 s lock `bot:fp:lock:<user>`); a taken answer and a press on an answered poll are silent. Erasure forgets the marks, the open poll and the `bot:sb:latest:` keys | WP-55 |
| `st` | `k1:st:<q, d, c or n>:<value>` (`SettingsCallback`): `q` and `d` the index of an option of the current `options.quiet_hours` / `options.digest_hours` (`SettingsOptions`; canonical decimal, inside the list), `c` `USD` or `UZS`, `n` `1` or `0` (service news, bot-only). Saves through `SettingsService::patch()` (also the current option), toasts `Сохранил ✅`, re-renders the pressed panel; a value outside the current list is outdated. No radar mark | WP-56 |
| `nop` | `k1:nop` (the `/settings` section headers, `SettingsCallback`: answered silently, nothing else; LB-BOT-026, left out of the keyboard while `bot.dev035` is on) | WP-56 |
| `ow` | `k1:ow:<rm, rmy or rmn>` (`OwnerRemoveCallback`, no id: acts on the presser only): `rm` deletes the presser's owner verification at once and edits the message into `owner.removed` without buttons, silently (legacy, LB-BOT-023); with `bot.dev032` on, `rm` asks first and `rmy` / `rmn` confirm or restore — while it is off they are outdated. No radar mark | WP-56 |
| `pv` | `k1:pv:<dl, dly or dln>` (`PrivacyDeleteCallback`, no id: acts on the presser only): `dl` edits the pressed message into `privacy.delete_confirm` with `🗑 Да, удалить всё` (`dly`, `danger`) · `✖️ Отмена` (`dln`), silently, and opens the conversation `PrivacyDelete` holding that message's id (and the session id of a radar wizard it replaced, carried on over an earlier `PrivacyDelete`); `dln` there restores the policy's last message with its button; `dly` there closes the confirmation, answers silently, edits the message to `privacy.deleting` without buttons and queues `EraseUserFromBot` after commit. `dly`/`dln` on any other message, pressed again or forged, is outdated. No radar mark | WP-56 |
| `rq` | `k1:rq:<request ULID>:<gv, dc, rf, ra, ud or lt>` (`RequestAnswerCallback`). Scoped to the owner's listings through `RequestAnswers`, including while the cabinet is off. A closed window alerts and refreshes the sent notice. | WP-89 part A |
| `mo` | `k1:mo:<owner listing ULID>:<hd, hdy or hdn>` (`ModerationCallback`). The sender must be on the current `owner.moderator_ids` list. `hd` shows «Да, снять» and «Отмена», `hdn` restores the original keyboard, and `hdy` holds the listing. A held or gone listing removes only the pressed copy's buttons. Other senders receive the generic stale alert. | WP-89 part B2 |

The moderation audit stores the operator as `user:<HOMI user id>`. Application logs record the listing and action.
A moderator hold takes the listing out of the feed. The operator uses `owner:release` to return it.

`SendContactQuotaAlert` tells each moderator of `owner.moderator_ids`, once per account and day, that an account passed
the hard limit of contacts (DEC-138): the internal user id, the day's count and the `access:block` command. It has no
button and no `bot_notices` row; without moderators nothing is sent.

Each package adds its rows here when it registers them; the specification of the registering package is
authoritative for its operations.

A native request-mode card without phone access adds the final URL row `card.contact_owner` («✉️ Связаться с хозяином»)
when the viewer has no request or its status is `expired`. The URL uses `startapp=c_<number>` to open the request sheet.
The row requires a Mini App link and a default card. An eligible viewer whose request is `given` sees the phone row.
A native owner card keeps «Это риелтор» under `bot.dev010` (DEC-86).

`EraseUserFromBot` runs on `default` with an encrypted payload and up to 290 seconds of uniqueness per user. The first
confirmation acquires a 300-second cache lock, passes its owner token to the job and edits the message to
`privacy.deleting`. If the edit delays dispatch, the uniqueness window can shorten so it expires before the claim.
A second confirmation during the claim answers `privacy.delete_running` («Удаление уже идёт») and leaves that message
as it was. The user can submit a new request when the claim expires if the job was lost.

The job has three attempts, backoffs of 10 and 60 seconds, and a 55-second timeout. It erases through `ErasureService`,
resets the chat’s commands and edits the confirmation to `privacy.deleted` in its original locale. A Telegram 429 on
that edit releases the job for `retry_after` seconds, capped at 120. Successful erasure clears the claim with the
user's other bot state. At terminal failure, if the user still exists, the job releases the claim using its owner
token so the user can retry immediately. A surviving user row or an unreadable database triggers
`bot.privacy.erase_failed`, increments `privacy_bot_erase_failed_total` and shows `privacy.delete_failed`. With an
unreadable database the claim expires on its own. For an erased user, the job still shows `privacy.deleted` and
counts `privacy_bot_notify_failed_total` if Telegram ultimately refuses that edit. Failure logs carry exception
classes only. Telescope excludes the job.

**Outdated buttons.** `StaleCallbackHandler::replies(locale, removeKeyboard = true)` is the alert `bot.stale.alert`
(«Форма устарела — начните заново: /new», `show_alert`) and the removal of the pressed message's keyboard; it writes
nothing. The router uses it for data the codec cannot decode (forged, truncated, longer than 64 bytes, a version other
than `k1`), an action without a handler and `accepts()` false (a wizard button whose `sid` is not the current
conversation's). A handler returns it for an object that does not exist for the actor; WP-53 passes
`removeKeyboard: false` for a card whose listing is gone.

| # | Case | Behaviour |
| - | ---- | --------- |
| 1 | A button of a conversation a newer one replaced | the alert; the keyboard of that message removed; nothing changed |
| 2 | A button of a conversation idle longer than the TTL | the same |
| 3 | A button after the state was lost | the same |
| 4 | Forged, truncated or 65-byte data; an unknown action; a version `k2` | the same |
| 5 | Data that names a radar of another user | the same; the other user's radar unchanged |
| 6 | The message of the button was deleted | the alert; the failed keyboard removal ignored |
| 7 | The answer arrives after Telegram's window | `QueryTooOld` ignored; the keyboard still removed; the update ends `done` |

## Conversation state

One active conversation per user and bot, on the server, with a TTL. A handler reaches it through
`BotContext::conversation()`.

| Item | Contract |
| ---- | -------- |
| Store | cache store `telegram.conversation.store`: `redis`; `array` under `APP_ENV=testing` (no env key) |
| Key | `bot:conv:{bot_id}:{user_id}` — the internal user id, never the Telegram id; a user id that is not positive throws |
| Payload (JSON) | `{kind, sid, message_id, step, data, awaiting, edit_radar, updated_at}` |
| `kind` | `App\Enums\Telegram\ConversationKind`: `WizardNew`, `WizardEdit`, `Owner`, `OwnerPhone`, `PrivacyDelete` |
| `sid` | six random characters of `[a-z0-9]`, new for every `begin()`; every button of the conversation carries it |
| `message_id` | the message the conversation edits (BR-BOT-016); null when `begin()` runs before the message that starts it is sent, until `SendMessage::forConversation()` writes it |
| `data` | the draft of the owning package: ids and enum values only. Keys and strings are `[A-Za-z0-9_-]{1,32}` without a run of nine digits once `-` and `_` are dropped; numbers, booleans and nulls as they are; a nested array is a list of such values, without keys. A name, a phone or a message text — as a value, a key or nested — throws before anything is written |
| `edit_radar` | the radar of edit mode: a ULID, else `begin()` throws |
| `awaiting` | `null`, or the free-form input the conversation waits for (`amount` in the wizard, `contact` in `Owner` and `OwnerPhone`), `[a-z_]{1,32}` (`Conversation::AWAITING`, the pattern of `HandlerRegistry::input()` too); the router sends a text, a voice or a contact to the input handler registered for the kind and `awaiting` |
| TTL | `telegram.conversation.ttl` from `TELEGRAM_CONVERSATION_TTL`, at most 86 400 s (blank, zero, negative, larger or not whole seconds = 1 800 s); every `update()` refreshes it |
| API | `ConversationStore::for(userId, botId = null, ledgerRowId = null)` (handlers get it from `BotContext::conversation()`): `begin(kind, messageId or null, data = [], editRadar = null)` (replaces any current one, except one begun by the same ledger row, which it returns unchanged so a retry keeps its `sid`), `current()`, `update(conversation)` (false, and nothing written, when another conversation replaced it), `forget()`, `matches(sid)` |

A wizard message is outdated when the user started another conversation of any kind after it, when the conversation
was idle longer than the TTL, or when none exists (finished, cancelled, erased, Redis flushed): `matches($sid)` is
false in each case. Plain commands (`/subs`, `/settings`, `/fav`, `/start` without a payload) do not touch the conversation. Two presses
of one user are serialised by the per-chat order of the queue, so no lock is taken. `forget()` is called by the
erasure of every source (WP-56): `ErasureService` reads the bot's state of the user inside its transaction and
forgets it after the commit through `App\Services\Telegram\BotUserState` — the conversation, the router's limiter
buckets, the query claims of the chat's messages of the last hour, the card memos and album locks of the cards pressed
in that hour, an open wizard's save keys, the tip stamp, the hand-off buckets and the poll lock. Telescope keeps no cache event or Redis command on a `bot:conv:` key (matched anywhere: the Redis store
writes the cache prefix and the key without a separator), and Pulse records no cache interaction on a `bot:` key.

## Assets

`config('telegram.assets')`:

| Entry | Value | Used by |
| ----- | ----- | ------- |
| `stickers.welcome`, `stickers.radar_saved` (BOT-010) | `{set: <sticker set name>, index: <n>}`, `{file: resources/telegram/stickers/<name>.webp}` or `null`. While `TELEGRAM_STICKER_SET` is set, both come from that public set (indexes 0 and 1); blank = `null` | WP-52 (`SendSticker('welcome')`), WP-54 (`SendSticker('radar_saved')`) |
| `profile.avatar` (BOT-009), `profile.description_picture` | repository path of the source file, or `null` | the BotFather checklist of WP-58; no Bot API call sets them |

`StickerRegistry::fileId(name)`: cache key `bot:asset:{bot_id}:{name}` in the default cache, without expiry, because a
`file_id` belongs to one bot. A `set` entry calls `getStickerSet` once and keeps the sticker at `index`. A `file` entry
has no id until the first `SendSticker` uploads the file and keeps the `file_id` of Telegram's answer. A `400` on a
cached id drops it. A set Telegram refuses (`400`) and an index past the end of the set are kept as a miss for a day
(`bot:asset_miss:{bot_id}:{name}`), so a broken asset costs one call a day; another failure is not kept. A `null` or
unknown entry makes no call: the bot sends text only. HOMI's artwork is a product-owner
input (Q-BOT-022): until it exists the entries are `null`; asset files enter the repository only with the product
owner's permission, and the legacy mascot stickers are not copied.

## Bot profile

The desired profile lives in `backend/config/telegram_profile.php`. It uses the existing brand and bot
catalogues for the default, Russian, Uzbek, and English profile, and the same command lists as the
per-chat menus. All four descriptions use the existing trilingual copy. The default menu is a
`web_app` button with the Russian label and the address returned by `MiniAppUrl::home()`.

Run these commands from `backend/` with the target bot's configuration.

| Command | Result |
| --- | --- |
| `php artisan telegram:profile dump` | Reads the live profile and writes `storage/app/telegram-profile-<username>-<date>.json` with the bot token redacted. |
| `php artisan telegram:profile diff` | Prints the needed changes and the manual checklist. Exits `0` when the desired profile is already live and `1` on drift or a refusal. |
| `php artisan telegram:profile sync` | Applies only the differences, with at least one second between writes. Run `diff` afterward to verify the result. |

For the main bot, `diff` and `sync` require a valid HTTPS Mini App address and validate the desired texts before
calling Telegram. Set `TELEGRAM_SUPPORT_USERNAME` before the main bot's first comparison or sync outside `local`
and `testing`. In those two environments an empty support contact produces a warning. For the support bot's own
profile, follow the [support bot setup](#support-bot).

The production track runs `diff`, then `sync --approved --by=<operator>`, then `diff` on staging and again
on production. Every environment outside `local` and `testing` requires `--approved`, `--by` and
`TELEGRAM_PROFILE_SYNC_ALLOWED=true` for sync. The switch is set to `true` in the environment's vault for the run only
and back to `false` right after, and both vault changes are recorded. On local and testing runs, the command refuses a bot whose
username appears in `telegram.profile_protected_usernames`. The production track supplies those usernames.
The `telegram.profile.synced` log records the operator, environment, bot username, applied setting names
and whether the sync stopped partway.

The Bot API 10.5 lets the command read inline mode and group joining through `getMe` and switch both
off through `setMySettings`. Complete the following items in BotFather or check them on the live profile.

| Item | What to check |
| --- | --- |
| Avatar | Use the approved HOMI logo once the product owner supplies it. |
| Description picture | Use the approved HOMI banner once the product owner supplies it. |
| Main Mini App | Set the Mini App address for the environment. |
| Privacy policy | Set the HOMI landing privacy page from WP-61. |
| Username | Verify it matches `TELEGRAM_BOT_USERNAME` and the username returned by `GET /api/v1/reference`. |

## Commands

### `telegram:webhook {set|info|delete} {--drop-pending}`

For a developer's **own dev bot** only. Every refusal exits 1 before the client is built, so nothing is sent:

- **Environment.** Both the application's environment and `app.env` must be exactly `local`, or exactly `testing`
  under PHPUnit (an allow-list: `Production`, `prod`, `staging2`, `--env=local` on a server whose `APP_ENV` says
  otherwise, and `APP_ENV=testing` typed in a server's shell are refused, with "Webhooks of staging and production
  are set by the production track from the server (the first developer approves).").
- **Host.** While `TELEGRAM_WEBHOOK_URL` is set, every action (`set`, `info`, `delete`) is refused when its host —
  lowercased, without a trailing dot — is not made only of `a-z 0-9 . -` (a full-width dot, a space, a `%`, a
  non-ASCII letter) or is in `telegram.webhook.protected_hosts` (`hook.homi.uz`, `hook.staging.homi.uz`): a machine
  configured with a server's webhook URL holds a server's bot. `info` and `delete` run with no URL set.

- `set` also refuses a blank URL or secret, a secret the webhook would refuse, a URL that is not `https` and a URL
  with a user or password. The URL it prints is scrubbed. A `.loc` host gets a warning
  (Telegram cannot reach it) and the call is sent. It sends `setWebhook` with `url`, `secret_token`,
  `allowed_updates` (`message`, `callback_query`, `my_chat_member`), `max_connections` and `drop_pending_updates` =
  `--drop-pending`.
- `info` prints `getWebhookInfo`: URL, pending count, last error time in Asia/Tashkent, last error message, maximum
  connections, update types. `delete` calls `deleteWebhook`.
- No output holds the token or the secret; a Bot API error ends with exit 1 and its scrubbed message.

Two developers sharing one dev bot overwrite each other's webhook (`docs/handoff/parallel-work.md` §7).

### `telegram:assets:refresh`

Drops the cached sticker `file_id`s and misses of this environment's bot (the names of `telegram.assets.stickers`), so
the next send resolves each again; other bots' ids stay. No Bot API call; safe in every environment. Run it after an asset or
`TELEGRAM_STICKER_SET` changed.

### `telegram:health {--json}`

Allowed in every environment; it calls `getMe` and `getWebhookInfo` only. Scheduled every five minutes on staging and
production (`onOneServer`, `withoutOverlapping`).

| Check | Passes when | Fails with |
| ----- | ----------- | ---------- |
| `token` | `getMe` answers | `token_invalid` (`401`/`404`), `unreachable`, `not_configured`, `error_<label>` (any other Bot API error; `<label>` is its metric result: `429`, `400` or `403`) |
| `username` | `getMe.username` equals `TELEGRAM_BOT_USERNAME` (case-insensitive) | `mismatch` |
| `url` | the webhook URL equals `TELEGRAM_WEBHOOK_URL` | `not_set`, `mismatch` |
| `allowed_updates` | the webhook's update types equal the three configured ones (any order) | `default` (none set), `mismatch` |
| `last_error` | `last_error_date` is not newer than the one the previous run saw (cache `telegram:health:last_error:<bot id>`) | `new_error`: a new delivery error fails one run, then passes while it stays the same |
| `pending` | `pending_update_count` < 100 | `backlog` |
| `stuck` | no ledger row is `processing` since its claim more than ten minutes ago (the job's window), and none is still `received` ten minutes after it arrived | `<n>_rows`; `telegram:close-abandoned` closes such rows at 15 minutes |

Exit 0 when all pass, else 1 and one `error` record `telegram.health.failed` with the names of the failed checks. The
output names checks and reasons only: no token, secret, URL or Telegram error text. When the Bot API cannot be
reached (`TransportError`, `ServerError`, not configured) `telegram_health_last_run_timestamp` is not updated, so a
monitor sees it age; a `401` still updates it (Telegram answered) and the error record raises the alert.
`--json` prints `ok`, `checks` (`ok` and `detail` per check), `failed`, `pending_update_count`,
`last_error_age_seconds`, `stuck_updates` and `checked_at`.

### `delivery:pause {on|off|status} [--by= --reason=]`

`on` pauses outbound radar delivery and other paced sends. The switch is a shared cache key, read before every message;
`on` and `off` need `--by` and `--reason` and write one `operator_actions` row each (`delivery.pause`,
`delivery.resume`). `status` says since when and by whom; a second `on` keeps the first start. `on` pauses even when the
audit cannot be written, and then exits 1; `off` changes nothing in that case. The gauge `delivery_paused_seconds` holds
the age of the pause (0 while off, -1 for one without a recorded start), and `HomiDeliveryPaused` fires after an hour.
Lift the pause with `php artisan delivery:pause off --by=<name> --reason=<text>`; `php artisan cache:forget
delivery:paused` lifts it too, without an audit row, so keep it for a command that does not work.

### `delivery:recheck-delivered`

Scheduled every 15 minutes (`withoutOverlapping`, `onOneServer`); WP-57 part B, B2 and G7. It asks the card source
again about the listings whose cards were sent in the last `delivery.recheck_days` (14) and raises
`ListingWithdrawn(<n>, 'source')` only on a positive signal: a preview with a status text, or a number the legacy source
answered `404` for (`listing_refs.gone_at`). The recheck skips merged numbers, failed batches, an open legacy breaker,
stubs and native numbers. Native listing events dispatch their card edits. While `delivery:pause` is on, the recheck
waits. The caps are
`recheck_max_withdrawals` (200) a run and `recheck_max_withdrawals_per_day` (1 000) a Tashkent day; a batch of ten or
more with more than half withdrawn stops the run with the warning `delivery.recheck_anomaly`; the batch is read first
again by the next run, so the recheck stays stopped until an operator acts. Check a few of the logged batch's numbers
at the source (the oldest `sent` copies come first). If they really are gone (a backlog after a long pause, say), run
`php artisan delivery:recheck-delivered --accept-anomaly --by=<you> --reason=<why>`, once per 200 withdrawals; it
writes an `operator_actions` row and keeps the pause, the breaker and both caps. If they are live, the source is wrong:
leave the recheck stopped and raise it with the source. Each event edits the delivered cards into «🚫 Объявление снято»
(paced, on `notifications`) and digests are re-rendered from their snapshot.

### `delivery:sweep-native-takedowns`

Scheduled hourly with `onOneServer`. The sweep queues paced `EditCardWithdrawn` takedown edits for native rows in
`sent`, `edited_withdrawn` or `edit_failed` whose takedown mark is between ten minutes and seven days old.
Digest rows are excluded. Each copy gets up to three sweep dispatches, tracked for eight days in
`delivery:native-sweep:<copy id>`. Later purges, erasures and replays preserve the original takedown time. During a
delivery pause the sweep logs `delivery.native_takedown_sweep_skipped` and exits before measuring or dispatching.

The `delivery.native_takedown_sweep` log records the number dispatched. At the start of an active run,
`native_takedown_unedited` counts eligible `sent` and `edited_withdrawn` copies whose takedown mark is more than an
hour old. The informational `native_takedown_edit_failed` gauge counts eligible `edit_failed` copies across the
full sweep window.

### `delivery:withdraw {number} --by= --reason= [--restore]`

The operator's takedown for an author's request made to HOMI (WP-57 part B, B8 and G1–G6). It marks the number, the
listing it is merged into and every number merged into that one (`listing_marks.taken_down_at`), writes one
`operator_actions` row for the command (append-only, the number as given), and raises `ListingWithdrawn(<n>, 'takedown')` now and once more five
minutes later. From then on no API method, bot card or personal list serves the listing, and every delivered message
about it is edited: cards and album photos to a neutral placeholder photo, captions and texts to the notice, the phone
reply to the notice, digest rows to «🚫 снято». `--restore` requires a marked number. It clears the marks and leaves
previously edited messages as they are. Both ways require an entirely legacy set of numbers, including the survivor and
every alias: with an owner listing in it (number 10000000 and up) the command writes nothing, exits 1 and prints what to
use — `owner:hold` (back with `owner:release`) or `owner:withdraw` (back with `owner:restore`).
Support still forwards the author's request to the source (WP-56's privacy text).

What a takedown cannot reach: messages older than the copy log's 30 days (their ids are pruned), digests sent before
WP-57 part B (no snapshot), the «На карте» venue reply and the launch hand-off message (not logged), copies a user
forwarded or saved, and the listing's photos at their source address (the legacy CDN or HOMI's media disk). Listing
counts (`/listings/count`, `new`, `flow`) may count the number until the source drops it.

### `telegram:broadcast {action} {id?} --by=`

Service-news broadcasts (WP-57 part B, B9–B11 and G13–G19). Actions: `draft --audience=service_news --ru= --uz= --en=`
(Telegram HTML allow-list, each text at most 4 096 UTF-16 code units), `dry-run {id}` (prints the audience count and a
one-time token, valid 30 minutes), `confirm {id} --i-understand [--token=]` (asks for the token with a hidden prompt
when it is not given; starts the broadcast), `status {id}`, `pause {id}`, `resume {id}`. `--by` names the operator on
every action that changes state, each written to `operator_actions`. `TELEGRAM_BROADCAST_ENABLED` is the switch: while
it is off (blank = off), on every environment except local and testing, nothing can be confirmed, started or resumed,
and a running broadcast pauses at its next send. A recipient is sent to at most once; an ambiguous outcome is recorded
as `unknown` and never re-sent; `resume` touches only `pending` recipients. Broadcasts take at most
`min(delivery.broadcast_rate, global rate − 15)` sends a second (10 by default), so radar cards keep at least 15. A
window that cannot drain after 60 waits, a failed batch job or a bot-wide `401` pauses the broadcast; `status` shows the
counts and `resume` continues. Recipient rows are deleted 90 days after they were created; no text of a broadcast is
logged.

### `notices:test-moderators`

The production track runs `php artisan notices:test-moderators` before enabling the cabinet. The command takes the
positive, distinct entries of `OWNER_MODERATOR_IDS` in their configured order and first prints their count. It sends
one test message directly to each reachable HOMI chat, outside the notice ledger. The following lines identify
1-based positions and report `sent`, `no HOMI user or chat closed: the operator must press Start`, or `refused`.
An empty list prints the name of the configuration key. An empty list or a position without `sent` exits with
status 1. Ask each intended operator to confirm receipt.

To offboard an operator, remove their ID from `OWNER_MODERATOR_IDS`, then restart Horizon (`systemctl restart horizon-homi`,
staging: `horizon-homi-staging`) so its workers read the updated allow-list. The servers keep no config cache
(`docs/infrastructure/deployment.md`): do not create one. The callback checks
this list on every press, including presses from messages the operator had already received.

### Switching on the owner cabinet

1. Start with staging and the staff accounts of DEC-88. Record the environment's gates from
   [WP-89's switch-on checklist](../migration/wave-1/WP-89-bot-requests-switch-on.md#switching-the-cabinet-on-dec-81).
   Confirm PostGIS and district boundaries, public CDN access for owner photos, a configured shown-point secret and
   the approved observability settings. Set `OWNER_CABINET_ALLOWED_IDS` to the staging test accounts. On production
   leave that list empty and close the legal, privacy, support and quota gates before proceeding.
2. Configure `OWNER_MODERATOR_IDS`, have the operators press **Start**, run `notices:test-moderators` and verify
   each recipient as above.
3. Set `OWNER_CABINET_ENABLED=true` for the target environment and restart Horizon. Check that
   `GET /api/v1/reference` reports `owner_enabled: true`, that the Mini App offers the cabinet after its reference
   cache refreshes, and that `/start owner_new` offers the form to the permitted staff accounts.
4. Run the staging checklists for WP-81, WP-82, WP-83, WP-88 and WP-89. Verify hold, release, request delivery and
   answering through Telegram, and check the logs and observability tools for test data. Erase the staging accounts
   as required by DEC-88. Record the production gate and the checks in the PR and the WP-71 go record.

Turning `OWNER_CABINET_ENABLED` off and restarting Horizon refuses new drafts, phone requests, publication,
content edits and resume. Existing request delivery and answers, pause, rent and removal stay available.
With the cabinet enabled, create, phone request and publish also honor the allow-list. Resume checks only
`owner.enabled`. Set `OWNER_LISTINGS_PUBLIC=false` to remove native listings from public answers independently.

### `notices:sweep-erasing`

Every path that removes a seeker's text — the seeker's or the owner's erasure, `requests:prune-texts` (04:30, before
`owner:purge` at 04:45), `owner:purge` and the deletion of an owner listing — first turns the owner's sent
`request_new` notice into an `erasing` tombstone with its cause (`erased` or `pruned`) and `redaction_started_at`
(`OwnerNoticeRedactor`, WP-89 P17). The tombstone keeps the chat and message ids and outlives both users: its
`user_id` becomes null when a user is erased (P18). `EraseBotNotice` edits the message to «Отклик удалён по просьбе
пользователя» (`erased`) or «Имя и сообщение удалены по сроку хранения.» (`pruned`) and deletes the row once Telegram
accepts the edit or answers that the message is unchanged, missing or no longer editable; `model:prune` never deletes
a notice whose redaction has not landed (P19).

The daily sweep runs at 05:20 Tashkent on one server. It requeues every tombstone whose redaction started more than an
hour ago, and deletes the tombstones whose redaction started more than 30 days ago: one warning
`bot.notice.redaction_gave_up` with the count and the counter `notice_redaction_gave_up_total`, no ids (P20). A chat
that blocked the bot cannot be edited, so its message keeps the text; the 30 days bound how long its chat id is kept.
For operator copies, withdrawal, purge and account erasure record tombstones before commit, after locking the
listing's requests. Erasing an operator also records tombstones for moderation copies they received. The edit
removes the keyboard and writes «Объявление удалено». For a photo copy, it first tries
the cached neutral placeholder and then an upload. If Telegram accepts only the replacement caption, the tombstone
stays available to the sweep. A send that finishes after withdrawal, purge or erasure also enters the sweep.

A moderation tombstone without a message ID waits an hour for any in-flight send to record its ID. After that hour,
`EraseBotNotice` drops a tombstone that still has no ID without incrementing `notice_redaction_gave_up_total`.
A callback from the owner's delivered request copy can supply the message ID while its request still exists.

## Secret rotation

1. Write the new secret to `TELEGRAM_WEBHOOK_SECRET`, the old one to `TELEGRAM_WEBHOOK_SECRET_PREVIOUS`, the current
   UTC time (ISO 8601, e.g. `2026-12-05T10:00:00Z`) to `TELEGRAM_WEBHOOK_SECRET_ROTATED_AT`. php-fpm reads
   `backend/.env` on every request (no config cache, `deployment.md`), so the webhook takes it at once.
2. Within five minutes run `setWebhook` with the new `secret_token` (the command of step B8 in `deployment.md`).
3. Check `telegram:health` exits 0; then remove the two extra keys.

Updates in flight with the old secret are accepted for 300 s after the time in step 1; after that they get `403` and
Telegram retries them with the new one.

Rotate `TELEGRAM_BOT_TOKEN` only with the `telegram` queue drained. A job queued before WP-59 carries no bot selector,
so after a main token rotation it ends `failed` with reason `unknown_bot` (`telegram_updates_unknown_bot_total`). A
support job ends the same way after a support token rotation, so drain `telegram-support` before one.

A set `TELEGRAM_SUPPORT_BOT_TOKEN` is checked at every boot, even while the support URL and secret are blank. A
malformed token, or one with the main bot's id, stops the whole application: the main webhook, the API and every
artisan command. After changing any `TELEGRAM_SUPPORT_*` value, run `php artisan about` before reloading the workers.

## Support bot

### Setup

1. Configure `TELEGRAM_SUPPORT_BOT_TOKEN`, `TELEGRAM_SUPPORT_WEBHOOK_URL`, `TELEGRAM_SUPPORT_WEBHOOK_SECRET` and
   `TELEGRAM_SUPPORT_OPERATOR_IDS` for the environment. For a secret rotation, use
   `TELEGRAM_SUPPORT_WEBHOOK_SECRET_PREVIOUS` and `TELEGRAM_SUPPORT_WEBHOOK_SECRET_ROTATED_AT`. More than 10
   distinct operator IDs stops boot.
2. Check that `location ^~ /telegram/` on the nginx hook host sends `POST /telegram/support/webhook` to Laravel.
   Keep the request host and `X-Telegram-Bot-Api-Secret-Token` header. Register the support webhook with the
   production track's webhook setup for `message` and `my_chat_member`. Check `php artisan telegram:health --bot=support`.
3. In BotFather, turn **Allow Groups** off and keep **Group Privacy** on.
4. Have every operator open the support bot and press **Start**. Run `php artisan telegram:support status` and
   check each operator's state. Run `php artisan telegram:support status --prune` when the operator list changes.
5. Run `php artisan telegram:profile diff --bot=support` and
   `php artisan telegram:profile sync --bot=support --approved --by=<operator>`. Server sync requires
   `TELEGRAM_PROFILE_SYNC_ALLOWED`. Verify the profile and smoke-test a question and answer before publishing
   `TELEGRAM_SUPPORT_USERNAME`.

### Operations

- Reply to a relayed message with `/unblock`, or send `/unblock t_<n>` using the thread number from its header.
  The numbered command also works after relay pointers have expired.
- Pass an author's takedown to the production track with the listing number and reason. Run
  `php artisan delivery:withdraw {n} --by=<operator> --reason=<reason>`; for an owner listing (number 10000000 and up)
  `php artisan owner:withdraw {n} --by=<operator> --reason=<reason, at most 32 characters>`.
- Avoid `cache:clear` while support is running. Cache loss, including a Redis restart, can resend an answer or
  notice to the same recipient. Recorded relay rows keep operator fan-out deduplicated. Use
  `php artisan delivery:pause off --by=<operator> --reason=<reason>` to lift a pause. Check the state with `php artisan delivery:pause status`.
- The support lead checks the server log daily for `support.thread_erased`. Use its `thread_id` to find the header
  with that thread number in each operator's support-bot chat. In every operator account, delete that header and
  the copies under it. Those messages remain in Telegram after HOMI erases or prunes the thread.
  - This is best effort (R7). A header is sent only after a pause of `header_gap_minutes`. Later copies of the same
    thread can therefore arrive without a header of their own, or below another thread's header.
  - Delete only the messages that clearly belong to the erased thread.
  - Exact deletion through `deleteMessage` needs a later package, if WP-70 requires it.
- `support.staff_action` is written at info level. The Laravel daily channel keeps up to 14 daily files by default and follows
  `LOG_DAILY_DAYS`. Confirm the server's rotation and retention for any other log destination.
- Alert on increases in `support_breaker_open_total` and `support_updates_processed_total{result="failed"}`.
  Count `support.no_operator` and `support.header_refused` error records per hour in the existing Laravel error alert.

### A copy of a person's data

The privacy texts say that a person gets a copy of the data through support, put together by hand. There is no command
for it. The texts promise an answer within 10 days.

1. The request counts only from the Telegram account the data belongs to. An id, a number or a name typed into a message
   proves nothing, and nobody gets the data of another account.
2. The operator gives the developer with database access the thread number `t_<n>` from the header. The developer takes
   the account from `support_threads` (`telegram_chat_id`, `user_id`). At launch support is an ordinary Telegram account
   and the support bot is off. `php artisan user:find` gives the internal id for an owner listing, a contact request or
   a Telegram id, but does not show who is writing. There is no checked way from that chat to the account, because HOMI
   stores no username: answer within the 10 days, send no data and ask the lead.
3. The developer reads, and changes nothing, the person's rows in the tables of `backend/config/erasure.php`, `users`
   and `support_threads` included, and writes them to one file with the times.
4. Leave out what is not the person's or would open an account: token hashes and other keyed hashes, the other side's
   name, texts and number in a contact request, and who blocked or marked the person (`owner_seeker_blocks`, the marks of
   owners).
5. The file goes only to the chat the request came from. A reply through the support bot also copies it to every other
   operator: each deletes that copy at once.
6. Delete the file from the server and from the computer it was made on once it is sent. It never goes into an issue, a
   commit or a log.

## Tests

The kit is `backend/tests/Support/Telegram/`: `UpdateFactory` (synthetic updates posted with the test secret to
`hook.homi.test`) and `FakeBotApi` (`FakeBotApi::install()` answers the Bot API through `Http::fake()`, records
`[method, params]` without the address, validates texts, captions, HTML, keyboards and media groups and answers a
violation with `400 Bad Request: FakeBotApi refused <reasons>`; programmable answers `ok`, `tooManyRequests`, `blocked`,
`notModified`, `unauthorized`, `serverError`, `connectionFailure`, `error`, `file`). `tests/TestCase.php` calls
`Http::preventStrayRequests()`, so no test reaches Telegram. No real token or secret is used anywhere.

The bot's conversations are tested with the runner `backend/tests/Support/Bot/Conversation.php` (`conversation(user,
locale)` in `tests/Pest.php`): inputs (`send`, `press`, `pressOn`, `pressData`, `sendContact`, `sendForwardedContact`,
`sendVoice`, `sendPhoto`, `chatMember`, `wait`, `as`) post updates through the webhook on the `sync` queue, and
expectations (`expectNew`, `expectEdit`, `expectToast`, `expectAlert`, `expectSilent`, `expectSticker`,
`expectReaction`, `expectKeyboardRemoved`, `expectNothing`) consume the captured calls in order. After every input it
asserts that the validators refused nothing, that a pressed button was answered exactly once and that an edit targets a
message of the conversation. Transcripts in `backend/tests/Fixtures/Bot/transcripts/*.json` run through it
(`TranscriptTest`); their handlers are toys registered only in tests.

## Production track

What the production track does to switch the webhook on (WP-50, "What the production track does"). Staging first;
the first developer approves each step on a server.

| # | When | Action on the server | Check |
| - | ---- | -------------------- | ----- |
| 1 | Before the deploy | Approve the two migrations (`homi-deploy production --migrate`): `add_type_and_chat_to_telegram_updates_table` and `change_payload_to_text_on_telegram_updates_table`. `telegram_updates` must be empty (`select count(*)` returns 0); the second migration throws on a non-empty table | the deploy log |
| 2 | Before the deploy | Put into `backend/.env` of staging and of production, from the password manager: `TELEGRAM_BOT_TOKEN` and `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_URL` (`https://hook.staging.homi.uz/telegram/webhook`, `https://hook.homi.uz/telegram/webhook`), `TELEGRAM_WEBHOOK_SECRET` (32 to 256 characters of `A-Z a-z 0-9 _ -`), `TELEGRAM_UPDATES_ENCRYPTION_KEY` (`php artisan key:generate --show`, never `APP_KEY`), `PHONE_HMAC_PEPPER` (at least 32 random bytes). Values differ between the two environments. Then `systemctl restart horizon-homi-staging` and `horizon-homi`. Without the key or the pepper every stored update type answers 5xx | `grep -o '^[A-Z_]*=' backend/.env` lists the six names |
| 3 | Once | Confirm `infra/staging/nginx/hook.staging.homi.conf` and `infra/production/nginx/hook.homi.conf` are live as committed: only `location ^~ /telegram/` and `= /up` reach PHP, `client_max_body_size 1m`, the request `Host` is passed unchanged, and no rule strips `X-Telegram-Bot-Api-Secret-Token` | `curl -X POST https://hook.<env>/telegram/webhook` answers `403`; the same path on `api.<env>` answers `404` |
| 4 | Once | Enable the scheduler's timer of the environment, `homi-staging-schedule.timer` or `homi-schedule.timer`, as step B7 of "First deploy of Wave 1" in `deployment.md` describes. There is no cron entry | `systemctl is-active <timer>` answers `active`; `php artisan schedule:list` shows the prune (03:30), `telegram:close-abandoned` and `telegram:health` (every five minutes) |
| 5 | After the deploy, staging first | `setWebhook` for the environment's bot with the command of step B8 of "First deploy of Wave 1" in `deployment.md` (the token and the secret are read from the env file into curl's standard input and never echoed): `url` = `TELEGRAM_WEBHOOK_URL`, `secret_token` = `TELEGRAM_WEBHOOK_SECRET`, `allowed_updates` = `["message","callback_query","my_chat_member"]`, `max_connections` = 40. `telegram:webhook` refuses the server environments on purpose | `php artisan telegram:health` exits 0 |
| 6 | Once | Alerting is in place: `homi-metrics` reads `GET /api/internal/metrics`, and `infra/production/monitoring/app-host/homi.yml` holds the rules `HomiTelegramHealthStale`, `HomiWebhookPending`, `HomiWebhookError` and `HomiWebhookMisconfigured` | a deliberately wrong `TELEGRAM_WEBHOOK_URL` on staging makes `telegram:health` exit 1 |
| 7 | When the webhook secret is rotated | "Secret rotation" above | `telegram:health` exits 0 |

After step 5 the bot accepts updates and answers nothing until WP-52 is deployed: a message sent to the bot produces
one row that reaches `done` within seconds, with a redacted payload, and no reply. The Mini App is opened from the
bot's profile, which does not need the webhook.
