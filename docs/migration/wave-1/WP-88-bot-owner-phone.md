# WP-88 — Bot: the owner's phone and the way back to the draft

| Field | Value |
| ----- | ----- |
| Stage | D |
| Status | WAITING (built; production track: the "Needs" row) |
| Depends on | WP-56, WP-84 |
| Size | about 1 300 changed lines with tests, M |
| Behaviour reference | `04` BOT-086, §3.18, Q-BOT-047, Q-BOT-049; `05` TMA-034, TMA-046; `03` SCR-053, SCR-054, LB-APP-060, LB-APP-065; `02` BR-API-170 … BR-API-172; `16` SEC-036, SEC-REQ-051 |
| Needs from the production track | `PHONE_HMAC_PEPPER` (WP-50) and `AUTHOR_KEY_SECRET` (WP-42) set. Before the checks inside Telegram: (1) the Main Mini App address of the staging bot in @BotFather (`https://app.staging.homi.uz/`), the setting WP-58 lists, done now because the `startapp` buttons of this package (`o_<id>`) and of WP-89 (`c_<number>`) need it; (2) `OWNER_CABINET_ALLOWED_IDS` on staging set to the test accounts' Telegram ids (WP-80, WP-84); (3) `OWNER_CABINET_ENABLED=true` on staging, as WP-89's switch-on procedure does it on staging (DEC-81), only once gate 5 of `25` §5 holds there (no number in the observability tools); never on production here |

## Goal

An owner can share a contact from the Mini App with «Поделиться номером» (`requestContact`, Telegram 6.9 and later)
or in chat on an older client. The webhook handles the contact once while the listing's phone window is open (DEC-72).
The Mini App shows the confirmation or refusal within seconds. The update ledger keeps the keyed hash and the
cabinet outcome. The chat gives the owner a button back to the same listing. `/start owner_new` opens the owner form.

## Scope

In:

- The seam in WP-50's ledger: `ContactInterceptor`, called inside the insert of a new private contact update, before
  the number leaves memory; its implementation passes the contact to WP-84's phone window and writes the result as a
  marker without digits into the stored update.
- The branch of WP-56's `ContactMessage` for that marker: the chat reply of the cabinet, and no `/owner` record.
- The replies: number set, another person's contact (`not_own`), not `+998` (`not_uz`), refused at confirmation
  (`denied`, `limit`), each with the button back to the draft (fix of LB-APP-060).
- The bot side of the leak protections that ship with the first stored number (WP-84): the webhook request, the
  Bot API calls and the interceptor's failures never reach Telescope, the log or an exception with a digit of the
  number ("Observability").
- The share button in the chat for clients below 6.9: the `/start owner_phone` payload, its prompt with the reply
  keyboard, its conversation and its cancel.
- `/start owner_new` with a Mini App button to the owner form (TMA-046).
- `MiniAppUrl::ownerNew()` and `MiniAppUrl::startApp()`; the payload kinds `OwnerNew` and `OwnerPhone`.
- Conversation tests, transcripts, and the checks inside Telegram.

Out:

- The phone window itself, the checks behind `denied` and `limit` (and the realtor check at publish), the storage of
  the number and its two read paths — WP-84 ("The phone window and the number", "Publish and checks").
- The Mini App's phone step: `tg.requestContact()`, `POST /owner/listings/{id}/phone-request`, the poll of `GET
  /owner/listings/{id}`, the rejection screen and the «Открыть бот» link of an old client — WP-81 (it offers
  no waitlist, DEC-82).
- `/owner` itself (BOT-075 … BOT-079) — WP-56, unchanged outside an open window (DEV-011).
- Requests, answers and the operators' notice — WP-89. The realtor waitlist message (BOT-091) — a later broadcast
  of WP-57's tool.

## Decisions that bind this package

- DEC-72: the owner's number is stored in plain text with the owner listing (WP-84). Here it exists only in the memory
  of the webhook request that carried the contact; the ledger, the job payload, the logs and the chat reply never
  hold a digit of it (SEC-REQ-051).
- DEV-011 (`09` §4.2), WP-56: `/owner` keeps a keyed hash only. Outside an open phone window a contact goes to
  `/owner` exactly as today; inside one it is the cabinet's and creates no `owner_verifications` row.
- DEC-77: the checks are HOMI's own (WP-84). At confirmation a number is refused only by the operators' deny list
  (`denied`) or the per-phone limit (`limit`); the automatic realtor check does not refuse a number, it holds the
  listing at publish for the operators (`hold_reason: check_agent`, WP-84). The chat says only that the number was not
  accepted and leaves the reason to the Mini App's rejection screen (DEV-056).
- DEC-74, DEV-056: `not_own` and `not_uz` travel in `phone_error`, apart from `reject_reason` (WP-80, WP-84); the chat
  reply follows that split.
- DEC-81: while `owner.enabled` is false no new phone window opens (`POST …/phone-request` answers `403
  owner_disabled`, WP-80); a window opened before still accepts its contact; `/start owner_new` and `/start
  owner_phone` give the ordinary welcome only.
- DEC-46, `04` BOT-086 `UNVERIFIED`: legacy's chat reply, its old-client path and its relation to `/owner` were never
  observed (Q-BOT-047). Every chat text here is HOMI's, written in the brand layer for the product owner to approve;
  the checklist claims no parity for it.
- DEC-40: the texts name HOMI through the brand layer (`:brand`, `:bot`).
- DEC-88: DEC-81's switch goes on on staging, for staff accounts only (`OWNER_CABINET_ALLOWED_IDS`, item 30) with
  their written consent and after the leak protections, for the checks inside Telegram before the legal gate closes;
  on production only after the gates of `25` §5.
- *Integrator defaults, listed for the reviewer:* item 6 (the phone window: `POST
  /owner/listings/{id}/phone-request` opens ten minutes in which an own `+998` contact shared with HOMI's bot becomes
  the draft's number; outside a window a contact goes to `/owner`), item 26 (the realtor check holds at publish
  instead of refusing a number), item 28 (the leak protections ship with the code that first stores the number; this
  package's part is "Observability"), item 30 (the allow-list `OWNER_CABINET_ALLOWED_IDS`) and item 32
  (`reject_reason` `denied` or `limit`). Defaults of this
  specification, in the same list:
  a cabinet contact does not also verify the user for `/owner`; an old client reaches the share button through the
  payload `owner_phone`; the chat names no rejection reason; a contact sent while the cabinet prompt is open but the
  window has closed is refused, not taken by `/owner`; the button back to the draft is a `startapp` link, not a
  `web_app` button; Telescope records neither the webhook request nor the Bot API calls ("Observability").

### Decided by the lead before the build (2026-12-12, after WP-56)

WP-56 (#209) was merged after this specification was written, and its review round changed the contact path. These
decisions reconcile the two. They win over older lines of this specification.

- **M1. The stored contact is `{is_own, phone_hmac}`** (WP-56 S10). It is never `{user_id, phone_hmac}`: no third
  party's Telegram id is stored.
  - The cabinet marker is added beside these keys: `message.contact = {"is_own": true, "phone_hmac": "…", "cabinet":
    {…}}`.
  - The interceptor still receives `contact.user_id` from the update in memory, before redaction.
  - The JSON sample and step 2 of "The seam in the ledger" use this shape.
- **M2. Without a marker, WP-56 as built decides, not "WP-56 as specified".**
  - An own contact is verified only while the `Owner` conversation awaits one (`ContactMessage::verifyIn()`, S6).
  - Outside that conversation, an own contact opens `/owner` (the intro) and stores nothing.
  - Another person's contact gets `owner.not_own_contact`.
  - A contact that is forwarded or sent `via_bot` is refused (S17).
- **M3. The marker wins on every route a contact can take.** A contact reaches `ContactMessage::handle()` from
  `message(Contact)`, reaches `verifyIn()` through the `Owner` awaited input, or reaches
  `OwnerPhoneCancelInput` through the `OwnerPhone` awaited input. All three consult `contact.cabinet` first
  through `ContactMessage::cabinetReply()`:
  - with a marker → `CabinetContactReply`, with no `owner_verifications` write;
  - the `Owner` or `OwnerPhone` conversation ends.

  Tests cover all three routes, including an open `Owner` conversation and an open window together.
- **M4. `Отмена`.**
  - While `OwnerPhone` awaits input, its own cancel handler answers, because an awaited input wins (WP-51).
  - With no conversation, WP-56's R1 rule answers: TXT-BOT-077 with `remove_keyboard`. This is accepted, though its
    text names `/owner`, not the listing.
- **M5. No new user from a stray press** (WP-56 S13). The `startapp` button back to the draft is a URL button, so no
  callback is involved. `/start owner_phone` and `/start owner_new` are commands and may create a user, as `/start`
  does.
- **M6. The block is not bypassed.** `owner_phone` and `owner_new` are not `blockFree`: a blocked user gets nothing,
  and only `/privacy` and `pv` pass a block (WP-56 S2).
- **M7. No trace of the number.** Extend WP-56's no-trace pattern (`tests/Support/NoTrace.php`,
  `OwnerContactNoTraceTest`) to a cabinet contact.
  - The number, in every form, may appear only in the owner listing's phone column (WP-84, DEC-72).
  - It must not appear in the ledger (snapshot before and after processing, including a failed update), in the logs,
    caches, queue payloads, `failed_jobs`, Telescope entries or any other table.
  - The contact's names and the third party's Telegram id must not appear anywhere either.

### Decided by the lead after the build (2026-12-12)

- **F1. Open windows include published listings.** Look up the sender, apply F3 and check for an unexpired,
  unlocked, non-rejected window before deriving the author key or taking its advisory lock. The row lookup
  rechecks eligibility under lock. The prompt uses the same `hasOpenWindow()` predicate.
  Tests `CabinetContactEdgeTest` (blank secret and ineligible windows) and `OwnerPhoneStartTest` (draft and published windows).
- **F2. Published replacements can be refused.** `acceptWithOutcome()` returns the listing and optional refusal.
  `accept()` still returns the listing. The marker reports `phone_error` first, then a refusal or rejected status,
  then `set`. A refused replacement keeps the published number. Test `CabinetContactEdgeTest`
  (published replacement refusal for `denied` and `limit`).
- **F3. Strict access applies to the contact.** A sender refused by the `access` gate gets no phone write, no
  error and no marker. `PhoneWindow::take()` asks `AccessGate::peek()`, which admits no seat and writes no cache entry
  at the webhook. The router is unchanged: a blocked sender gets no reply (WP-51's guard), and another refused sender
  gets WP-56's ordinary contact reply, never a cabinet reply. Test: `CabinetContactEdgeTest` (blocked and invite-only
  senders with an open window).
- **F4. The cabinet prompt consumes non-contact messages.** Text, including cancel and typed numbers, voice and
  photos cancel with keyboard removal. The query handlers never see them. Commands run as usual and keep the prompt
  open. Cabinet-marked contacts still bypass unrelated awaited input. Tests `OwnerPhoneStartTest` (cancellation
  and commands) and `CabinetContactEdgeTest` (unrelated awaited input).
- **F5. The start payloads use the cabinet allow-list.** With the switch off or the sender outside the allow-list,
  both payloads give the ordinary welcome alone. Test `OwnerPhoneStartTest` (disabled and excluded senders).
- **F6. Filter SQL that binds a phone author key.** Telescope drops statements naming `author_key`,
  `owner_phone_denials` or `pg_advisory_xact_lock`. Existing provider filters cover the webhook and configured Bot
  API host. Tests `BotTelescopeTest` (author-key SQL) and `CabinetContactNoTraceTest` (watcher entries).
- **F7. Exercise the full trace path.** Inspect the ledger before and after the job, stored Telescope entries,
  logs, caches, disks, queue payloads and `failed_jobs` across every result and failure path. A positive watcher
  check proves the webhook request reached the filter. Phone author keys may live in `owner_listings.phone_author_key`
  and `listing_refs.author_key`. The contact hash may live in the encrypted ledger payload.
  Tests `CabinetContactNoTraceTest` (ten webhook outcomes) and `CabinetContactLedgerTest` (mapped SQL failure).
- **F8. Count cabinet outcomes where they occur.** The ledger counts returned results. The awaited input counts
  `no_window` when it gives the closed-window reply to a contact. Tests `CabinetContactLedgerTest` (deduplicated
  result), `CabinetContactNoTraceTest` (each result), `CabinetContactEdgeTest` (ordinary contacts) and
  `OwnerPhoneStartTest` (closed-window contact and start).
- **F9. Match replies to the keyboard on screen.** `set` and `rejected` carry the listing button in their text
  message when no owner conversation was open. With an owner conversation, the first message removes the keyboard
  and the second has the button. Closed-window replies keep their layout. Tests `CabinetContactReplyTest`
  (both layouts and a retried second send) and `OwnerPhoneStartTest` (closed window).
- **F10. WP-84 normalises the cabinet number.** Use `OwnerPhone::fromContact()`. When it cannot parse the value,
  wrap the ledger's normalised form for the `not_uz` check. The ledger still hashes with `PhoneHmac`.
  Tests `CabinetContactLedgerTest` (local number and independent hash) and `CabinetContactEdgeTest` (malformed number).
- **F11. Document the three contact routes and the actual Telescope filters.** `CabinetContactReplyTest` covers
  dispatch through `handle()`, `verifyIn()` and the cabinet's awaited input. `CabinetContactNoTraceTest` covers
  the provider's filtering of real entries.
- **F12. Hand off the secret, gauge and staging sample.** The production track sets `AUTHOR_KEY_SECRET` wherever
  the cabinet runs, interprets latency as the latest sample, and samples Telescope and logs for author-key prefixes
  before enabling the cabinet on staging. `CabinetContactLedgerTest` checks a blank secret in an open window and
  the last-value gauge. The production sample is part of the acceptance checklist.

## Design

The specification of the named package is authoritative for names. If it differs, use its name and do not create a
second service.

### What comes from where

| Need | Package | Call expected |
| ---- | ------- | ------------- |
| Accepting a contact for a listing | WP-84, "The phone window and the number" | the acceptor finds the sender's newest eligible open window, sets the number or `phone_error`, and reports the listing and any refusal |
| Ledger, redaction, hash | WP-50 | `UpdateLedger::accept()`, `UpdateRedactor::beforeStore()`, `PhoneHmac::of()` (the normalisation: digits only, leading `+`) |
| The contact handler, `/owner` | WP-56 | `ContactMessage`, `OwnerCommand`, the conversation kind `Owner` |
| `/start` payloads, Mini App addresses | WP-52 | `StartPayloadParser`, `StartPayloadKind`, `StartCommand`, `MiniAppUrl` |
| Replies, keyboards, conversations | WP-51 | `ReplyKeyboard::requestContact()`, `ReplyKeyboard::remove()`, `InlineKeyboard`, `ConversationStore`, `ConversationKind` |
| Brand values | WP-51 | `brand.bot_username`, `:brand`, `:bot` |
| The switch | WP-80 | `config('owner.enabled')` |

### The flow end to end

```text
Mini App (WP-81)                     API (WP-84)                       Bot (this package)
phone step ──POST …/phone-request──▶ window open for 10 min
tg.requestContact() (6.9+) ──────── Telegram sends the contact as a message into the bot chat ──▶ webhook
                                     acceptor: number set / phone_error / rejected ◀── interceptor (in the insert)
poll GET /owner/listings/{id} ◀──── phone_set, phone_display, phone_error, reject_reason
                                                                       job → ContactMessage → reply in the chat
older client: «Открыть бот» ─────── t.me/<bot>?start=owner_phone ───▶ prompt with the share keyboard → as above
```

The stored update of the contact, as the job reads it (encrypted at rest, WP-50):

```json
{"update_id": 9001, "message": {"message_id": 77, "chat": {"id": 5001, "type": "private"},
 "from": {"id": 5001, "is_bot": false, "language_code": "ru", "has_username": false},
 "contact": {"is_own": true, "phone_hmac": "3f9c…", "cabinet": {"listing_id": "01JF0000000000000000000003",
             "result": "set", "reason": null}}}}
```

### The seam in the ledger

Contract `App\Telegram\Updates\Contracts\ContactInterceptor`:

```php
public function intercept(int $senderId, ?int $contactUserId, string $raw): ?CabinetContactResult;
```

`App\Telegram\Updates\CabinetContactResult` (readonly): `listingId` (the owner listing's ULID), `result` (`set`,
`not_own`, `not_uz`, `rejected`), `reason` (`denied` or `limit` with `rejected`, else `null`). It holds no
number.

`UpdateLedger::accept()` (WP-50, "Request path" and "Redaction and encryption") gains one branch for an update whose
`message.chat.type` is `private` and which carries `message.contact`:

1. The webhook keeps the shared number in memory for the interceptor.
2. `UpdateRedactor::beforeStore()` builds `message.contact` as `{"is_own": true, "phone_hmac": "…"}` (M1).
   `PhoneHmac` normalises the number for the ledger hash. The raw number, names and `vcard` are dropped.
3. One transaction: `insertOrIgnore` of the row. Only when the row was inserted (not a duplicate delivery),
   `ContactInterceptor::intercept(from.id, contact.user_id, $raw)`; a result is written into the stored payload as
   `message.contact.cabinet = {"listing_id": "<ULID>", "result": "set", "reason": null}` and encrypted with it.
   Commit; the job is dispatched after commit, as before.
4. An exception of the interceptor propagates: the transaction rolls
   back, the webhook answers `5xx` and Telegram delivers the update again (WP-50: the only non-2xx answer to an
   authentic request). Neither the interceptor nor WP-84's acceptor puts the number into an exception message, a
   log context or a job; a database failure inside the insert is reported by WP-84's exception reporter (the SQL
   with placeholders and the error code, never the message with its bindings), so the number reaches neither the
   Laravel log, nor `failed_jobs`, nor Telescope's exception entries.

So a contact is applied to a listing at most once (a duplicate delivery is ignored before the interceptor runs), and
the stored update still holds only the HMAC: WP-50's tests 1 and 2 (`UpdateLedgerPrivacyTest`) pass unchanged, and
`afterProcessing()` removes the whole `contact` object, the marker with it, once the update is processed.

`App\Telegram\Owner\CabinetContactInterceptor implements ContactInterceptor` (bound in `TelegramServiceProvider`)
calls WP-84's acceptor. Its marker uses `phone_error` when present and `rejected` with the reason for a refusal
or rejected status. Other outcomes are `set`. With no listing the marker is absent, so the
router applies F3 and the ordinary contact routes. A contact sent in a group never reaches the interceptor or a handler
(WP-51, WP-52).

### The branch in `ContactMessage` (WP-56)

| Stored update | Conversation | Handler |
| ------------- | ------------ | ------- |
| `contact.cabinet` present | any | `App\Telegram\Handlers\Owner\CabinetContactReply`; no `owner_verifications` write; an open `OwnerPhone` or `Owner` conversation ends and its reply keyboard is removed for a final result |
| no marker | `OwnerPhone` open | `CabinetContactReply::windowClosed()`: the "window closed" reply; nothing is stored, so a contact meant for the cabinet never becomes an `/owner` verification |
| no marker | none or `Owner` | WP-56 as built (M2): an own contact opens `/owner` or verifies in its awaited input; another's gets `owner.not_own_contact` |

### Replies

All texts are new catalogue keys of HOMI (not observed in legacy, BOT-086 `UNVERIFIED`), in `lang/{ru,uz,en}/bot.php`,
marked in `tests/Fixtures/Bot/translation-status.json` "HOMI text, pending the product owner's approval". Russian
drafts:

| Result | Key and text | Keyboard |
| ------ | ------------ | -------- |
| `set` | `owner_phone.set` «✅ Номер подтверждён. Вернитесь к объявлению — осталось выбрать, как с вами связываться.» | One `url` button `owner_phone.back` «↩️ Вернуться к объявлению» → `MiniAppUrl::startApp('o_<listing ULID>')`. When a reply keyboard was open, send `remove_keyboard` with the result and the button separately. |
| `not_own` | `owner_phone.not_own` «Это чужой контакт. Поделитесь своим номером — кнопкой внизу.» | the reply keyboard `📱 Поделиться номером` (BTN-073) / `Отмена` (BTN-074); the conversation `OwnerPhone` opens |
| `not_uz` | `owner_phone.not_uz` «Нужен номер Узбекистана, с +998. Поделитесь им — кнопкой внизу.» | as `not_own` |
| `rejected` | `owner_phone.rejected` «Не получилось подтвердить этот номер. Что дальше — в объявлении.» | Same markup as `set` |
| window closed | `owner_phone.no_window` «Время подтверждения вышло. Откройте объявление и нажмите «Поделиться номером» ещё раз.» | `remove_keyboard`, then a `web_app` button `📱 Открыть приложение` (BTN-005) → `MiniAppUrl::home()` |

- No reply holds a digit of the number, its display form or a part of it; the owner sees his number in the Mini App
  (`phone_display` of WP-80).
- The Mini App learns the result from its poll of `GET /owner/listings/{id}` (BR-API-170) within seconds; the chat
  reply is extra («Загляните в чат с ботом — там может быть ответ», the Mini App's own text).
- A rejected owner finds the reason and the support button on the rejection screen (DEV-056, WP-81); the chat does
  not label the person (SEC-REQ-045).

### Clients below 6.9 (LB-APP-060)

A client below 6.9 has no `requestContact` (TMA-034); the Mini App's phone step then opens the phone window and sends
the owner to the bot (WP-81). The bot side:

- The link is `https://t.me/<brand.bot_username>?start=owner_phone` (WP-81 builds it with
  `botStartUrl("owner_phone")` of `frontend/app/lib/deeplinks/build.ts`).
- `StartPayloadParser` (WP-52, "Payloads and attribution") recognises `owner_phone` as kind `OwnerPhone`. After the
  ordinary welcome, `OwnerPhoneStart` sends a third message:
  - an eligible open window of the sender (F1) → `owner_phone.prompt` «Чтобы подтвердить номер для объявления, нажмите «📱 Поделиться
    номером» внизу.» with the reply keyboard `📱 Поделиться номером` / `Отмена`, and the conversation
    `ConversationKind::OwnerPhone` with `awaiting = contact` (a new case of WP-51's enum);
  - no open window → `owner_phone.no_window` with its button.
- `OwnerPhoneCancelInput` answers every non-contact message with `owner_phone.cancelled` «Хорошо, номер не
  подтверждаем. Вернуться к объявлению можно в приложении.» and `remove_keyboard`, then ends the conversation (F4).
  Commands run through their usual handlers.
- The shared contact then goes through the seam as any other; the window of ten minutes (item 6) is the deadline.
- The reply keyboard is the second reply keyboard of the bot after `/owner` (BR-BOT-005 named one); it is removed on
  every end of the conversation.

### `/start owner_new` (TMA-046)

- `StartPayloadParser` recognises `owner_new` and `owner-new` (the two forms of TMA-046) as kind `OwnerNew`; both new
  kinds are storable in `user_attributions` with `kind` `owner_new` or `owner_phone` and the raw payload, nothing
  else.
- After the ordinary welcome, `OwnerNewStart` sends `owner_new.body` «Сдать квартиру можно в приложении: заполните
  объявление — его увидят те, кто ищет.» with one `web_app` button `owner_new.button` «🏠 Сдать квартиру» →
  `MiniAppUrl::ownerNew()`. The Mini App opens the owner form on the caller's untouched draft or a new one (DEV-054,
  WP-81).
- The same link reaches the bot from outside: the survey's landlord block shares `https://t.me/<bot>?start=owner_new`
  with a tenant's message to the landlord (DEC-91, WP-82), so a landlord who has never used HOMI starts here; the
  ordinary welcome comes first, as for any new user (*added by the intake of `index-YX9bFVws.js`*).
- A disabled cabinet or a sender excluded from its allow-list gets the ordinary welcome for either owner payload (F5).
  Which links of the operator carry this payload is
  open (Q-BOT-049); HOMI's own links are the survey's landlord block (DEC-91), shown only while the cabinet is on
  (DEC-89), and the second link of HOMI's owners' page on the landing, served only then too (DEC-121, WP-61; *added
  by the landing intake of 2026-12-03*), so nothing in Wave 1 depends on the operator's links.

### Mini App addresses (WP-52, "Mini App addresses")

- `MiniAppUrl::ownerNew(): ?string` — the Mini App address with `owner=new`, appended with `?` or `&` as `listing()`
  does; the Mini App reads that page query (TMA-046; WP-81). Its one caller is the reply to `/start owner_new`, so
  WP-93 adds `from=greeting` here, which the Mini App counts as `owner_entry {src: greeting}` (*added by the intake of
  `index-iUBzVnPW.js`*; row 77). The Mini App also counts `from=news`, which no link of the bot carries (WP-94, Q-API-096).
- `MiniAppUrl::startApp(string $param): ?string` — `https://t.me/<brand.bot_username>?startapp=<param>`; `$param`
  must match `[A-Za-z0-9_-]{1,64}`, else `null`; `null` when the username is empty. A `web_app` button opens an
  address and carries no start parameter, while `o_<id>` (WP-81) and `c_<number>` (WP-83) are start parameters the
  Mini App reads from its launch data; a `startapp` link opens the bot's Main Mini App, whose address WP-58 sets in
  @BotFather, with that parameter (verify against the Bot API documentation). Sent as a `url` button; the host
  `t.me` is on the address allow-list (SEC-REQ-019). WP-89 uses it for `c_<number>`.

### Observability (the bot side of the leak protections)

WP-84 ships the masking cast, exception reporter and Telescope filters for the stored number. WP-88 extends
`app/Providers/TelescopeServiceProvider.php` before any staging run with the cabinet on (`25` §5 gate 5).
`config/telescope.php` needs no change.

- The provider already filters webhook requests with `isTelegramWebhook()` and requests to the configured Bot API
  host with `isBotApiCall()`, including failures. Bot API addresses carry the token (SEC-REQ-013).
- F6 extends the provider's query and exception filter to cover author-key updates, deny-list hits and advisory locks.
- The job of a contact update needs no filter: `ProcessTelegramUpdateJob` carries the bot id and the `update_id`
  only (WP-50), and the stored update holds only the HMAC and the marker.
- Whether Telescope records everything on the servers (`TELESCOPE_RECORD_ALL`) is the production track's choice; the
  filters above hold either way.

### Registry and metrics

`docs/infrastructure/telegram-webhook.md`: the interceptor in the ledger flow (what it reads, what it stores, that it
stores no digit); the payloads `owner_phone` and `owner_new`; the conversation kind `OwnerPhone`.

The ledger counts `cabinet_contact_total{result}` for `set`, `not_own`, `not_uz` and `rejected`. The awaited input
counts `no_window` when it refuses a contact after the window closes. `cabinet_contact_seconds` is the latest
latency from the window's opening to a completed confirmation. Neither metric labels the sender or chat.

## Files

All paths under `backend/`.

- `app/Telegram/Updates/Contracts/ContactInterceptor.php`, `app/Telegram/Updates/CabinetContactResult.php`
- `app/Telegram/Owner/CabinetContactInterceptor.php`
- `app/Telegram/Handlers/Owner/{CabinetContactReply,OwnerPhoneStart,OwnerNewStart,OwnerPhoneCancelInput}.php`
- Changed: `app/Services/Owner/PhoneWindow.php` and `app/Services/Owner/PhoneWindowOutcome.php` (WP-84 seam),
  `app/Telegram/Updates/UpdateLedger.php` (WP-50), `app/Telegram/Handlers/Owner/ContactMessage.php` (WP-56),
  `app/Telegram/Handlers/StartCommand.php`, `app/Telegram/DeepLinks/{StartPayloadParser,MiniAppUrl}.php`,
  `app/Enums/Telegram/StartPayloadKind.php` (WP-52), `app/Enums/Telegram/ConversationKind.php` (WP-51),
  `app/Providers/TelegramServiceProvider.php` (the binding, the input handler of `OwnerPhone`),
  `app/Providers/TelescopeServiceProvider.php` (author-key SQL and existing webhook and Bot API filters).
  No change to `config/telescope.php`.
- `lang/{ru,uz,en}/bot.php`; `tests/Fixtures/Bot/translation-status.json`
- `tests/Feature/Bot/{CabinetContactLedgerTest,CabinetContactReplyTest,CabinetContactEdgeTest,CabinetContactNoTraceTest,OwnerPhoneStartTest,OwnerNewStartTest}.php`;
  `tests/Pgsql/CabinetContactRaceTest.php`
- `tests/Unit/Telegram/{MiniAppUrlTest,StartPayloadParserTest}.php` (extended)
- `tests/Fixtures/Bot/transcripts/{owner-phone-set,owner-phone-not-own,owner-phone-not-uz,owner-phone-rejected,owner-phone-old-client,owner-phone-closed,owner-new}.json`
- `docs/infrastructure/telegram-webhook.md` (repository root)

## Steps

Generators always with `--no-interaction`; tests first inside each step; Pint after every PHP edit.

1. Read WP-50 ("Redaction and encryption", "Names other packages rely on"), WP-56 ("Owner verification"), WP-52
   ("Mini App addresses", "Payloads and attribution") and WP-84 ("The phone window and the number"); write into
   "Handoff" every name that differs from "What comes from where".
2. `ContactInterceptor`, `CabinetContactResult`, the branch in `UpdateLedger::accept()` with a fake interceptor;
   `CabinetContactLedgerTest`; WP-50's `UpdateLedgerPrivacyTest` unchanged and green.
3. `CabinetContactInterceptor` over WP-84's acceptor; the binding.
4. `CabinetContactReply` and the branch in `ContactMessage`; `CabinetContactReplyTest`; transcripts of the four
   results.
5. `MiniAppUrl::startApp()` and `ownerNew()`; the parser kinds; `StartPayloadParserTest`, `MiniAppUrlTest`.
6. `OwnerPhoneStart`, `OwnerPhoneCancelInput`, `ConversationKind::OwnerPhone`; `OwnerPhoneStartTest`; transcripts
   `owner-phone-old-client`, `owner-phone-closed`.
7. `OwnerNewStart`; `OwnerNewStartTest`; transcript `owner-new`.
8. The catalogue keys in three languages; the translation status file; the registry rows.
9. `make ci-backend`; review by the `security-reviewer` agent (the number at the webhook, the ledger, the logs); PR;
   deploy; the checklist inside Telegram on staging with the cabinet switch on for that run.

## Behaviour to reproduce

Owned: BOT-086 (the bot's side of the phone confirmation) and the bot's side of TMA-034 and TMA-046. Legacy's chat
side was never observed, so the behaviour below is HOMI's, closed by this specification; the Mini App side is
legacy's (BR-API-170 … BR-API-172).

| # | Trigger | What the user sees |
| - | ------- | ------------------ |
| 1 | «Поделиться номером» in the Mini App on 6.9 or later, the own `+998` number, window open | in the Mini App the number within seconds (its poll); in the chat «✅ Номер подтверждён…» with «↩️ Вернуться к объявлению» |
| 2 | The same, but the number is on two listings already or on the operators' deny list | the Mini App shows the rejection screen with its reason (SCR-054); the chat «Не получилось подтвердить этот номер…» with the button back |
| 3 | A contact of another person forwarded inside the window | the Mini App shows `not_own`; the chat «Это чужой контакт…» with the share keyboard |
| 4 | A number that is not `+998` | the Mini App shows `not_uz`; the chat «Нужен номер Узбекистана…» with the share keyboard |
| 5 | A client below 6.9: «Открыть бот» on the phone step | the bot's welcome, then «Чтобы подтвердить номер…» with `📱 Поделиться номером` / `Отмена`; sharing → row 1 … 4 |
| 6 | `Отмена` in that conversation | «Хорошо, номер не подтверждаем…»; the keyboard is removed |
| 7 | The prompt is open but ten minutes have passed, then the contact | «Время подтверждения вышло…» with `📱 Открыть приложение`; nothing is stored |
| 8 | A contact with no window and no cabinet prompt | `/owner` exactly as WP-56 specifies (TXT-BOT-078 or `owner.not_own_contact`) |
| 9 | `/start owner_new` | the welcome, then «Сдать квартиру можно в приложении…» with «🏠 Сдать квартиру», which opens the owner form |
| 10 | The cabinet switched off | rows 5 and 9 give the welcome only; no new phone window opens; a window opened before still accepts its contact |

- The old client returns to the same draft: the button back is `o_<id>` of the listing the window belonged to (fix
  of LB-APP-060; the trigger of the defect is `UNVERIFIED`).
- A rejected owner gets a way forward in the Mini App (DEV-056, fix of LB-APP-065); the chat only points there.
- The stored update keeps only the HMAC of the number in every row above (BR-API-172 is legacy's storage, `UNVERIFIED`;
  HOMI's storage is DEC-72's).

Edge cases:

- Two drafts of the user with open windows: the acceptor of WP-84 picks the newest; the reply's button leads to that
  one.
- The same number shared again inside a new window replaces nothing visible; another own number replaces the old one
  (WP-84). Neither touches an `/owner` verification the user may also have.
- If the listing was deleted, locked or rejected between the window and the contact, the acceptor finds no
  eligible window and the contact goes to `/owner` or to the closed-window reply while the cabinet prompt is open.
  An eligible published window still accepts a replacement (F1).
- The cabinet is switched off while a window is open: the window still accepts its contact (the switch refuses
  opening a window, not a contact: WP-80); nothing new can open.
- The user blocked the bot right after sharing: the number is set; the failed reply is ignored (WP-51's responder).
- The user is inside `/owner`'s own conversation (kind `Owner`) and a window is open: the window wins; the marker
  ends that conversation as well, and `/owner` is not verified.
- A contact without `user_id` (a contact card typed by hand) inside a window: `not_own` (WP-84), never a number.

Defects and behaviour changes:

| # | Item | What is done |
| - | ---- | ------------ |
| 1 | The old-client path cannot resume the draft (LB-APP-060) | Fixed: the chat reply carries `o_<id>` of the draft; not a `DEV`, legacy's chat side is unobserved |
| 2 | One field for two vocabularies (part of LB-APP-065) | Fixed with DEV-056: `phone_error` apart from `reject_reason`; the chat follows the split |
| 3 | `/owner` and the cabinet share one contact handler | Kept apart: the marker decides, and the hash-only promise of `/owner` holds outside a window (DEV-011) |

## Tests

Conversation tests use the runner of WP-51, synthetic contacts from WP-50's `UpdateFactory` and owner listings from
WP-84's factories. `CabinetContactNoTraceTest` scans recognisable number forms, names, the third party's id, the author
key and the HMAC across the surfaces in F7. Telescope's request watcher already masks the top-level `message`
field, so the test also asserts that the real webhook request entry was seen by the watcher and dropped by the filter.

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `CabinetContactLedgerTest` | own contact inside the window → one row, `contact.phone_hmac` and `contact.cabinet.result: set`, the listing's number set (WP-84's read path), the window closed; the same `update_id` again → `duplicate`, the interceptor not called twice; no window → no marker, the row as WP-50 stores it; an interceptor that throws → `5xx`, no row, no listing change, no digit in the log; a contact in a group → no interception; after processing the stored payload has no `contact` |
| 2 | `CabinetContactReplyTest` | `set` and `rejected` → text and listing link in one message, or two messages when the reply keyboard is open; `not_own` and `not_uz` reopen the prompt; unknown markers get the stale reply; no `owner_verifications` write |
| 3 | `OwnerPhoneStartTest` | Open draft or published window → prompt; closed window → app button; contacts after expiry count `no_window`; non-contact messages cancel; commands keep the prompt; switch and allow-list gate both start payloads |
| 4 | `OwnerNewStartTest` | `/start owner_new` and `/start owner-new` → welcome and the button to the address with `owner=new`; one attribution row `owner_new`; the switch off → welcome only, the attribution row still written |
| 5 | `MiniAppUrlTest` (extended) | `ownerNew()` with and without a query in the base address (since WP-93 with `from=greeting`); `startApp('o_01J…')` → the `t.me` link; a parameter with a space or over 64 characters → `null`; an empty username → `null` |
| 6 | `StartPayloadParserTest` (extended) | `owner_new`, `OWNER-NEW`, `owner_phone` → their kinds; `owner_newx` → `Unknown` |
| 7 | Transcripts | `owner-phone-set`, `owner-phone-not-own`, `owner-phone-not-uz`, `owner-phone-rejected`, `owner-phone-old-client`, `owner-phone-closed`, `owner-new` in ru; `owner-phone-set` and `owner-new` also in uz and en |
| 8 | WP-56's `OwnerVerifyTest` | still green: a contact outside any window and outside the cabinet prompt verifies as before |
| 9 | `CabinetContactRaceTest` (`tests/Pgsql`, `make test-pgsql`) | the same contact update posted twice concurrently (`concurrently()` of `tests/Pest.php`) → one row, one acceptance, one reply; two different contacts of one user inside one window concurrently → one number set, the other a no-window contact |
| 10 | `CabinetContactEdgeTest` | Newest window wins; ineligible windows keep `/owner` working with a blank secret; published replacements report denials and limits; strictly refused senders get no number (a blocked one silence, another refused one WP-56's ordinary reply); marker wins over awaited input |
| 11 | `CabinetContactNoTraceTest` | Ten outcomes, including webhook and SQL failures and a failed queued reply; watcher and persistence checks enforce F6–F8 |

## Acceptance checklist

Run in ru, uz and en on the staging bot, with `OWNER_CABINET_ENABLED=true` on staging for the run (after `25` §5 gate 5
holds there), `OWNER_CABINET_ALLOWED_IDS` set to the test accounts, and a test owner account; each staff member whose
real number is shared agrees in writing that it is stored, and at the end of the run every test account is erased with
«Удалить мои данные» and the erasure is recorded in the PR; attach screenshots to the PR. The texts are HOMI's and wait
for the product owner's approval; the checks below are about behaviour, not about parity with legacy.

- [ ] iOS, Android and Desktop on 6.9 or later: «Поделиться номером» in the Mini App sets the number within seconds,
      and the chat shows «✅ Номер подтверждён…» with «↩️ Вернуться к объявлению», which opens the same draft's phone
      step.
- [ ] A forwarded contact of another account is refused in the Mini App (`not_own`) and in the chat.
- [ ] A non-`+998` test number is refused (`not_uz`).
- [ ] A test number put on the deny list (`owner:deny-phone {listing}` or `--stdin`, WP-84) is refused; the chat
      names no reason; the Mini App shows its rejection screen (WP-81).
- [ ] A client below 6.9 (or the emulated old-client path of WP-81): «Открыть бот» → the prompt with the share
      keyboard; sharing sets the number; «Отмена» removes the keyboard.
- [ ] With the old-client prompt open, a contact shared ten minutes after the window opened is refused with «Время
      подтверждения вышло…» and no `/owner` verification appears.
- [ ] `/owner` still verifies a contact shared outside the cabinet, as WP-56's checklist says.
- [ ] `/start owner_new` opens the owner form from its button.
- [ ] With the switch off again, `/start owner_new` gives the welcome only.
- [ ] The production track confirms: the stored update of a test contact holds no number (a staging row decrypted
      holds `phone_hmac` only), and a scan of `telescope_entries`, the Laravel log and `failed_jobs` on staging after
      the run finds no test number (SEC-REQ-051).
- [ ] Before the staging cabinet run, the production track samples Telescope and logs for phone author-key prefixes.
- [ ] Tests of this package and of WP-50 and WP-56 are green; `make ci-backend` is green; the security review is
      recorded in the PR.

## Handoff

### Names and inherited contracts

- WP-50 exposes `App\Services\Telegram\PhoneHmac::of()` and `normalise()`, with the ledger in
  `App\Telegram\Updates`. WP-56 S10 changed the contact to `{is_own, phone_hmac}`, as required by M1;
  `IncomingUpdate::contact()` still returns those two keys and `cabinetContact()` reads the optional marker.
- WP-56 implements `App\Telegram\Handlers\Owner\ContactMessage` (the "Files" path omits `Owner/`).
  Its awaited route is `OwnerCancelInput → ContactMessage::verifyIn()`, and its out-of-conversation route is
  `ContactMessage::handle()`. It also supplies the existing `owner.share_number` and `owner.cancel` labels.
- WP-84 implements `App\Services\Owner\PhoneWindow::accept(int $senderTelegramId, int $contactUserId,
  OwnerPhone $phone): ?OwnerListing`, with a masked `OwnerPhone` in place of the design's string.
  WP-88 added `PhoneWindow::hasOpenWindow()` for the prompt and `acceptWithOutcome()` for the marker.
  The acceptor uses `OwnerPhoneError`, `OwnerListingStatus`
  and `OwnerRejectReason` enums. A missing contact id maps to the non-matching id `0` at the adapter boundary.
- WP-52's `StartPayloadParser`, `StartPayloadKind`, `StartCommand` and `MiniAppUrl` match the named classes.
  `MiniAppUrlTest` lives under `tests/Feature/Telegram` because it reads application configuration.
- WP-51's request-contact keyboard is built with `ReplyKeyboard::make()->requestContact(...)`. Bot links use
  `Brand::botUsername()` over `brand.bot_username`. The existing WP-50 Telescope provider filters already cover
  the webhook and the configured Bot API host, including failures. WP-88 extends the provider's SQL filter (F6).

### Production track

- Set `AUTHOR_KEY_SECRET` wherever `owner.enabled` is on. A later package may add a boot or `make dev-check` assertion.
- `cabinet_contact_seconds` is a last-value gauge because `BotMetrics` has no histogram.
- Before the staging run with the cabinet enabled, sample Telescope and logs for author-key prefixes.

### Open for the lead

- **Published listings.** The earlier draft-only eligibility is superseded by F1. A refused replacement keeps the
  published number and reports its refusal (F2).
- **Operator block.** Closed 2026-12-24: `access:block` closes the user's open phone windows in the transaction that holds
  his listings (`OwnerModeration::holdAccount()`; WP-84, "Closeout").
- **Nine-digit contacts.** The cabinet uses WP-84's rule, which infers `998` for a nine-digit local number (F10).
  A forwarded or inline-bot contact whose claimed id equals the sender's is treated as unproven ownership.
- **Reply markup.** F9 keeps the second message for a final result when an owner keyboard was open, and for the
  closed-window reply. The product owner should approve the text of that second message. The earlier rule
  “Other input closes the cabinet prompt with the cancellation text before normal dispatch” is superseded by F4.
  A marked contact still bypasses unrelated awaited input.
- **Verification.** The PostgreSQL race suite, full CI, review, PR, deploy and Telegram client checklist belong to the
  lead. This sandbox has no PostgreSQL, Redis or network access, so the Main Mini App link still needs the
  documentation and client checks on the lead's side. Russian copy and Uzbek/English drafts are HOMI text awaiting
  product approval. The no-trace test looks for synthetic contact data and recognizable number variants across
  captured surfaces. The public country prefix in the specified retry copy is shared by all Uzbek numbers.

## As built

**How it was built.** Two rounds by Codex (`gpt-6.2-sol`, `xhigh`), dispatched through `scripts/ai/run.py --role
complex --write`, at the developer's request: steps 1–8, then a fix round. Before the build the lead wrote decisions
M1–M7 and the brief.

**Reviews.** Two Claude agents reviewed the build; Codex did not review its own work:
- `security-reviewer`: no plain-number leak; two medium findings (a blocked sender with an open window, the author key
  in Telescope queries), one availability finding (the key derived before the window lookup).
- `executor`, against the specification: six findings.

The lead decided F1–F12 above.

**The lead's own changes on top of Codex:**
- `config/telescope.php` is as on main. The hard-coded Bot API host was redundant with `isBotApiCall()` and broke
  `PostHogTelescopeTest`.
- `UpdateRouter::dispatch()` is as on main, and so is the router's access guard. The fix round had added a silent drop
  of every contact from a refused sender, which would also have silenced WP-56's `/owner` for users without access.
  The only router change left is the `input()` rule: a cabinet-marked contact skips an unrelated conversation's
  awaited input.
- `PhoneWindow::take()` uses `AccessGate::peek()`, not `decide()`, so the webhook never admits a seat.
- The locked lookup keeps WP-84's rule: the newest listing with an open window, then the `locked()` and `rejected`
  checks. The cheap pre-check `hasOpenWindow()` filters only eligible listings.
- `CabinetContactRaceTest` expects one message (F9). The refused-sender test expects WP-56's ordinary reply.

**Checks (lead, final tree):**
- `php artisan test --compact`: 9 042 tests, 8 895 passed, 147 skipped.
- Pgsql: 113 passed, including `CabinetContactRaceTest`.
- phpstan 0 errors; pint and `npm run check` pass.
- `openapi:check`: exit 0. The contract is unchanged.

**Lead's mutations** (each restored with `git checkout`). Each one turned tests red:

| Mutation | Red tests |
|---|---|
| A duplicate delivery reaches the interceptor | 2 |
| The marker is ignored on the `handle()` route | 18 |
| The marker is ignored on the `verifyIn()` route | 1 |
| The marker is ignored on the `OwnerPhone` route | 1 |
| The number is written into the ledger marker | 1 |
| The window pre-check is removed | 4 |
| The refused-sender check is removed | 4 |
| A refused replacement is reported as `set` | 2 |
| The `OwnerPhone` input is unregistered | 11 |
| The allow-list is ignored | 2 |
| The author-key query filter is removed | 4 |
| `isTelegramWebhook` is removed | 10 |
| `isBotApiCall` is removed | 8 |

**Superseded.** The "Build verification" below is Codex's first-round report: its "excluded sticker case" ran in the
lead's full suite.

### Build verification

- `php artisan test --compact --exclude-filter='uploads a file sticker' tests/Feature/Bot tests/Feature/Telegram
  tests/Feature/Owner/PhoneWindowTest.php tests/Feature/Owner/TelescopeRedactionTest.php tests/Unit/Telegram
  tests/Arch/TelegramArchTest.php` on SQLite in memory: 2,621 passed, 34 skipped, 47,616 assertions. This includes
  WP-50's unchanged ledger/redactor tests and WP-56's unchanged owner verification and no-trace tests. The
  excluded sticker-upload case needs to write under `backend/storage`, which this sandbox denies.
- `vendor/bin/phpstan analyse --memory-limit=2G --no-progress --debug`: zero errors. The usual parallel run
  could not bind its loopback listener in the sandbox.
- `vendor/bin/pint --format agent <changed PHP files>`, `php -l tests/Pgsql/CabinetContactRaceTest.php` and
  `node_modules/.bin/vp fmt --check <10 changed JSON fixtures>`: passed. Pint's `--dirty` mode requires Git.
- `make test-pgsql` and `make ci-backend`: not run. The race tests require PostgreSQL, and the full CI gate
  and staging checks belong to step 9.
