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

- **The job** `ProcessTelegramUpdateJob(botId, updateId)` on the `telegram` queue: unlimited releases within ten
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
  ids inside a stored update (`reply_to_message.from`, `contact.user_id`) go with the prune.
- **Queries** of the ledger and the job run through `PersonalWrites::run()`: a failed query is reported without its
  bindings (they hold Telegram ids).

## Stored data

- **Before the insert** (`UpdateRedactor::beforeStore()`): every user or chat object, at any depth, keeps only `id`,
  `type`, `is_bot`, `language_code`, `is_premium` and `has_username`; forward fields become `is_forwarded: true`; a
  contact becomes `{user_id, phone_hmac}` (HMAC-SHA-256 of the normalised number with `PHONE_HMAC_PEPPER`); a last pass
  drops every name-like key left (`first_name`, `last_name`, `username`, `title`, `vcard`, `phone_number`, …).
- **Encryption.** The payload is encrypted with its own key, `TELEGRAM_UPDATES_ENCRYPTION_KEY` (`aes-256-cbc`), which
  may not equal `APP_KEY`. Rotating it makes the stored rows unreadable: unprocessed ones end `failed`. Rotate when
  the `telegram` queue is empty.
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

The metrics driver has no env key: `redis` everywhere except `APP_ENV=testing` (`array`).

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

`BotMetrics` (`App\Services\Telegram\Metrics`): one Redis hash per metric on the default connection, key
`<redis prefix>ops:metrics:<metric>`, field = the sorted `label=value` pairs joined by commas (`_` without labels).
Label names are limited to `method`, `result`, `status`, `type`; a value is at most 64 characters of
`A-Z a-z 0-9 _ . -` with no run of four digits, so a chat id, a user id or a phone can never become a label (the
code throws). A Redis error loses the metric and logs `telegram.metrics.unavailable` with the exception class.

| Metric | Kind | Set by |
| ------ | ---- | ------ |
| `webhook_requests_total{status}` | counter | `RecordWebhookMetrics` |
| `telegram_updates_processed_total{type,result}` | counter | the ledger (`duplicate`, `ignored` for a type outside the list), the job (`done`; `ignored` while the null processor of WP-50 is bound; `failed`), `telegram:close-abandoned` (`failed`). `type` is a Bot API update type, else `other` |
| `telegram_send_total{method,result}` | counter | `TelegramClient`, once per call that was sent |
| `telegram_webhook_pending_updates`, `telegram_webhook_last_error_age_seconds` (`-1` without an error), `telegram_webhook_url_ok`, `telegram_webhook_allowed_updates_ok`, `telegram_updates_stuck`, `telegram_health_last_run_timestamp` | gauges | `telegram:health` |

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

## Secret rotation

1. Write the new secret to `TELEGRAM_WEBHOOK_SECRET`, the old one to `TELEGRAM_WEBHOOK_SECRET_PREVIOUS`, the current
   UTC time (ISO 8601, e.g. `2026-12-05T10:00:00Z`) to `TELEGRAM_WEBHOOK_SECRET_ROTATED_AT`. php-fpm reads
   `backend/.env` on every request (no config cache, `deployment.md`), so the webhook takes it at once.
2. Within five minutes run `setWebhook` with the new `secret_token` (server-side script of the production track).
3. Check `telegram:health` exits 0; then remove the two extra keys.

Updates in flight with the old secret are accepted for 300 s after the time in step 1; after that they get `403` and
Telegram retries them with the new one.

## Tests

The kit is `backend/tests/Support/Telegram/`: `UpdateFactory` (synthetic updates posted with the test secret to
`hook.homi.test`) and `FakeBotApi` (`FakeBotApi::install()` answers the Bot API through `Http::fake()`, records
`[method, params]` without the address, validates texts, captions, HTML, keyboards and media groups and answers a
violation with `400 Bad Request: FakeBotApi refused <reasons>`; programmable answers `ok`, `tooManyRequests`, `blocked`,
`notModified`, `unauthorized`, `serverError`, `connectionFailure`, `error`, `file`). `tests/TestCase.php` calls
`Http::preventStrayRequests()`, so no test reaches Telegram. No real token or secret is used anywhere.

## Production track

What the production track does to switch the webhook on (WP-50, "What the production track does"). Staging first;
the first developer approves each step on a server.

| # | When | Action on the server | Check |
| - | ---- | -------------------- | ----- |
| 1 | Before the deploy | Approve the two migrations (`homi-deploy production --migrate`): `add_type_and_chat_to_telegram_updates_table` and `change_payload_to_text_on_telegram_updates_table`. `telegram_updates` must be empty (`select count(*)` returns 0); the second migration throws on a non-empty table | the deploy log |
| 2 | Before the deploy | Put into `backend/.env` of staging and of production, from the password manager: `TELEGRAM_BOT_TOKEN` and `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_URL` (`https://hook.staging.homi.uz/telegram/webhook`, `https://hook.homi.uz/telegram/webhook`), `TELEGRAM_WEBHOOK_SECRET` (32 to 256 characters of `A-Z a-z 0-9 _ -`), `TELEGRAM_UPDATES_ENCRYPTION_KEY` (`php artisan key:generate --show`, never `APP_KEY`), `PHONE_HMAC_PEPPER` (at least 32 random bytes). Values differ between the two environments. Then `systemctl restart horizon-homi-staging` and `horizon-homi`. Without the key or the pepper every stored update type answers 5xx | `grep -o '^[A-Z_]*=' backend/.env` lists the six names |
| 3 | Once | Confirm `infra/staging/nginx/hook.staging.homi.conf` and `infra/production/nginx/hook.homi.conf` are live as committed: only `location ^~ /telegram/` and `= /up` reach PHP, `client_max_body_size 1m`, the request `Host` is passed unchanged, and no rule strips `X-Telegram-Bot-Api-Secret-Token` | `curl -X POST https://hook.<env>/telegram/webhook` answers `403`; the same path on `api.<env>` answers `404` |
| 4 | Once | The cron entry for `www-data` in both checkouts: `* * * * * php artisan schedule:run`. Skip if WP-40's request already added it | `php artisan schedule:list` shows the prune (03:30), `telegram:close-abandoned` and `telegram:health` (every five minutes) |
| 5 | After the deploy, staging first | `setWebhook` for the environment's bot with the server-side script that track owns (`infra/server/**`; the token is read from the env file and never echoed): `url` = `TELEGRAM_WEBHOOK_URL`, `secret_token` = `TELEGRAM_WEBHOOK_SECRET`, `allowed_updates` = `["message","callback_query","my_chat_member"]`, `max_connections` = 40. `telegram:webhook` refuses the server environments on purpose | `php artisan telegram:health` exits 0 |
| 6 | Once | Alerting. Nothing new is required: the `ERROR` record `telegram.health.failed` raises the existing `HomiLaravelErrors` alert. Recommended in `homi-metrics`: read `<redis prefix>ops:metrics:telegram_health_last_run_timestamp` (field `_`; alert when older than 15 minutes) and `…:telegram_webhook_pending_updates` (alert at 100 or more) | a deliberately wrong `TELEGRAM_WEBHOOK_URL` on staging makes `telegram:health` exit 1 |
| 7 | When the webhook secret is rotated | "Secret rotation" above | `telegram:health` exits 0 |

After step 5 the bot accepts updates and answers nothing until WP-52 is deployed: a message sent to the bot produces
one row that reaches `done` within seconds, with a redacted payload, and no reply. The Mini App is opened from the
bot's profile, which does not need the webhook.
