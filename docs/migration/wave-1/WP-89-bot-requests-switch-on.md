# WP-89 — Bot: requests to owners, answers to seekers, the operators' notice, the switch-on

| Field | Value |
| ----- | ----- |
| Stage | D |
| Status | WAITING: part A (steps 1–8) merged as #220, part B1 (steps 9–10) as #224, part B2 (steps 11–12) merged (2026-12-13). Production track: the migrations `bot_notices` and `bot_notices.is_photo` at deploy, then the switch-on ("Switching the cabinet on", DEC-81) |
| Depends on | WP-57, WP-85, WP-88, WP-53, WP-86 (the merged feed: similar listings and native cards) |
| Size | about 2 600 changed lines with tests, L. If it grows: two PRs. Part A = steps 1–8 (notices, the request messages, the answer buttons, the seeker's messages). Part B = steps 9–13 (native cards, withdrawn edits, the operators' notice, the switch-on). Production works after either part, with the cabinet switched off |
| Behaviour reference | `04` BOT-087 … BOT-091, §3.18, §5, Q-BOT-048, Q-BOT-049; `02` BR-API-176, BR-API-177, BR-API-181, BR-API-186; `03` SCR-058, BR-APP-090, BR-APP-098; `16` SEC-039, SEC-REQ-045, SEC-REQ-046, SEC-REQ-051, SEC-REQ-053; `25` §5 (the owner cabinet before real owners: the gates) |
| Needs from the production track | (1) Approval of one additive migration: table `bot_notices`. (2) `OWNER_MODERATOR_IDS` (comma-separated Telegram ids of the operators) in the server env of staging and production; each operator has pressed Start in HOMI's bot of that environment (a bot can write only to a user who started it) and confirms the test notice of step 3 of "Switching the cabinet on"; on staging the ids are team accounts. (3) Before the checks inside Telegram: the Main Mini App address of the staging bot in @BotFather (`https://app.staging.homi.uz/`), the setting WP-58 lists, done now because the `startapp` buttons (`c_<number>`, WP-88's `o_<id>`) need it. (4) After the deploy, once gate 5 of `25` §5 holds on staging: `OWNER_CABINET_ALLOWED_IDS` set to the test accounts, `OWNER_CABINET_ENABLED=true` on staging and a Horizon restart, for the checks of this package with test accounts (DEC-88). (5) On production only when the gates of `25` §5 are closed (DEC-81), by the procedure of "Switching the cabinet on", with the product owner's go |

## Goal

Owners get every request in HOMI's bot and can answer it there as in «Отклики»; seekers get every outcome — the
number given (as a button that discloses it, never the number itself), the soft refusal with similar listings, the
flat let, no answer in time. The operators see every publication of an owner listing with a «Снять» button
(DEC-73), the changed photos or description of a published one, and every listing the checks or the votes hold for
their decision. Native listings have their own card in the bot, sent cards of a listing that left the feed are
edited, and the cabinet can be switched on (DEC-81), staging first.

## Scope

In:

- Notices: one way a non-radar message of the cabinet leaves the bot — `bot_notices`, the job `SendBotNotice` on the
  queue `notifications` behind WP-57's pacer, exactly once per kind, subject, occasion and chat.
- The request message to the owner (BOT-087) with «Дать номер» and «Не подходит», the reasons, the undo and
  «Оказался риелтором»; the same message follows the answers the owner gives in the Mini App; more than five in an
  hour on one listing fold into one message.
- The seeker's messages: `given` with «📞 Показать номер» (BOT-088), the soft refusal ten minutes after a decline
  with a few similar listings (BOT-089), the flat let (BOT-090), no answer in time (`expired`).
- «✉️ Связаться с хозяином» on a bot card of a `request`-mode listing, opening `c_<number>` in the Mini App; the card
  of a native listing (photos from WP-84's public copies `owner/<token>/…`).
- Native status changes raise WP-57's `ListingWithdrawn`, so sent cards become «Объявление снято».
- The operators' notices (item 10): each publication with «Снять», the changed photos or description of a published
  listing, a listing held by the checks or the votes for their decision, and the reminder of such a hold still
  undecided after 24 h (DEC-83); the notices are edited when the listing or the seeker's data is erased.
- Conversation tests, transcripts, the checks inside Telegram, and the switch-on procedure of DEC-81 with a line per
  gate of `25` §5.

Out:

- The request service, the answers, their windows, expiry and the events — WP-85. The owner listings, their statuses,
  the moderation service and the operators' commands — WP-84.
- The realtor waitlist message «напишем в бот, когда откроем» (BOT-091, `UNVERIFIED`, Q-BOT-049): a later broadcast
  of WP-57's tool, with its own audience.
- The seeker's report that the owner turned out to be a realtor: legacy's Mini App sends seekers to a bot button
  «Ответил риелтор» that was never observed (BOT-088 `inferred`, Q-BOT-048), and v1 has no method for it. Not built:
  a seeker reports through the listing's report action, whose votes count on native numbers too (WP-44, WP-84).
- The owner of a legacy listing whose request was relayed (WP-87): he is legacy's user and gets nothing from HOMI's
  bot; the seeker side of a relayed request uses the messages here unchanged.
- The Mini App's «Отклики», the red dot and the tips — WP-82. The support bot — WP-59.

## Decisions that bind this package

- DEC-52: no number is pushed into a chat unasked. A `given` request reaches the seeker as a message with «📞 Показать
  номер», whose press discloses through `ContactService::disclose()` of WP-43 (with WP-85's rule) — the same quota and
  log as the Mini App. No message of this package holds a digit run of an owner's number (SEC-REQ-051).
- DEC-73: post-moderation; each publication reaches the operators with «Снять» (the developer's words: «в чат
  операторов»; sent to each operator's private chat from HOMI's main bot, item 10).
- DEC-76: the owner sees the seeker's Telegram first name, stored with the request (WP-85); the seeker never sees the
  owner's name.
- DEC-77: a native listing is the owner's own, with a number he confirmed; HOMI's own checks run at publish (WP-84).
  The automatic realtor check and the vote thresholds do not refuse or withdraw a listing: they hold it with the reason
  and the evidence, and the operators decide (`owner:release`, `owner:withdraw`, `owner:deny-phone`; WP-84). The card's
  author is the owner's phone author (`kind: phone`, label «Хозяин», WP-80), so «Это риелтор» stays on a native card
  as on any card (WP-53) and its votes count on the same key (DEC-86).
- DEC-81: the switch `OWNER_CABINET_ENABLED`. This package is the bot gate of `25` §5 and holds the procedure that
  switches it on; while it is off, requests on existing listings are still delivered and answered, and the owner can
  still pause, mark «Сдано» and remove his listings (what the switch refuses is listed once in WP-80; the plan's
  reading of DEC-81, listed for the reviewer).
- DEC-83: a held listing waits for the operators; nothing releases it by time. A hold of the checks or the votes still
  undecided after 24 h reaches the operators once more as a reminder (`OwnerHoldOverdue` of WP-84).
- DEC-86: «Это риелтор» is offered on the bot's card of a native listing as in the Mini App, also where
  `bot.dev010` hides it on other `ownerVerified` cards (WP-53); a vote from the bot holds the listing for the
  operators like the Mini App's (`votes_agent`).
- DEC-87: the switch-on on production waits for the consent text approved by the lawyer (gate 1); until then the
  cabinet's privacy and consent texts are marked "pending legal review".
- DEC-88: the switch goes on on staging before the legal gate, for staff accounts only (`OWNER_CABINET_ALLOWED_IDS`),
  with the written consent of each, their data erased after the checks, and the leak protections of gate 5 deployed
  first ("Switching the cabinet on").
- DEC-43, DEC-46: full parity with the bot audit — but BOT-087 … BOT-090 were never observed (`04` §5, Q-BOT-048). Each
  message is closed by this specification; every text is HOMI's, in the brand layer, for the product owner to approve;
  the checklist claims no parity for it.
- DEC-51: radars may still be off; nothing here depends on them.
- *Integrator defaults, listed for the reviewer:* item 10 (the operators' notice goes from HOMI's main bot to
  `OWNER_MODERATOR_IDS`, empty = no notice; «Снять» sets `held` with reason `moderator`; WP-59's operator list is not
  used), item 13 (the request lifecycle: the soft refusal at the end of the ten-minute undo window, «Оказался риелтором»
  for 7 days after `given`), item 24 (a native card's author is the owner's phone author), item 25 (every
  publication and, at most once per listing per hour, changed photos or description are announced; a change made
  while the owner had the listing paused is announced at its resume), item 26 (the realtor check and the vote
  thresholds hold for the operators), item 28 (the leak protections ship before any switch-on) and item 30 (the
  allow-list `OWNER_CABINET_ALLOWED_IDS`). That the seeker sees an `agent` answer as `declined` is legacy's behaviour
  (BR-APP-098), not a default. Defaults of this specification, in the same list: the messages leave as paced jobs with a
  ledger of their own, not through the radar outbox of WP-46; the operators are told of every publication (the first,
  and the return of a held listing to the feed) and, at most once per listing per hour, of changed photos or description
  of a published listing; a listing held by the checks or the votes is announced to them with the reason and the counts;
  at most five request messages per listing an hour, the rest folded into one; the soft refusal lists at most three
  similar listings (same city and rooms, price within ± 20 %, newest first); `expired` is announced to the seeker; a
  message inside the recipient's quiet hours is sent silently, not held; «Снять» asks for a confirmation; each id of
  `OWNER_MODERATOR_IDS` confirms a test message before the switch-on; a `paused` listing leaves its sent cards
  untouched; on erasure the sent messages lose the erased content; the seeker's name is shown as «Имя в Telegram: …».

## Part A decided by the lead (2026-12-13)

This specification was written before the packages it reads were built. A Codex research run compared it with
the code (WP-52, WP-53, WP-56, WP-57 parts A and B, WP-84, WP-85, WP-86, WP-88). The decisions below bind part A and
override the Design where they differ. Part B is decided before its own build.

- **N1. The names as built.** Step 1 records these in Handoff:
  - Requests (WP-85):
    - events `ContactRequested(requestId)`, `RequestAnswered(requestId, OwnerRequestAction)`,
      `RequestDeclined(requestId, ?reason)`, `RequestsCancelledByRent(?listingId, requestIds)` and
      `RequestExpired(requestId)`, all dispatched after commit; their payloads carry ids only;
    - the service `RequestAnswers::answer(User $owner, string $requestId, OwnerRequestAction $action)` and its
      exception `RequestAnswerClosed`;
    - the flags `can_undo`, `can_reason` and `can_late` of `OwnerRequestList`;
    - the reasons are the model's constants `found`, `agent` and `late`; there is no reasons enum.
  - Bot plumbing:
    - the callback codec `CallbackCodec` (`k1:<action>[:<arg>]…`), registered through `HandlerRegistry::callback()`;
      `rq` and `mo` are reserved for this package in `docs/infrastructure/telegram-webhook.md`;
    - quiet hours: `SettingsService::get($user)->quietHours` (`QuietWindow::contains()`);
    - `ChatReachability::canWrite()`, `MarkChatBlocked`, and the pacer `PaceTelegramSends` with the contract
      `PacedTelegramJob` (WP-57).
  - The cabinet's middleware is `EnsureOwnerCabinetEnabled` (not `EnsureOwnerEnabled`).
- **N2. Every notice goes to a HOMI user.** WP-57's pacer reserves by the internal user id and keeps chat ids out of
  job payloads, so:
  - `bot_notices.user_id` is required (a foreign key to `users`, cascade on delete);
  - the unique key is (`kind`, `subject`, `occasion`, `user_id`);
  - `chat_id` and `message_id` are written at send as the edit target;
  - a job carries the kind, the subject, the occasion and the user id, never a chat id.

  Part B resolves each id of `owner.moderator_ids` to the HOMI user with that Telegram id and a writable chat before
  dispatching. An id without one gets no notice and a warning that carries only a count.
- **N3. At most once, as in WP-57 A1.** `SendBotNotice` implements `PacedTelegramJob`, runs behind
  `PaceTelegramSends` and makes one creation call per job. The statuses are `claimed`, `sent`, `failed` and
  `unknown`; `SendBroadcastMessage` is the sample.
  - **Claim.** The job inserts the row as `claimed` with `claimed_at`. A `sent`, `failed` or `unknown` row is final.
    A `claimed` row younger than five minutes releases the job; an older one becomes `unknown`.
  - **The claim is deleted only when nothing was sent:** a pacer deferral, `DeliveryPause`, a `429`, a missing
    configuration, or a failure before the call. Then the retry can claim again.
  - **Outcomes:**
    - `403` → `failed` with `blocked`; the existing `ChatUnreachable` path marks the chat.
    - Any other `BadRequest` → `failed` with its reason.
    - A `5xx`, a transport error or an answer without a `message_id` → `unknown`. It is counted as
      `notice_unknown_total` and never sent again.
    - Success → `sent` with `chat_id`, `message_id` and `sent_at`.
  - **Edit jobs.** `EditBotNotice` and `EraseBotNotice` are repeatable edits (`repeatableEdit` of the middleware).
- **N4. Occasions.** `occasion` is a string of 16, so part B's per-hold and per-publication occasions fit.
  - `request_given`: the request's `answered_at` as Unix seconds. A give after an undo has a new `answered_at`, so
    it is a new occasion and a new message. The earlier message stays `requests.seeker.given_undone` (Design).
  - `request_more`: the Tashkent clock hour `YYYYMMDDHH`.
  - Every other kind of part A: empty.
- **N5. The owner's message follows every change of the request, not only answers.** `EditBotNotice` re-renders
  `request_new` on:
  - `RequestAnswered`, whichever action and whether it came from the bot or the Mini App;
  - `RequestExpired`;
  - `RequestsCancelledByRent`.

  It always renders from the request's current state, never from the event, so a late edit cannot overwrite a newer
  answer. An undo on a rented flat raises both the cancellation and the answer. The ledger keys give the seeker one
  message per transition.
- **N6. The soft refusal.** A **queued** listener of `RequestDeclined` handles it. WP-85's `FinalizeDecline` has
  already waited out the undo window and claimed `refusal_sent_at`, so no second delay is added. A `late` mark after a
  give sends the seeker nothing (WP-85).
- **N7. Similar listings: a small service of this package.** WP-86 has none.
  - `App\Services\Notices\SimilarListings` reads `SourceManager::listings('source.listings.feed', …)` in the
    seeker's context (user, locale, currency) and applies `ListingOverlay::feed()`, as `StarterSelector` does.
  - The query is the Design's. The declined number is left out explicitly as well as by the overlay; the result is
    capped at `notices.similar_count`.
  - `SourceUnavailable`, or any other source failure, gives the `…_none` text.
- **N8. «📞 Показать номер» works from the notice.**
  - The button is `cd:<base36 number>:ct`, encoded with the helper `CardCallback` uses. The press goes to WP-53's
    `ShowContact`, which checks the presser's `given` state through `NativeContact`.
  - If `ShowContact` needs a card copy of the presser, the builder makes the `request_given` notice count as one
    without changing what it discloses. The test `RequestGivenContactTest` covers both a given and an undone request.
  - The phone reply is logged as WP-57 G1's `phone` copy, with no digits.
- **N9. Erasure.**
  - `bot_notices` is deleted by `user_id`.
  - Before WP-85's `contact_requests` entry, `SeekerNoticeEraser` collects the sent `request_new` notices about the
    seeker's requests and dispatches `EraseBotNotice` after commit. These notices sit in the **owner's** chat.
  - `EraseBotNotice` carries the owner's user id, the message id and the kind. It reads the chat id from the owner's
    chat state at handle time.
  - The seeker's own messages in his chat are left alone; their rows go with him.
- **N10. Retention.**
  - Every row is deleted `notices.retention_days` (90) after `created_at`, sent or not.
  - `BotNotice` is `Prunable`. It is added to the explicit `model:prune` list in `routes/console.php`, which today
    names only `TelegramUpdate`.
  - `RetentionRegistryTest` stays green.
- **N11. Bounded metrics.** `MetricLabels` gets the label `kind` with the values of a `NoticeKind` enum only.
  - Every other value is refused.
  - `result` takes the four statuses.
  - Logs carry the kind and counts. They never carry a subject id, a chat id, a name or a text.
- **N12. Telescope.** `App\Jobs\Notices` is added to the cabinet's excluded job namespaces in
  `TelescopeServiceProvider`. `NoticeLeakTest` checks `telescope_entries`.
- **N13. Native requests only.** `contact_requests` requires `owner_id` and `owner_listing_id`; WP-87 brings relayed
  rows. The listeners skip a request without an owner listing, so a relayed request gets no `request_new`.
- **N14. Callbacks while the cabinet is off.** `rq` presses work whatever `OWNER_CABINET_ENABLED` says: answers stay
  available (DEC-81).
  - A press is scoped to the presser's own listings through `RequestAnswers`.
  - A forged id gets WP-51's stale alert.
  - `RequestAnswerClosed` gets the "window closed" alert and a re-render.
- **N15. Part A stays as in the Size line (steps 1–8), deployed with the cabinet off.** Native listings are not
  public then, so the native withdrawal bridge waits for part B. Part B adds:
  - The native withdrawal bridge. An operator withdrawal writes the takedown mark that `TakedownListingSource`
    reads before it raises `takedown` (WP-57 G4). `paused` leaves cards alone; `held`, `removed` and `rented` raise
    `source`; there is one dispatcher.
  - Moderator users (N2).
  - Occasions per publication and per hold instead of the clock hour.
  - The photo of a held listing, read from its private copy.
  - `notices:test-moderators`.
  - WP-56's queued `pv:dly` erasure, which WP-56 requires before the switch-on (`WP-56` "Handoff").
- **N16. Texts.** Every new key is a draft in ru, uz and en for the product owner to approve. Each is marked in
  `translation-status.json` as the Design says.

## Part A fix round decided by the lead (2026-12-13)

Two Claude agents reviewed the build `aba54a44`. The security review found no High; the spec review found one. The
lead's gate on the same tree was green. These decisions bind the fix round and override N1–N16 where they differ.

- **P1. A `401` is not a refusal.** `Unauthorized` deletes the claim and rethrows, as `SendBroadcastMessage` does.
  Nothing was sent, so the retry claims again. Test: a 401, then a success, gives exactly one message.
- **P2. WP-85 stays untouched.** The change to `RequestAnswers.php` is reverted; the file equals its version on
  `main`.
  - A give in the same second as an earlier give of the same request finds its `request_given` row already `sent`.
    It then dispatches `EditBotNotice` for that row, and the renderer draws the current state, so «undone» turns
    back into «given» with its button.
  - A give in a later second is a new occasion and a new message (N4).
  - A request gets at most three `request_given` messages; from the fourth give on, the latest message is
    re-edited instead.
  - Tests: give, undo, give in one second gives one message that ends `given`; with one second between them, two
    messages; the fourth give edits the third.
- **P3. A press proves delivery.** `RequestAnswerCallback` looks up the presser's `request_new` row of that request.
  If it is `unknown`, the row becomes `sent` with the pressed message's chat id and message id before the
  re-render. A press after a closed window re-renders the same way. Test: an `unknown` row, a press, an edit.
- **P4. The erasure receipt is not changed.** The `report_empty` flag is removed from `ErasureService` and
  `config/erasure.php`. The receipt expectations in `ErasureServiceTest` and `RequestErasureTest` gain
  `bot_notices`, a registry-test change the brief allows.
- **P5. Texts leave the owner's chat when they leave the database.**
  - Retention of `bot_notices` (`notices.retention_days`, read from config): a `request_new` row is pruned only
    when its request no longer exists, or seven days after its request's `texts_erased_at`. Every other row is
    pruned after `created_at`.
  - `requests:prune-texts` (WP-85) dispatches `EditBotNotice` for every sent `request_new` notice of a request whose
    texts it erases. That edit renders the new key `requests.owner.texts_pruned`, «Имя и сообщение удалены по сроку
    хранения.», without buttons. «Отклик удалён по просьбе пользователя» stays for erasure only.
  - Tests: a request pruned on day 91 edits the owner's message; erasure on day 95 still finds the row.
- **P6. A redaction keeps a tombstone until it is done.**
  - `SeekerNoticeEraser` no longer deletes the owner's `request_new` rows. It sets them to the new status
    `erasing`, still the owner's rows, and dispatches `EraseBotNotice` after commit.
  - `EraseBotNotice` deletes the row on success, on «message is not modified», «message can't be edited» or
    «message to edit not found».
  - A daily command `notices:sweep-erasing` (scheduled with `onOneServer`) re-dispatches every `erasing` row older
    than an hour.
  - An `unknown` row has no message id and cannot be redacted; the runbook says so.
  - Tests: the job's retries are exhausted, then the sweep sends it again; a «not found» answer deletes the row.
- **P7. Ledger writes run inside `PersonalWrites::run()`.** That covers `claim()`, `finish()` and the send record,
  so a failed write never stores a chat id in `failed_jobs`. Test: a `QueryException` in `finish()` leaves no chat
  id in `failed_jobs`.
- **P8. The seeker's message is one line.** Line breaks (`\R`) collapse to one space before escaping, so a message
  cannot draw a line of HOMI's own. Test: a message holding «\nНомер дали\n».
- **P9. A late success is recorded, not erased.**
  - When a send succeeds but its row was meanwhile marked `unknown`, the row becomes `sent` with its chat and
    message ids.
  - `EraseBotNotice` is dispatched only when the subject itself is gone.
  - Test: the race, ending with the live message intact.
- **P10. «📞 Показать номер» from a notice only discloses.**
  - The press discloses through `ShowContact` exactly as from a card, for the seeker whose request is `given`.
  - It does not redraw the notice as a card, and it does not count against `CardCopyGate`.
  - Test: a press on the notice gives the phone reply, the notice keeps its text, and the gate's count is unchanged.
- **P11. Undo leaves the phone reply.** A number the seeker received before an undo stays in his chat: the
  disclosure was lawful when made, and WP-85 logs it. Recorded in Handoff, not built.
- **P12. Telescope and queue.**
  - `App\Listeners\Notices` joins the excluded namespaces.
  - The queued listener `SendSoftRefusal` runs on `notifications`.
- **P13. Smaller fixes.**
  - The dead `403` arm in `SendBotNotice` is removed.
  - `noticeSummary` logs a counted warning when it falls back, never silently.
  - The docblock of `ContactRequestEraser` and the comment in `config/erasure.php` say that `SeekerNoticeEraser`
    runs inside it.
- **P14. The shared test helper stays strict.** `tests/Support/Bot/Conversation.php::expectEdit` checks the text
  again; transcripts give the text of every edit.
- **P15. Tests to add or fix.**
  - **`RequestNoticesTest`:** a rent cancellation with three request ids gives three notices; the `request_expired`
    button's URL is `c_<n>` for the listing.
  - **`RequestAnswerCallbackTest`:** the edit after `ra` («Отмечен как риелтор»); the per-user callback limit.
  - **`OwnerMessageFollowsTest`:** «message is not modified» counts as success; an undo on a rented flat (both
    events) gives one seeker outcome per transition; the `needsFollow` re-edit after a send that raced an answer.
  - **`NoticeLeakTest`:**
    - It runs the flows new, give, decline (ending in the soft refusal), expired, flat let and erasure, with
      Telescope recording on.
    - It scans logs, queued payloads, `failed_jobs` and `telescope_entries` for:
      - the seeker's name, message and Telegram id;
      - any chat id;
      - the owner's phone in any form, digits only included.
  - **`SoftRefusalTest`:** the owner's phone is seeded so its absence means something; an empty result that is not
    a source failure gives the `…_none` text.
  - **`SendBotNoticeTest`:** `notice_unknown_total` is counted; a 401 (P1); an unwritable chat is skipped before
    any call.
  - **`NoticeErasureTest`:** two sent notices, both redacted.
  - **`RequestBurstTest`:** the hour's requests answered before its end gives status `failed` with `stale`.
  - **`tests/Pgsql/Notices/NoticeClaimTest`:** two concurrent claims of one notice give one send (`concurrently()`).
- **P16. Accepted as built.**
  - `NativeListingSource::noticeSummary`.
  - `SeekerNoticeEraser` inside `ContactRequestEraser`.
  - The fixed `bad_request` reason.
  - `NoticeRendererTest` and `SimilarListingsTest` under `tests/Feature`.

Tests of earlier packages the fix round may change: `ErasureServiceTest` and `RequestErasureTest` (P4), the prune
tests of `requests:prune-texts` (P5), `tests/Support/Bot/Conversation.php` (P14, back to strict), and the catalogue
fixtures.

## Part A second fix round decided by the lead (2026-12-13)

A `security-reviewer` read the fix round (`0dc285f2..225563bf`). It found no High finding, two Medium findings and
three Low findings, all about the seeker's text in the owner's chat. The lead confirmed both Medium findings in the
code:

- `OwnerRetention::purge` deletes the requests at 04:45, before `requests:prune-texts` runs at 05:10.
- The erasure registry deletes `bot_notices` by `user_id` before `ContactRequestEraser` runs.

These decisions override P5 and P6 where they differ. The migration `bot_notices` is new in this PR and not
deployed, so it is edited in place.

- **P17. One redactor for every path that removes a seeker's text.**
  - **The service.** `App\Services\Notices\OwnerNoticeRedactor::forRequests(list<string> $requestIds,
    RedactionCause $cause)` runs inside the caller's transaction. Each owner's `request_new` row of those requests
    that is `sent`, or `erasing` already, is set to `erasing`. It records the cause as `erased` or `pruned` in a new
    nullable column `redaction_cause`, and sets `redaction_started_at` if it was null. `EraseBotNotice` is dispatched
    after commit.
  - **Wording.** `EraseBotNotice` renders `requests.owner.texts_pruned` for `pruned` and the erasure text for
    `erased`. It reads the cause from the row, not from the request, which may already be gone.
  - **Callers:**
    - `SeekerNoticeEraser`, with `erased`;
    - `PruneRequestTexts`, with `pruned`, in place of `FollowOwnerAnswer::refreshOwners` for the redaction;
    - `OwnerRetention::purge`, with `pruned`, before it deletes the listing's requests;
    - the owner's own erasure, with `erased`: every request where he is the owner, before the registry deletes
      anything (see P18);
    - every other code path that deletes `ContactRequest` rows. Find them with
      `rg -n "ContactRequest::query\(\)" backend/app` and through the `owner_listings` cascade.
  - **Schedule.** `requests:prune-texts` moves to run before `owner:purge`, at 04:30.
  - **Tests:**
    - a purge on day 90 leaves an `erasing` row with cause `pruned`, and the edit then renders `texts_pruned`;
    - a guard test fails when a `ContactRequest` delete in `app/` is not preceded by the redactor. A reflection or
      grep test over `app/` is enough.
- **P18. A tombstone outlives both users.**
  - **Migration.** `bot_notices.user_id` becomes nullable with `nullOnDelete()` in place of `cascadeOnDelete()`.
  - **Registry.** The `bot_notices` entry of `config/erasure.php` becomes a custom eraser. It first runs P17 over the
    user's requests as owner, then deletes that user's rows except `erasing` ones, and counts them in the receipt.
    The order puts it before `contact_requests`, as now.
  - **Erasing rows.** They keep `chat_id` and `message_id`; their `user_id` becomes null when the user is deleted.
  - **The job.** `EraseBotNotice` works from the row alone: `chat_id`, `message_id` and cause. It uses the user's
    locale when the user exists, else `config('app.locale')`. It never returns early because the user is missing.
  - **Sending into an erasure.** `SendBotNotice`'s send record handles a request that disappeared during the send,
    or a user deleted during the send: the new message is recorded as `erasing` with cause `erased`, not dropped.
  - **Tests:**
    - the seeker erases, then the owner erases, then the queue runs: the edit still happens;
    - the owner erases first: every seeker's text in his chat is redacted;
    - a send lands during the owner's erasure: the new message is redacted.
- **P19. A pruned text is re-checked until the edit lands.**
  - **New column.** `redacted_at` (nullable timestamp).
  - **When it is set.** `EraseBotNotice` sets it and deletes the row once the edit succeeded, or Telegram answers
    «message is not modified», «message can't be edited» or «message to edit not found». An `erasing` row is deleted
    then; a row redacted otherwise is deleted the same way, so in practice only `erasing` rows exist until the end.
  - **Retention.** `BotNotice::prunable()` never deletes a `request_new` row with `redaction_started_at` set and
    `redacted_at` null, except by P20's give-up rule.
- **P20. The sweep is bounded.**
  - **When it runs.** `notices:sweep-erasing` stays daily at 05:20.
  - **Re-dispatch.** It re-dispatches every `erasing` row whose `redaction_started_at` is more than an hour old.
  - **Give-up.** A row whose `redaction_started_at` is more than 30 days old is deleted. The deletions are logged as
    one line `bot.notice.redaction_gave_up` with a count and no ids, and counted in a metric.
  - **Runbook.** The runbook says so: a chat that blocked the bot cannot be edited, and the 30 days bound how long
    the chat id is kept.
  - **Test.** A row 31 days old is deleted with the log line.
- **P21. The stranger test proves its check.** The test 'discloses nothing to another user who presses a seeker's
  given button' must:
  - use the seeker's real notice `message_id`;
  - assert that the answer is the stale-button text, not `card.phone_unavailable`;
  - assert that `ContactService::disclose` is never called (a spy or a mock that fails on call).

  The lead's mutation of `CardCallback` without the `seeker_id` filter must then fail it.

## Part B decided by the lead (2026-12-13)

A read-only pass by Gemini compared part B with the code as built (WP-53, WP-56, WP-57, WP-84 … WP-88 and part A);
the lead checked its key facts in the code. These decisions bind part B and override the Design where they differ.

- **R1. Part B becomes two PRs** (the Size line allows it).
  - **B1:** step 9 (native cards), step 10 (withdrawn native cards, R6 – R8), WP-56's queued `pv:dly` erasure (R9),
    N1 (R10) and N2 (R11). No migration.
  - **B2:** steps 11 and 12 — the operators' notices, `mo`, `notices:test-moderators`, `OwnerCabinetSwitchTest`, the
    docs. One additive migration (`is_photo` on `bot_notices`, a new file: `bot_notices` is on `main` and handed to the
    production track, so its create migration is not edited again). B2 is decided before its build.
  - Production works after each with the cabinet off.
- **R2. Card fields.** `ListingCardData` gains `origin` (`ListingOrigin`), `contactMode` (`?ContactMode`) and
  `requestStatus` (`?ContactRequestStatus`, the seeker's form `forSeeker()`). `fromDetails()` reads them from
  `ListingDetails` (`preview->origin`, `contactMode`, `contactRequest?->status`): the card source and
  `ListingOverlay::card()` already carry them, so there is no new read. Legacy fixtures get `legacy`, `null`, `null`;
  the four audited rows do not change.
- **R3. The text of a native card.** `NativeListingPresenter` leaves `summary` and `original.text` null and puts the
  owner's words in `owner.description`, so a native bot card shows no description today. When `origin` is native,
  `originalText` takes `owner.description` (the owner's own words are the listing's original, rendered as the quote);
  `summary` stays null. The description is masked already (DEC-52); a test writes a phone number into a native
  description and asserts that the card shows it masked.
- **R4. «Это риелтор» on a native card (DEC-86).** `ListingCardKeyboard::agentShown()` is true for `origin` native
  while `isOwner !== false`, whatever `ownerVerified` says. The `todo` of `ListingCardKeyboardTest` becomes a real test.
  The votes already reach `votes_agent` (`VoteRealtor` → `VoteService` → `HoldOwnerListingByVotes`); a feature test
  presses `ag:1` on a native card up to the threshold and asserts the hold and its `owner_check_results` row.
- **R5. «✉️ Связаться с хозяином»** (`card.contact_owner`). The last row: a `url` button
  `MiniAppUrl::startApp('c_<number>')` (the Mini App opens the request sheet from `c_<n>`, `lib/deeplinks/parse.ts`).
  - Shown when `origin` is native, `contactMode` is `request`, `hasPhone` is false and `requestStatus` is null or
    `expired`.
  - Absent with `pending`, `declined` or `cancelled`; with `given`, `📞 Показать номер` stands there (WP-53's
    `hasPhone` rule); absent for `phone` and `hidden`, on the `Rented` variant, on a withdrawn card, and when
    `startApp()` gives null (no Mini App address).
- **R6. Withdrawn native cards — one listener.** `App\Listeners\Notices\WithdrawNativeCards` handles
  `OwnerListingWithdrawn`, `OwnerListingRented` and `OwnerListingErased`. It only dispatches:

  | Event and reason | `ListingWithdrawn` cause |
  | ---------------- | ------------------------ |
  | `OwnerListingWithdrawn` `paused` | none |
  | `OwnerListingWithdrawn` `held`, `removed`; `OwnerListingRented` | `source` |
  | `OwnerListingWithdrawn` `withdrawn`; `OwnerListingErased` `erased`, `purged` | `takedown`, and `RepeatTakedownFanOut` five minutes later, as `delivery:withdraw` does |

  A listing that was never in the feed (a draft, a check hold at its first publish) has no sent cards: the fan-out
  finds none. `RecheckDeliveredListings` keeps skipping native numbers; this listener is their only path.
- **R7. The takedown mark is written in the transaction that makes the change**, not in the listener:
  `EditCardWithdrawn` skips `takedown` without a mark, so a mark lost with a listener would leave every card as it was.
  - `OwnerModeration::withdraw()` (and so `denyPhone()`), `OwnerListingEraser::erase()` and `OwnerRetention::purge()`
    (with `deleteStale()` when it deletes a numbered listing) upsert `listing_marks.taken_down_at` for the number
    through one helper, `App\Services\Listings\TakedownMarks::mark(list<int>)`, which `delivery:withdraw` uses too.
  - No mark is cleared here: a withdrawn listing never comes back (`release()` refuses `withdrawn_at`), and an erased
    or purged one no longer exists. `OwnerListingService::destroy()` deletes only drafts and rejected listings, which
    have no sent cards.
  - A mutation that drops the mark in each of the three places is caught by a test.
- **R8. Why an erasure and a purge take the takedown edit.** A `source` edit keeps the photo (`CardEditor` replaces
  only the caption), and a listing paused before its erasure raises no `removed`, so its sent cards would keep the
  owner's description and photo. The erasure paragraph of "Configuration, erasure, retention" promises they go; the
  takedown edit puts the placeholder in place of the photo and `card.withdrawn` in place of the text. Tests: a listed
  and a paused listing, each erased, leave no sent card with its description or photo.
- **R9. The bot's erasure runs in a job (WP-56 S8).**
  - `PrivacyDeleteCallback` on `dly` (its checks unchanged) forgets the conversation, dispatches
    `App\Jobs\Privacy\EraseUserFromBot` (user id, chat id, message id, locale) after the commit, and answers
    `SilentAnswer` with the message edited to `privacy.deleting` «Удаляем ваши данные…» without buttons.
  - The job: queue `default`, `ShouldBeEncrypted` (it carries the chat id), `ShouldBeUnique` by user id, `$tries` 3,
    backoff 10 and 60 seconds, `$timeout` 55 (the supervisor's is 60). It erases the user (`ErasureService::erase($user,
    'bot')`; a row already gone means an earlier attempt erased it), resets the chat's commands (a failure logged by
    class and ignored, as today), then edits the message to `privacy.deleted` in the captured locale through
    `TelegramBot`. Only this edit says the data is deleted.
  - `failed()` edits the message to `privacy.delete_failed` «Не получилось удалить данные. Отправьте /privacy и
    попробуйте ещё раз.», logs `bot.privacy.erase_failed` with the class only and counts
    `privacy_bot_erase_failed_total`.
  - Telescope ignores the job, as it ignores `App\Jobs\Notices`; no log line carries the chat id.
  - Between the press and the job the user is an ordinary user: `/start` and other updates are handled as today, and
    a second `dly` is the outdated alert (the conversation is gone). The handler stays `blockFree`.
  - Accepted: the queued job is the request. A job lost with Redis leaves «Удаляем…» and the data in place, and the
    user can ask again through `/privacy`; WP-47's journal is written by the erasure itself.
  - Tests: the press queues the job and does not say deleted; the job erases and edits to `privacy.deleted`; a
    failing erasure keeps the data and ends with `privacy.delete_failed`; a blocked user's press works; the chat id
    does not appear in the raw queued payload; `PrivacyDeleteTest` adapted.
- **R10. N1 — the arch guard first.** `tests/Arch/RequestDeleteRedactionTest.php` is widened before any other change of
  R10/R11: every delete form on `contact_requests`, `owner_listings` and `users` (a model's `delete` or `forceDelete`,
  a builder's `delete`, `DB::table(…)->delete()`, `truncate`, `DB::delete`, `DB::statement` and `DB::unprepared` naming
  the tables). Each path it finds is preceded by `OwnerNoticeRedactor::forRequests` or stands in the test's allow-list
  with its reason. Its first run's findings go into "As built": the research's "no other delete path" table is
  reported, not verified.
- **R11. N2 — one lock order.** Every writer locks `owner_listings` (by id) → `contact_requests` (by id) →
  `bot_notices` (by id).
  - The erasure locks the user's owner listings first (before `BotNoticeEraser`), then all the user's requests as
    owner or seeker in one ordered query; `OwnerNoticeRedactor::forRequests` locks notices in ascending id across its
    chunks. The deadlock retry of the erasure stays.
  - `ErasureService` counts a retried transaction (`erasure_transaction_retries_total`, a log line with the SQL state).
  - Two `concurrently()` Pgsql tests: two users with requests to each other's listings erased at once, and an erasure
    against `owner:purge` of the same listing. Each asserts that both finish and that no transaction was retried, and
    each must fail on today's lock order before the fix: the failing run is shown in "As built". A test that cannot
    fail on today's order is not added, and "As built" says so.
- **R12. Texts.** `card.contact_owner`, `privacy.deleting` and `privacy.delete_failed` are drafts in ru, uz and en,
  marked in `translation-status.json` (N16).

## Part B1 fix round decided by the lead (2026-12-13)

Two Claude reviews of the Codex build (`35328c32`): a security review (no High, five Medium) and a review against
R2 – R12 (one High: R11 unproven). The lead ran the two race tests: on the old lock order (`96bc28e9` plus the tests)
both fail — a retried erasure (attempts 2) and `owner:purge` aborted with `PersonalDataWriteFailed`; on the new code
they pass 23 of 24 runs, but their rendezvous matches only the old SQL, so on the new code nothing makes the two
transactions overlap. These decisions bind the fix round.

- **R13. «Не получилось удалить» only while the data is still there.** Whether the erasure happened is read from the
  user row: `EraseUserFromBot::failed()` edits the message to `privacy.deleted` when the row is gone (counting
  `privacy_bot_notify_failed_total` when the last edit itself failed) and to `privacy.delete_failed` only while the
  row exists (counting `privacy_bot_erase_failed_total`). A `429` on the final edit releases the job for Telegram's
  `retry_after` instead of failing the attempt. Test: the erasure commits, then the edit fails on every attempt (`429`,
  `5xx`, a transport error): the user never reads `privacy.delete_failed`, and the erase-failed counter stays 0.
- **R14. A second request while one runs.** The callback marks the erasure as running
  (`bot:privacy:erasing:<user id>`, five minutes, set only if absent) before it edits to `privacy.deleting`. When the
  mark is already there it answers the alert `privacy.delete_running` «Удаление уже идёт» and changes nothing; the
  message stays as it was. `uniqueFor` becomes 300 seconds (three attempts of 55 seconds with the backoffs fit).
  Test: two confirmed requests in a row queue one job, and the second message is not left at «Удаляем…».
- **R15. A sweep for native takedowns.** `delivery:sweep-native-takedowns`, hourly, `onOneServer`: card rows (not the
  digest) of native numbers whose `listing_marks.taken_down_at` is set and between ten minutes and seven days old, in
  state `sent`, `edited_withdrawn` or `edit_failed`, get `EditCardWithdrawn(…, 'takedown')` again through the pacer.
  This covers a fan-out lost at the commit (`WithdrawNativeCards` logs `delivery.native_withdrawal_*_failed` and
  goes on) and a photo that Telegram refused to replace twice (`edit_failed`). It logs the number of rows it
  dispatched and sets the gauge `native_takedown_unedited` (such rows older than an hour). Tests: a lost dispatch and
  an `edit_failed` row are edited by the sweep; a row of a legacy number, a digest row and a mark older than seven
  days are not.
- **R16. A native mark is never cleared.** `delivery:withdraw --restore` refuses, exits non-zero and changes nothing
  when any number of its set, aliases included, is native (`ListingNumber`). Test.
- **R17. The arch guard, wider.**
  - Add the forms the review found: `deleteQuietly`, `deleteOrFail`, `->each->delete()`, a delete on a cloned query
    (`(clone $q)->…->delete()`), a delete through a relation (`->user->delete()`, `->user()->delete()`),
    `DB::affectingStatement`, and a table with an alias (`contact_requests as …`). Each gets a dataset row of the
    guard's own probe test.
  - It scans `app/`, `routes/` and `database/` (not `database/migrations`).
  - A new test reads `config('erasure.tables')`: `bot_notices` before `contact_requests` before `owner_listings` before
    `users`, and those three use `custom`.
  - Accepted: "guarded" still means a redactor call earlier in the same function. Every delete path has its own feature
    test of the redaction.
- **R18. The race tests prove the new order.** The rendezvous moves to a step both orders reach: each erasure meets the
  other just before its first `contact_requests … for update` statement (`beforeExecuting`, any shape of the query),
  and the purge meets the erasure just before its first `contact_requests` lock. The lead runs them on the old order
  (they must fail) and on the new one (they must pass, repeatedly), and quotes both in "As built".
- **R19. `listing_marks` joins the lock order:** `owner_listings` → `listing_marks` → `contact_requests` →
  `bot_notices`.
  - `TakedownMarks::mark` runs right after the listing's lock, before the requests are read, in `withdraw()`, the
    eraser, `purge()` and `deleteStale()`.
  - `purge()` and `deleteStale()` run their transaction again on a deadlock (`40P01`) or a serialization failure
    (`40001`), up to three times, as the erasure does. One lost race no longer aborts the rest of an `owner:purge` run.
  - A third Pgsql race test: a user with a live vote on listing L and a request to it is erased while `owner:purge`
    purges L. It must fail on the B1 build (`35328c32`) and pass after the fix.
- **R20. Tests the review found missing.**
  - The retry counter: a SQLite test with a callback that throws SQLSTATE `40P01` once; the counter is 1 and the log
    line carries the state.
  - The `deleteStale` mark (a numbered listing).
  - `! $card->withdrawn` alone (`withdrawn: true` with `CardVariant::Default`).
  - R6's held-by-votes row and a text (non-photo) card.
  - One unit test of the job's settings: tries, backoff, timeout, `uniqueId()`, `uniqueFor` and `ShouldBeEncrypted`.
- **R21. Small fixes.** In `lang/ru/bot.php` the `// spec —` marker goes back to the key it described, and the three
  new drafts get their own draft marker as the catalogue header requires.
- **R22. Accepted and recorded, not fixed in B1.**
  - The erasure's request lock is unbounded for a busy owner (bounded only by the listing and request limits).
  - A worker killed after the erasure's commit but during its after-commit steps leaves those steps undone. The retry
    sees no user; `ErasureService` logs a failed step, not a kill.
  - «Это риелтор» on native bot cards widens the audience of WP-84's votes; operators decide every hold. A monitoring
    query for `votes_agent` holds later released goes into "Waiting".

## Part B1 second fix round decided by the lead (2026-12-13)

A second security review of the fix round (`c2103d07..9ec88802`): no High. Closed: M1, M3, M5, L1; closed with
residues: M2, M4, L2. Three new Medium: F1 (a lock-out after a real failure), F2 (`failed()` starts with a database
read), F3 (the sweep re-sends what can never succeed, and queues copies during a pause). These decisions bind the
second round.

- **R23. The running mark carries a token (F1).**
  - `BotUserState::startErasure()` stores a random token (a cache lock with an owner) and returns it, or null when a
    mark is live. The job carries the token.
  - `failed()` releases the mark only while the user still exists and the mark still holds that token, so a newer
    request's mark is never cleared. A successful erasure clears it with the user's other keys.
  - Tests: after a failure, `/privacy` → «Удалить» queues a new job at once; a late `failed()` of an old job leaves a
    newer mark alone.
- **R24. `failed()` survives an unreadable database (F2).** It reads the user row inside a try. An answer it cannot
  read counts as "not confirmed": it logs `bot.privacy.erase_failed`, counts `privacy_bot_erase_failed_total`, and
  edits the message to `privacy.delete_failed`. Asking again is harmless: the erasure is idempotent. Test with the
  read throwing.
- **R25. Bounded waits (F5, F6).**
  - A `429` on the last edit releases the job for at most 120 seconds.
  - `uniqueFor` is 290 seconds, shorter than the mark's 300, so the unique lock never outlives the mark.
- **R26. The sweep stops trying (F3).** No change to WP-57's states.
  - It does nothing while `DeliveryPause` is on, and logs that it skipped.
  - It dispatches one copy at most three times in all. A cache counter `delivery:native-sweep:<copy id>` lives eight
    days, longer than the seven-day window.
  - `native_takedown_unedited` counts only rows still `sent` or `edited_withdrawn` an hour after the mark: those a
    lost fan-out left, which can be alerted on. A second gauge, `native_takedown_edit_failed`, counts the
    `edit_failed` rows and is informational.
  - Tests: no dispatch during a pause; a copy dispatched three times across runs is not dispatched a fourth; the gauges.
- **R27. The mark keeps its first time (F4).** `TakedownMarks::mark` inserts a missing row and sets `taken_down_at`
  only where it is null, so a later purge, erasure or replay does not restart the sweep's window or lose the time of
  the takedown. Test.
- **R28. `owner:purge` goes on after one listing fails (F9).**
  - A retried transaction of `purge()` or `deleteStale()` is counted (`owner_retention_retries_total`) and logged with
    its SQL state.
  - `run()` catches the failure of one listing after its retries, logs the listing's ledger hash and the SQL state,
    goes on with the rest, and counts it. `owner:purge` then exits non-zero.
  - Test: one listing failing three times does not stop the others, and the command exits non-zero.
- **R29. The arch guard's dataset grows (F7).**
  - Forms the regex can catch: `->delete($id)`, `->limit(…)->delete()` and `->where(function …)->delete()` on a
    tracked variable, `forceDeleteQuietly()`, `DB::select('DELETE …')`, and `DB::table((new ContactRequest)->getTable())`.
  - Accepted: a model returned by a helper and then deleted.
- **R30. Recorded, not fixed.**
  - F8: a native takedown cannot be undone (`--restore` refuses it, R16). A restore path for an operator's mistake
    (refused for an erased, purged or owner-withdrawn listing, a second operator, an audit row) is decided with
    WP-70's contest channel; it goes into "Waiting".
  - F10: the erasure holds its own listings' marks for the whole transaction. Accepted, as R22's lock bound.

## Part B2 decided by the lead (2026-12-13)

Part B2 is steps 11 and 12: the operators' notices, the `mo` button, `notices:test-moderators` and the switch test. A
Codex read-only pass checked the lead's draft against B1's head (`639ea18f`). The Design above ("The operators'
notice", the `owner_*` rows of the notice table, `mo` in the handler registry) binds where these decisions are silent.

- **S1. Recipients.** `owner.moderator_ids` keeps its parsing (WP-84). A new resolver reads it at dispatch, drops a
  non-positive id and a repeat, and maps each id to the HOMI user with that `telegram_user_id` for whom
  `App\Services\Radar\ChatReachability::canWrite()` is true. An id without one gets no notice; the ids that miss are
  counted (`notice_moderator_unreachable_total`) and logged once per dispatch as a count only (N2), never by id or
  position. An empty list sends nothing and logs nothing.
- **S2. Occasions, as the Design says.** No new event field.
  - `owner_published` `first` and `owner_held`: the Tashkent hour `YmdH` of the event.
  - `owner_published` `released`: `r` and that hour. A release always sends a fresh notice with a live «Снять»,
    including after an operator's `hdy` removed the last button in the same hour. This departs from the Design's "a
    `first` and a `released` within one clock hour give one notice": releases are rare and deliberate.
  - `owner_edited`: the hourly rule with the delayed next-hour notice, through `RequestBurst`'s hour helper.
    `resumed` with non-empty `fields` dispatches `owner_edited`, never `owner_published`.
  - `owner_hold_reminder`: the hold's `held_at` in UTC as `YmdHis`.
- **S3. Rendering at send time.** A `ModerationNoticeRenderer` serves the four `owner_*` kinds of `SendBotNotice`.
  The subject of an `owner_*` row is the owner listing's ULID.
  - It reads the listing when the job runs. A notice whose listing no longer fits it is not sent, and its claim row
    is deleted, so a later event of the same occasion can claim the key. `SendBotNotice` claims with `insertOrIgnore`
    on `(kind, subject, occasion, user_id)`, so a kept `failed` row would swallow that later notice. It is counted
    `bot_notice_total{kind, result="stale"}`. A notice is stale when:
    - the listing is missing, erased, purged or withdrawn;
    - for `owner_published` and `owner_edited`, the listing is not `active`;
    - for `owner_held`, it is not held;
    - for `owner_hold_reminder`, it is not held with that `held_at`.
  - `owner_edited` names the changed groups. Each `OwnerListingEdited`, and each `resumed`, adds `photos` or
    `description` to a cache set `notices:edited:<listing ULID>:<occasion>` (three hours), where `<occasion>` is the
    hour of the notice the change dispatches. A change that finds the hour's notice claimed schedules the next hour's
    notice and writes the next hour's set. The renderer reads its own occasion's set and without it says only
    «изменено».
  - `owner_held` shows the listing's latest `owner_check_results` row: signals and counts only.
  - Every notice uses the masked description (`PhoneMasker`) and the caption limit of `CaptionLimiter::fit(…, 1024)`.
    It never carries the owner's number, Telegram id or name, nor the point.
- **S4. The photo.**
  - **Source and size.** The cover is the private original at position 1 (`OwnerOriginals`), for every photo kind,
    because a held listing has no public copies. A new public method beside `PublicPhotoWriter`'s pipeline returns an
    in-memory JPEG: at most 1280 px, metadata stripped (no EXIF, no GPS).
  - **Upload.** `sendPhoto` multipart (`TelegramBot::sendPhoto($params, $files)`).
  - **No photo.** A listing without a cover, and `owner_hold_reminder`, send text.
  - **Refused photo.** A `400` that refuses the photo itself is definite: use CardSender's list of photo-refusal
    descriptions. The pacer allows one creation call per attempt, so the text goes in a new attempt:
    - the job writes `failure = 'photo_refused'` on the row, which stays `claimed`, and releases itself once;
    - an attempt that finds its row `claimed` with that failure sends text once and clears the failure;
    - any other `claimed` row found by a retry keeps the at-most-once rule and ends `unknown`.
  - **Uncertain outcomes.** Every other outcome follows `SendBotNotice`'s at-most-once rules: an unclear outcome ends
    `unknown` and is never sent again.
  - **Migration.** A new additive migration adds `bot_notices.is_photo` (boolean, default false), set when the photo
    was sent.
  - **Test.** The uploaded bytes carry no EXIF or GPS and measure at most 1280 px.
- **S5. Redaction of operators' copies.**
  - **Tombstones in the same transaction, after `contact_requests`.** Every `sent` or `unknown` `owner_*` row of the
    listing becomes an `erasing` tombstone. The cause is `Erased`, or `Pruned` for a purge. B1's lock order holds:
    owner_listings → listing_marks → contact_requests → bot_notices. Never next to `TakedownMarks::mark()`, which runs
    before `contact_requests`.
    - **Purge and withdrawal:** a new `OwnerNoticeRedactor::forListing($listingId, $cause)`, called right after the
      listing's `forRequests()` in `OwnerRetention::purge()`, and at the end of `OwnerModeration::withdraw()`'s
      transaction, after any request work.
    - **The erasure:** the `bot_notices` step (`BotNoticeEraser`). It selects the `owner_*` rows by subject, the ULIDs
      of the erased owner's listings, and never in `OwnerListingEraser`, which runs before the `contact_requests`
      step.
    - **After commit:** `EraseBotNotice` is dispatched; `notices:sweep-erasing` retries a lost one.
    - **Tests:** the registry-order test checks the new step's place, and `ErasureLockOrderRaceTest` gets a case: an
      operator who has a request on the listing is erased while the listing is purged.
  - **The edit.** `EraseBotNotice` edits an `owner_*` copy to `moderation.erased` without buttons:
    - **Photo copy:** `editMessageMedia` with `PhotoRegistry`'s `withdrawn` placeholder, as `CardEditor` does (the
      cached `file_id`, then the upload). A caption-only edit is not success: the row stays `erasing` for the sweep.
    - **Text copy:** `editMessageText`.
    - `MessageNotFound` and `MessageCantBeEdited` end it, as for requests.
  - **Late send.** After sending an `owner_*` notice, the job checks the listing again. If it was withdrawn, erased or
    purged meanwhile, the row becomes a tombstone at once. This widens the `RequestNew` late-send path.
  - **No pruning.** `owner_*` rows are not pruned by age while their listing exists and is not purged.
- **S6. `mo`.** `App\Telegram\Handlers\Moderation\ModerationCallback` is registered for
  `k1:mo:<listing ULID>:hd|hdy|hdn`, with `rq` as the sample.
  - **Who may press.** `IncomingUpdate::fromId()` must be in the normalised `owner.moderator_ids` at the press. Holding
    the message proves nothing. Anyone else gets only the generic answer, and nothing is edited.
  - **The confirmation.** `hd` replaces the keyboard with «Да, снять» (`hdy`) and «Отмена» (`hdn`); `hdn` restores it.
  - **The hold.** `hdy` calls `OwnerModeration::hold($listing, OwnerHoldReason::Moderator, $by)`. `$by` names the
    operator by the HOMI user id in the format of the other `by` values, never by the Telegram id. It answers
    «Снято с ленты», removes the pressed copy's keyboard and counts `moderation_hold_total`.
  - **A press that finds the listing already held or gone** answers «Уже на проверке» or «Объявление удалено» and
    removes that copy's keyboard. Other operators' copies keep their buttons until pressed.
  - **The log.** `OwnerModeration::record()` stops logging `by`. The audit row keeps it.
- **S7. `notices:test-moderators`.** It sends `moderation.test` directly through `TelegramBot`, outside the ledger, to
  every resolved id. It prints one line per 1-based position: `sent`, `no HOMI user or chat closed: the operator must
  press Start`, or `refused`. It exits 1 when the list is empty or any position is not `sent`. Nothing is logged by id.
- **S8. `OwnerCabinetSwitchTest` (step 12).** It covers:
  - switch off: refused writes, with delivery and answering on existing listings, `/reference`, `/start owner_new`
    and pause, rent and remove still open;
  - switch on with an allow-list, a listed and an unlisted user;
  - switch on with no allow-list;
  - `owner.public=false`.

  Resume checks only `owner.enabled`, as built; record it in the docs.
- **S9. Docs.** `telegram-webhook.md` gets the `mo` row and its rules, the `notices:test-moderators` section, the
  moderation metrics (`notice_moderator_unreachable_total`, `moderation_hold_total`) and the switch-on procedure.
- **S10. Texts.** `moderation.*` and the button texts are drafts in ru, uz and en, and are entered in
  `translation-status.json` (N16).
- **S11. Tests (step 11).**
  - Required sequences:
    - `first`, then a hold by the checks before the send, then `released` in the same hour: the operators get the
      release notice with «Снять»;
    - `hdy` by the only operator, then `owner:release` in the same hour: a new notice with «Снять».
  - `ModerationNoticeTest` and `ModerationCallbackTest`.
  - Three moderation transcripts.
  - A leak test: no owner number, Telegram id, name or point in the text, caption, logs or job payloads of any `owner_*`
    notice.

## Part B2 fix round decided by the lead (2026-12-13)

Two reviews of the build (`7f6c1660..9edf90f7`) ran. The security review found no High and one Medium (M1). The
spec review found every S-item built, but two tests weak in a way that matters: a leak test that cannot fail, and a
Pgsql case broken by the lead's gate fix. These decisions bind the round.

- **T1. An erased operator's own copies are redacted, not deleted (M1).**
  - The lead's narrowing in `9edf90f7` is reverted. In the erasure, `OwnerNoticeRedactor` also tombstones every
    `sent`, `unknown` or `erasing` moderation copy whose recipient is the erased user, with cause `Erased`. Those rows
    are already locked in the sorted set through `alsoLockNoticesFor`, so the lock order is unchanged.
  - Tests:
    - B1's `NoticeRedactionTest` case "…when the owner erases first" changes only in the `owner_published` row: it
      becomes a tombstone, so the deleted count is 0.
    - A new test: erase an operator who holds a `sent` copy, and the copy is edited to `moderation.erased`.
    - The Pgsql case (`ErasureLockOrderRaceTest`) keeps asserting `ERASING`.
- **T2. Leak tests that can fail.**
  - Every negated multi-needle `toContain` in the B2 tests becomes one `not->toContain` per needle.
  - `NoticeLeakTest` (Design test 10) gains the `owner_*` scenarios. Its checks cover:
    - text and caption;
    - logs;
    - job payloads;
    - `failed_jobs`;
    - `telescope_entries`;
    - `bot_notices`.
- **T3. Every release sends (L3).** The release occasion is `r` and the Tashkent `YmdHis` of the event. Test: two
  releases in one hour give two notices.
- **T4. The cabinet switch fails closed (L1).**
  - `owner.enabled` is true only for a value that `filter_var(…, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)` reads
    as true. `off`, `no`, `0`, a blank and garbage all give false.
  - Tests: the env parsing, and `owner.enabled=false` with the user on the allow-list still answers `403`.
- **T5. A cover that cannot be read sends text (L2).** `moderationCover()` catches a missing original, a read error
  and a decode error. It returns null, so the notice goes as text, and counts `moderation_cover_failed_total`. Test: a
  corrupt original sends the text and claims once.
- **T6. A tombstone with nothing to edit is dropped quietly (L4).** `EraseBotNotice` deletes a moderation tombstone
  that has no `message_id` and whose `redaction_started_at` is more than an hour old, without counting
  `notice_redaction_gave_up_total`. A send still in flight fills the message id within that hour. Test.
- **T7. One masking helper (L7).** `RequestMessageRenderer::safe()` moves into a shared helper: Cf, Co and Cs
  characters stripped, runs of seven or more digits masked, then `PhoneMasker`. `ModerationNoticeRenderer` uses it.
  Test: a number hidden with zero-width characters does not reach the caption.
- **T8. `notices:test-moderators` says what it read (L6).** It first prints how many ids are configured; an empty
  list prints a line naming `OWNER_MODERATOR_IDS` and exits 1.
- **T9. A lock that looks unused is named (I1).** `OwnerModeration::withdraw()`'s discarded
  `OwnerRetention::requestIds()` call becomes a named lock of the listing's requests, with a PHPDoc line saying it
  keeps `contact_requests` before `bot_notices`.
- **T10. The tests the spec review found missing.** Each of these must fail when its line is removed:
  - no `owner_held` while the listing is not held;
  - the pre-send check of a withdrawn or purged listing;
  - no `owner_published` or `owner_edited` for a listing that is not `active`;
  - the redactor queues `EraseBotNotice` after commit;
  - `moderation_hold_total`;
  - `notice_moderator_unreachable_total`;
  - an `owner_held` for `check_agent` is sent and asserted.

  In `OwnerCabinetSwitchTest`:
  - while switched off, `/start owner_new` sends exactly what the switch-off path sends, and the test counts every
    call;
  - `POST /listings/{n}/contact-request` stays open through HTTP;
  - an unlisted user on `phone-request` and on `publish` gets `403 owner_disabled`;
  - a malformed `OWNER_CABINET_ALLOWED_IDS` refuses everyone.

  In `ModerationCallbackTest`:
  - an operator removed from the config after the notice was sent is refused;
  - `hdy` on a purged listing answers `erased`.
- **T11. Docs.** `telegram-webhook.md` gets:
  - offboarding an operator: change the key, `config:cache`, `horizon:terminate` (L5);
  - T6's quiet drop of a moderation tombstone with nothing to edit;
  - `moderation_cover_failed_total`.
- **T12. Accepted as built.** None of these needs a change:
  - `owner_held` shows `hold_reason` with the check row's counts;
  - `recordErasing` also fills an `erasing` row and keeps an `Erased` cause;
  - request-copy edits send an explicit empty `reply_markup`;
  - `deleteStale()` also redacts;
  - the reminder carries the title, description and photo count, no more than `owner_held`.

## Design

The specification of the named package is authoritative for names. If it differs, use its name and do not create a
second service.

### What comes from where

| Need | Package | Call expected |
| ---- | ------- | ------------- |
| Request events | WP-85, "Events" | `ContactRequested`, `RequestAnswered` (action), `RequestDeclined` (reason), `RequestsCancelledByRent` (request ids), `RequestExpired`; ids only |
| The owner's answers | WP-85, "The owner's answers" | the answer service: `answer(User $owner, string $requestId, action)` with `give`, `decline`, `reason_found`, `reason_agent`, `undo`, `late`; `RequestAnswerClosed`; the flags `can_undo`, `can_reason`, `can_late` |
| A request | WP-85, "Tables" | the request model: seeker, owner (empty for a relayed request, WP-87), listing number, `who`, `people`, `move_in`, `message`, the first name, status, reason |
| Owner listing events, moderation | WP-84, "Statuses and their effects", "Moderation" | `OwnerListingPublished` (`first`, `released`, or `resumed` with `fields`: the groups changed while the owner had it paused), `OwnerListingHeld {listing, reason}` (the checks or the votes: `check_agent`, `votes_agent`, `votes_fraud`, `votes_rented`), `OwnerListingEdited {listing, fields}`, `OwnerListingWithdrawn` (reason `paused`, `held`, `removed`, `withdrawn`), `OwnerListingRented`, `OwnerListingErased {listing, number, reason erased \| purged}`; the evidence of a hold in `owner_check_results`; the hold of the moderation service with reason `moderator` and `by`, which writes its audit row; `config('owner.moderator_ids')` |
| Pacing, incident pause, withdrawn edits | WP-57 | `TelegramPacer`, `App\Jobs\Middleware\PaceTelegramSends`, `DeliveryPause`, queue `notifications`, `App\Events\Listings\ListingWithdrawn(int $number, string $cause)` |
| Cards | WP-53 | `ListingCardData`, `ListingCardRenderer`, `ListingCardKeyboard`, `OpenListingByNumber`, the `ct` handler of «📞 Показать номер» |
| Mini App links | WP-52, WP-88 | `MiniAppUrl::home()`, `MiniAppUrl::listing()`, `MiniAppUrl::startApp()` |
| Rows of a list | WP-52, WP-54 | `ListingTitleLine`; the row format of the starter list |
| Reachability, quiet hours | WP-45, WP-52, WP-40 | `ChatReachability::canWrite()`, `markBlocked()`; `QuietWindow` |
| Similar listings | WP-42, WP-86 | `ListingSource::feed()` through `SourceManager` (the merged feed) |
| Erasure, retention | WP-47 | `config/erasure.php`, `config/retention.php` |
| The neutral photo placeholder | WP-51, WP-57 | the placeholder of the asset registry that a `takedown` edit uses (`editMessageMedia`) |

### Notices — how a cabinet message leaves the bot

The radar outbox of WP-46 is not used: it is unique per user and listing, checks a radar's eligibility and groups
items into digests, none of which fits several request messages about one listing to one person. These messages use
WP-57's pattern for sends that are not outbox items (WP-57, "Pacer"): paced jobs on `notifications`.

Table `bot_notices`: `id` (ULID); `kind` (string 32); `subject` (char 26: the request's or the owner listing's
ULID); `occasion` (string 10, default empty: the clock hour `YYYYMMDDHH` in Asia/Tashkent for the kinds that may
repeat for one subject — `request_more` and the `owner_*` kinds); `chat_id` (bigint); `user_id` (nullable foreign key
to `users`, cascade: the recipient when he is a HOMI user); `status` (string 16: `claimed`, `sent`, `failed`);
`fail_reason` (string 32, nullable); `message_id` (bigint, nullable); `claimed_at`, `sent_at` (`timestampTz`,
nullable); timestamps. Unique (`kind`, `subject`, `occasion`, `chat_id`); index (`sent_at`). Model
`App\Models\BotNotice` with a factory. No text column: a message is rendered at send time
from its subject and never stored.

- `App\Services\Notices\NoticeDispatcher::dispatch(string $kind, string $subject, int $chatId, ?int $userId,
  string $occasion = '', ?CarbonImmutable $at = null)` queues `App\Jobs\Notices\SendBotNotice` (queue
  `notifications`, middleware `PaceTelegramSends`, `tries` 5, `retryUntil` 6 hours, unique per kind, subject, occasion
  and chat until processing starts; `$at` delays it). The job carries those values only.
- `SendBotNotice::handle()`:
  1. Claim: `insertOrIgnore` of the row as `claimed`. A row that is `sent` → done. A `claimed` row younger than five
     minutes → `release(60)`. An older `claimed` row → counted as `notice_unknown_total` and not sent again (a send
     whose answer was lost is never repeated, as WP-57's `delivery:reconcile`).
  2. Hydrate the subject now. Gone (erased) → the row is deleted, done. Its state no longer fits the kind (a
     `request_new` for a request answered meanwhile in the Mini App) → `failed` with `stale`, nothing sent.
  3. Render (below); inside the recipient's quiet window (`QuietWindow` of WP-40) the message is sent with
     `disable_notification: true`; it is never held.
  4. Send through `TelegramBot` (WP-50); the pacer, `429`, `403` and `5xx` handling of `PaceTelegramSends` apply; a
     transient failure deletes the claim before the job is released, so the retry can claim again.
  5. `sent`, `message_id`, `sent_at`.
- `App\Jobs\Notices\EditBotNotice` (same queue and middleware) re-renders a sent notice from the current state of its
  subject: «message is not modified» is success; «message can't be edited» or «message to edit not found» is logged
  as a count and dropped.
- `DeliveryPause` of WP-57 stops these sends too (the middleware releases them).
- `App\Jobs\Notices\EraseBotNotice` (same queue and middleware) carries a chat id, a message id and the kind only:
  it edits a sent message to its erased text with no buttons (a photo message: `editMessageMedia` to the neutral
  placeholder), for content whose subject is being erased ("Configuration, erasure, retention").
- Logs and metrics carry the kind, the subject's id and counts — never a text, a first name, a message or a number:
  `bot_notice_total{kind, result}`, `notice_unknown_total`, `moderation_hold_total`.
- These jobs carry ids only, and Telescope does not record the Bot API calls (WP-88, "Observability"; `25` §5 gate
  5); `NoticeLeakTest` checks `telescope_entries` too.

### The messages

Every text below is a new catalogue key of HOMI in `lang/{ru,uz,en}/bot.php`, marked in
`tests/Fixtures/Bot/translation-status.json` "HOMI text, not observed in legacy (BOT-087 … BOT-090 `UNVERIFIED`,
Q-BOT-048), pending the product owner's approval". Russian drafts; `<title>` is `ListingTitleLine` of WP-52 (for
example «2-комн. квартира · Юнусабад · $600»), every value is escaped (WP-51).

| Kind | Raised by | To | Text | Buttons |
| ---- | --------- | -- | ---- | ------- |
| `request_new` | `ContactRequested`, a request with an owner, at most `notices.request_burst` (5) per listing in a clock hour | the owner | `requests.owner.new`: «📩 Отклик на квартиру <title>» / «Имя в Telegram: <имя> · <кто> · <N чел., when more than 1> · въезд: <когда>» (without a name: «Без имени · …») / ««<сообщение>»» | `[Дать номер][Не подходит]` (`k1:rq:<id>:gv`, `…:dc`) |
| `request_more` | a `ContactRequested` of a listing beyond the burst in a clock hour; one per listing and hour, sent at the end of that hour | the owner | `requests.owner.more`: «📩 Ещё N откликов на квартиру <title> — в «Отклики»» (N counted at send time) | `[📱 Открыть «Отклики»]` (`web_app`, `MiniAppUrl::home()`) |
| `request_given` | `RequestAnswered` with `give` | the seeker | `requests.seeker.given`: «✅ Хозяин готов поговорить: <title>. Номер — по кнопке ниже.» | `[📞 Показать номер]` (`k1:cd:<n>:ct`, WP-53) / `[📱 Открыть в приложении]` (`web_app`, `MiniAppUrl::listing(n)`) |
| `request_soft_refusal` | `RequestDeclined` | the seeker | `requests.seeker.soft_refusal`: «Хозяин квартиры <title> пока не готов дать номер. Посмотрите похожие:» and up to three rows `<n>. <title>`; without any, `requests.seeker.soft_refusal_none` «Хозяин квартиры <title> пока не готов дать номер. Новые квартиры — в приложении.» | number buttons `k1:ln:<n>:n` (WP-53's `OpenListingByNumber`, one row) / `[📱 Открыть приложение]` (`MiniAppUrl::home()`) |
| `request_flat_let` | `RequestsCancelledByRent` | each seeker of the ids | `requests.seeker.flat_let`: «Квартиру <title> уже сдали. Другие — в приложении.» | `[📱 Открыть приложение]` |
| `request_expired` | `RequestExpired` | the seeker | `requests.seeker.expired`: «Хозяин квартиры <title> не ответил вовремя. Можно откликнуться ещё раз.» (one new request after `expired`, DEV-060) | `[✉️ Откликнуться ещё раз]` (`url`, `MiniAppUrl::startApp('c_<n>')`) |
| `owner_published` | `OwnerListingPublished` `first` or `released`: the first publication and the return of a held listing to the feed | each id of `owner.moderator_ids` | `moderation.published`: «🆕 Объявление хозяина №<n>: <title>» / the masked description / «Фото: N»; as a photo message with the cover when there is one | `[📱 Открыть]` (`web_app`, `MiniAppUrl::listing(n)`) / `[Снять]` (`k1:mo:<ulid>:hd`) |
| `owner_edited` | `OwnerListingEdited` of an `active` listing with `photos` or `description`, or `OwnerListingPublished` `resumed` with non-empty `fields`, at most one per listing per `notices.edit_interval_minutes` (60); later changes of that hour fold into it | each id of `owner.moderator_ids` | `moderation.edited`: «✏️ Объявление №<n> изменено: фото / описание» / the masked description; as a photo message with the cover | as `owner_published` |
| `owner_held` | `OwnerListingHeld` with `check_agent`, `votes_agent`, `votes_fraud` or `votes_rented` | each id of `owner.moderator_ids` | `moderation.held_review`: «⏸ Объявление №<n> на проверке: <причина>» / the counts of `owner_check_results` (for example «номер в объявлениях о 3 разных квартирах», «жалобы «Это риелтор»: вес 3,5 от 3 человек») / the masked description / «Решение: owner:release, owner:withdraw или owner:deny-phone»; as a photo message with the cover sent from the private original (the public copies are deleted at the hold, WP-84) | none: the decision is a console command |
| `owner_hold_reminder` | `OwnerHoldOverdue` (DEC-83): a hold of the checks or the votes still undecided after `owner.holds.remind_after_hours` (24) | each id of `owner.moderator_ids` | `moderation.hold_reminder`: «⏰ Объявление №<n> ждёт решения с <дата и время>: <причина>» / «Решение: owner:release, owner:withdraw или owner:deny-phone»; a text message, no photo | none |

- The soft refusal is the same whatever reason the owner chose (BR-API-181; SCR-058's text says «человеку ответим
  одинаково мягко»). An `agent` answer is a decline for the seeker (BR-APP-098, legacy).
- The seeker's first name is escaped (WP-51) and always follows «Имя в Telegram:», so a name cannot pose as a text of
  HOMI.
- The burst counts the listing's requests created in the current clock hour (Asia/Tashkent; WP-85's table). From the
  sixth on, a request gets no `request_new`; `request_more` (subject the listing's ULID, occasion the hour) is
  dispatched once, delayed to the end of the hour, and at send time counts the listing's requests of that hour beyond
  the burst that are still `pending`; none → `failed` with `stale`, nothing sent. `DeliveryPause` holds it like every
  notice.
- Similar listings: `ListingSource::feed()` in the seeker's context with the declined listing's city, `rent_long`, its
  type and rooms, `price_min` and `price_max` at ± 20 % of its USD price, `sort = new`, limit 10; the declined number,
  the seeker's hidden numbers and blocked authors are left out by the overlay; the first three remain. A source that
  is down gives the `…_none` text, never a delay.
- A request without an owner in HOMI (relayed, WP-87) gets no `request_new`; its seeker messages are the same.
- The owner's message follows every answer, from the bot or from the Mini App: on `RequestAnswered` the job
  `EditBotNotice` re-renders `request_new` with the status line of SCR-058 and the buttons the flags allow:

| State (WP-85) | Status line | Buttons |
| ------------- | ----------- | ------- |
| `pending` | none | `[Дать номер][Не подходит]` |
| `given`, `can_undo` | «Номер дали» | `[Отменить]` (`ud`) |
| `given`, `can_late` | «Номер дали» | `[Оказался риелтором]` (`lt`) |
| `declined`, `can_reason` | «Не подошло» / «Почему не подошло? Можно не отвечать — человеку ответим одинаково мягко.» | `[Уже договорился][Похоже на риелтора]` (`rf`, `ra`) / `[Отменить]` while `can_undo` |
| `declined` with a reason | «Не подошло» / «Причина: уже договорились с другим.» for `found` | `[Отменить]` while `can_undo` |
| `agent` | «Отмечен как риелтор» or «Номер дали · оказался риелтором» | none |
| `expired`, `cancelled` | «Без ответа», «Квартира сдана» | none |

  The labels are the Mini App's own texts of SCR-058 (`own.give`, `own.decline`, `own.why*`, `own.undo*`,
  `own.req.*`), reused in the bot by HOMI's choice; the legacy bot's own labels were never observed. A window that
  closes (`can_undo` after ten minutes, `can_late` after seven days) is not edited away at that moment: a press after
  it gets the alert below and the message is re-rendered.
- An `undo` of a `give` edits the seeker's `request_given` message to `requests.seeker.given_undone` «Хозяин отменил
  ответ — номера пока нет.» without buttons; a later disclosure would answer `contact_unavailable` anyway (WP-85).

### Callbacks

Registered with WP-51's codec and listed in its registry and in `docs/infrastructure/telegram-webhook.md`:

| Action | Data | Handler and rules |
| ------ | ---- | ----------------- |
| `rq` | `k1:rq:<request ULID>:<gv, dc, rf, ra, ud or lt>` (at most 35 bytes) | `App\Telegram\Handlers\Requests\RequestAnswerCallback`: the request is found through the presser's own owner listings, so a forged or another owner's id gets the stale alert of WP-51 (SEC-REQ-011, SEC-REQ-014); the action maps to `give`, `decline`, `reason_found`, `reason_agent`, `undo`, `late` of WP-85's answer service; success → a silent answer and the edit of the pressed message; `RequestAnswerClosed` → the alert `requests.answer_closed` «Этот ответ уже нельзя изменить» and the message re-rendered; a write counts against the per-user limits of WP-51 (SEC-REQ-027) |
| `mo` | `k1:mo:<owner listing ULID>:<hd, hdy or hdn>` (at most 36 bytes) | `App\Telegram\Handlers\Moderation\ModerationCallback`, on the `owner_published` and `owner_edited` notices: only for a presser whose `from.id` is in `owner.moderator_ids`, read at the press (else the stale alert); `hd` → the keyboard `[🗑 Да, снять][✖️ Отмена]` (`danger` style on the first); `hdy` → WP-84's hold with reason `moderator` and `by` = the presser's Telegram id (its audit row is WP-84's), then the notice reads `moderation.held` «Снято с публикации» with the time and no buttons; a listing already held or withdrawn → the same text; `hdn` → the first keyboard again. «Снять» only holds, which `owner:release` reverses; releasing, withdrawing and denying stay console commands (`16` SEC-REQ-046) |

The seeker's «📞 Показать номер» is WP-53's `ct` action: for a `request`-mode listing `hasPhone` is `true` only for
the seeker whose request is `given` (WP-85's overlay), so the button works for him and is the stale-button case for
anyone else (WP-53, section 12).

### Cards of native listings and «Связаться с хозяином» (WP-53)

- `ListingCardData` gains `origin` (`legacy`, `native`), `contactMode` (`phone`, `request`, `hidden` or `null`) and
  `requestStatus` (the viewer's request in the seeker form, or `null`), read from the card of WP-80.
- `ListingCardKeyboard`:
  - «Это риелтор» (BTN-041) stays on a native card (DEC-86): the card's author is the owner's phone author
    (WP-80), WP-53's visibility rule of `bot.dev010` does not hide it on a card whose `origin` is `native` although
    such a card is `ownerVerified`, and its votes reach the hold of WP-84 (`votes_agent`) for the operators.
  - A new last row `card.contact_owner` «✉️ Связаться с хозяином» — a `url` button `MiniAppUrl::startApp('c_<n>')`,
    which opens the request sheet of WP-83 — when `contactMode` is `request`, `hasPhone` is `false` and
    `requestStatus` is `null` or `expired`. With a `pending`, `declined` or `cancelled` request the row is absent;
    with `given` the row `📞 Показать номер` takes its place (WP-53's rule on `hasPhone`). `hidden` (a legacy
    `gate` listing while the relay is off, DEC-75) has no row.
  - «🔗 Открыть оригинал» and «📢 Канал» are absent for a native listing because it has no channel (WP-53's existing
    rules).
- Photos come from the card's addresses, WP-84's public copies `owner/<token>/<n>.jpg?v=<version>` (`<token>` new
  for every version, no listing number in the path); «📷 Ещё N фото» works as for any card. The stub's native entries
  carry the demo marker on the stub driver (WP-53).
- The four audited rows keep their layout; the new row is last, as `📞 Показать номер` is.

### Sent cards of a native listing that left the feed (WP-57)

`App\Listeners\Notices\WithdrawNativeCards` on WP-84's events dispatches WP-57's `ListingWithdrawn`:

| WP-84 event and reason | `ListingWithdrawn` cause | Why |
| ---------------------- | ------------------------ | --- |
| `OwnerListingWithdrawn` `paused` | none | the owner may resume it; a press on a sent card reads the current state (WP-53) |
| `OwnerListingWithdrawn` `held` | `source` | out of the feed by the operators or the votes; it may come back, but an edited card is never reverted (WP-57); its public photo copies are deleted at once (WP-84). A listing the check holds at its first publish was never in the feed and has no sent cards |
| `OwnerListingWithdrawn` `removed`, `OwnerListingRented` | `source` | out for good |
| `OwnerListingWithdrawn` `withdrawn` | `takedown` | by the operators (`owner:withdraw`, `owner:deny-phone`; votes only hold, WP-84): the photo is replaced and the text removed (WP-57, BR-BOT-092) |

WP-57 then edits every sent copy to «🚫 Объявление снято» and deletes the unsent outbox rows of that number.

### The operators' notice (DEC-73, item 10)

- On `OwnerListingPublished` with `first` or `released` — the first publication and the return of a held listing to the
  feed after `owner:release`: one `owner_published` notice per id of `owner.moderator_ids` (read at dispatch; empty:
  none), occasion the hour of the event, so a `first` and a `released` of one listing within one clock hour give one
  notice. A resume from `paused` (`resumed`) is not a publication and sends no `owner_published`; when its `fields`
  are not empty — the owner changed the photos or the description while the listing was paused (WP-84) — it sends
  `owner_edited` for those fields under the hourly rule below (integrator default 25).
- Edits of a published listing are live (DEC-80). A change of its photos or description (`OwnerListingEdited` with
  `photos` or `description`) sends `owner_edited` at most once per listing per hour (`notices.edit_interval_minutes`,
  60): the first change of an hour sends at once (occasion that hour); a change that finds the hour's notice already
  claimed dispatches the next hour's notice, delayed to the start of that hour, so every change is shown to the
  operators by a notice rendered after it. Other fields (price, contact mode, status) are not announced.
- On `OwnerListingHeld` (the checks or the votes; an operator's hold raises none, WP-84): one `owner_held` notice
  per id (occasion the hour of the event), with the reason and the counts WP-84 wrote into `owner_check_results`
  (signals and counts only — never a key, a number or a voter). The operators decide with `owner:release`,
  `owner:withdraw` or `owner:deny-phone` (WP-84); the owner sees «На проверке» and is never told that he was marked
  (WP-81).
- On `OwnerHoldOverdue` (DEC-83; WP-84's `owner:remind-holds`, once per hold of the checks or the votes after 24 h):
  one `owner_hold_reminder` notice per id, occasion the hold's `held_at`, with the reason and the time of the hold;
  nothing is released, and the reminder carries no more than the `owner_held` notice did.
- Every notice holds the number, the title line, the masked description (`PhoneMasker`), the photo count and the
  cover. It never holds the owner's number, Telegram id or name, nor the true point (SEC-REQ-051, SEC-REQ-052).
- «Снять» holds the listing (WP-84); releasing it stays a command, `owner:release` with `--by` and `--reason`.
- When the listing is withdrawn, purged or erased with its owner, every sent `owner_*` notice is edited by
  `EraseBotNotice` to `moderation.erased` «Объявление удалено» without buttons, its photo replaced by the neutral
  placeholder.

### Switching the cabinet on (DEC-81)

Until here `config('owner.enabled')` (WP-80) is off on staging and production: what it refuses is listed once in
WP-80 (creating a draft, asking for the phone, publishing, resuming a paused listing and every content edit answer
`403 owner_disabled`; every way down stays open); `GET /reference` says `owner_enabled: false`, and the Mini App shows
no group «Сдаю квартиру» to a user without owner listings (WP-82). Per environment, staging first:

1. The gates of `25` §5, one line each:

   | Gate | Staging (staff accounts, DEC-88) | Production |
   | ---- | -------------------------------- | ---------- |
   | 1 — the legal basis (Q-SEC-021) and the privacy texts, with the consent text (DEC-87) | not required (DEC-88), provided that `OWNER_CABINET_ALLOWED_IDS` lists only the test accounts (WP-84), each staff member whose real number is shared agrees in writing that it is stored, and every test account is erased with «Удалить мои данные» at the end of the run, recorded in the PR | closed: the product owner's written go; the texts of WP-56, WP-61 and WP-70 and the consent text of WP-81 and WP-83 approved by the lawyer and no longer "pending legal review" (DEC-87); `OWNER_CABINET_ALLOWED_IDS` blank |
   | 2 — the operator's answers (points 14 – 21) | not required: they block WP-87 only | not required |
   | 3 — the bot can confirm a phone and deliver requests | WP-88 and this package deployed | the same, and their staging checklists passed |
   | 4 — infrastructure | PostGIS in `homi_staging_db` (present, `docs/infrastructure/deployment.md:139`); boundaries loaded (`geo:load-boundaries`, WP-84); `owner/` of the public disk served by the CDN host; `SHOWN_POINT_SECRET` and `OWNER_MODERATOR_IDS` set; the operators started the bot | the same on production, PostGIS in `homi_db` with its own go (`docs/infrastructure/deployment.md:140`) |
   | 5 — no number in the observability tools | required: the leak protections of WP-84 and WP-88 deployed (Telescope hides the phone, `init_data` and contact fields; the masking cast; the exception reporter without bindings or messages that carry the number), and Telescope records none of the cabinet's requests and jobs with values; whether `TELESCOPE_RECORD_ALL` changes on the servers is the production track's question | the same |
   | 6 — hardening and a way to contest | a team contact in the rejection, hold and privacy texts | WP-70 merged and deployed; a working contest channel: the support bot of WP-59 (DEC-56) or another contact named in the rejection, hold and privacy texts |
   | 7 — the disclosure quota | not required | DEC-19's soft and hard thresholds and Q-API-085's daily cap are numbers in the production env, not blank |

   Gates 5 – 7 are `25` §5 gates 5 – 7 (integrator defaults, listed for the reviewer); that gate 5 holds on staging
   first is DEC-88.

2. Until WP-70's `security:check` covers it, the production track checks by hand, names only: `SHOWN_POINT_SECRET` at
   least 32 bytes, `OWNER_MODERATOR_IDS` not empty, Telescope reduced as gate 5 says or off, `CONTACT_SOFT_LIMIT` and
   `CONTACT_HARD_LIMIT` set (production), `OWNER_CABINET_ALLOWED_IDS` set on staging and blank on production. Then it
   sets `OWNER_CABINET_ENABLED=true` in the server env and restarts Horizon: php-fpm reads the env on every request, so
   the API follows at once; the Horizon workers, which run the bot's handlers and these jobs, read it only at start
   (`docs/infrastructure/deployment.md:60`).
3. Check: `GET /api/v1/reference` answers `owner_enabled: true`; the Mini App shows «Сдаю квартиру» once its cached
   reference data has expired (WP-22); `/start owner_new` sends its button (WP-88); `php artisan
   notices:test-moderators` sends `moderation.test` «Проверка: сюда будут приходить объявления хозяев HOMI» to each id
   of `OWNER_MODERATOR_IDS` (directly through `TelegramBot`, outside the ledger), and the person behind each id confirms
   it reached him; a mistyped id that belongs to another user would otherwise receive every new listing.
4. Run the passes inside Telegram that waited for the switch: the checklists of WP-81, WP-82 and WP-83 with the switch
   on, then WP-88's, then this package's.
5. Production: steps 2 – 4 again, only after every production cell of step 1 is closed; the date and the gates are
   recorded in the PR and in the go record of WP-71.

Going back is the same key unset and a Horizon restart: creating, asking for the phone, publishing, resuming and
editing are refused again (WP-80); published listings stay in the feed until their owners take them down; removing,
pausing, «Сдано» and answering requests keep working (an owner with listings still reaches «Мои объявления»,
«Отклики» and the owner panel, WP-82), and the bot keeps delivering requests and answers for the listings that exist
(DEC-81; the owner's reach of «Мои объявления» confirmed by the developer on 2026-11-20, the rest the plan's
reading, listed for the reviewer). To take every native listing out of public answers at once,
`OWNER_LISTINGS_PUBLIC=false` (WP-86) is the lever, apart from this switch.

### Configuration, erasure, retention

- `backend/config/owner.php` (WP-80), added keys: `notices.similar_count` (3), `notices.similar_price_band` (0.2),
  `notices.retention_days` (90), `notices.request_burst` (5), `notices.edit_interval_minutes` (60).
- `config/erasure.php` of WP-47: `bot_notices` — strategy `delete` by `user_id`. Before WP-85's entry for
  `contact_requests`, a `custom` entry `App\Services\Notices\SeekerNoticeEraser`: while the seeker's requests still
  exist, it queues `EraseBotNotice` for every sent `request_new` about them, which becomes `requests.owner.erased`
  «Отклик удалён по просьбе пользователя» without the name, the message or buttons, and deletes those rows. The notices
  to an operator have no `user_id`: when WP-84 withdraws, purges or erases an owner listing (`OwnerListingWithdrawn`
  `withdrawn`, `OwnerListingErased`), `SendModerationNotice` edits every sent `owner_*` notice of it ("The operators'
  notice"); the rows then go by retention.
- `config/retention.php`: `bot_notices` — `notices.retention_days` after `sent_at`, pruned by `model:prune` (the
  model is `Prunable`); `RetentionRegistryTest` of WP-47 fails without it.
- A sent message stays in the recipient's chat (Telegram messages are not deleted), but its erased content does not:
  the edits above remove names, messages, descriptions and covers; a press on it after the request was erased gets
  the stale alert. An edit that Telegram refuses is counted and dropped; the privacy texts say that sent messages are
  edited, not deleted (WP-56, WP-61).

## Files

All paths under `backend/` unless they start with `docs/`.

- `app/Services/Notices/{NoticeDispatcher,NoticeRenderer,SimilarListings,SeekerNoticeEraser}.php`
- `app/Jobs/Notices/{SendBotNotice,EditBotNotice,EraseBotNotice}.php`
- `app/Console/Commands/Notices/TestModeratorsCommand.php` (`notices:test-moderators`)
- `app/Listeners/Notices/{SendRequestNotices,FollowOwnerAnswer,SendModerationNotice,WithdrawNativeCards}.php`
- `app/Telegram/Handlers/Requests/RequestAnswerCallback.php`, `app/Telegram/Handlers/Moderation/ModerationCallback.php`
- `app/Telegram/Rendering/{RequestMessageRenderer,ModerationNoticeRenderer}.php`
- `app/Models/BotNotice.php`, `database/factories/BotNoticeFactory.php`,
  `database/migrations/<date>_create_bot_notices_table.php`
- Changed: `app/Telegram/Rendering/{ListingCardData,ListingCardDataFactory}.php`,
  `app/Telegram/Keyboards/ListingCardKeyboard.php` (WP-53), `app/Providers/TelegramServiceProvider.php` (actions `rq`,
  `mo`), `config/owner.php`, `config/erasure.php`, `config/retention.php`. The listeners under `app/Listeners` are
  discovered by Laravel, as `App\Listeners\RecordSourceFlagChange` is today; registering them again would run them
  twice
- `lang/{ru,uz,en}/bot.php`; `tests/Fixtures/Bot/translation-status.json`
- `tests/Feature/Notices/{SendBotNoticeTest,RequestNoticesTest,RequestBurstTest,OwnerMessageFollowsTest,SoftRefusalTest,ModerationNoticeTest,WithdrawNativeCardsTest,NoticeErasureTest,OwnerCabinetSwitchTest,NoticeLeakTest}.php`
- `tests/Feature/Bot/{RequestAnswerCallbackTest,ModerationCallbackTest,NativeCardKeyboardTest}.php`
- `tests/Unit/Notices/{NoticeRendererTest,SimilarListingsTest}.php`
- `tests/Fixtures/Bot/transcripts/{request-new,request-give,request-decline-reason,request-undo,request-late,request-closed,request-given-seeker,soft-refusal,flat-let,request-expired,moderation-hold,moderation-held-review,moderation-edited,native-card}.json`
- `docs/infrastructure/telegram-webhook.md` (the actions, the notices, the switch-on); `docs/api/README.md` unchanged

## Steps

Generators always with `--no-interaction`; tests first inside each step; Pint after every PHP edit.

Part A.

1. Read WP-85 ("Events", "The owner's answers"), WP-84 ("Statuses and their effects", "Moderation"), WP-57 ("Pacer",
   "Withdrawn listings") and WP-53 ("Keyboard", section 12); write into "Handoff" every name that differs from "What
   comes from where".
2. The migration, `BotNotice`, `NoticeDispatcher`, `SendBotNotice`, `EditBotNotice`, `EraseBotNotice`;
   `SendBotNoticeTest` (claim, stale, gone, quiet hours, `403`, `429`, a lost answer never resent, occasions).
3. `RequestMessageRenderer`, `NoticeRenderer` in three languages; `NoticeRendererTest`.
4. `SendRequestNotices` (the five request events) with the burst and `request_more`; `RequestNoticesTest`,
   `RequestBurstTest`; transcripts `request-new`, `request-given-seeker`, `flat-let`, `request-expired`.
5. `RequestAnswerCallback` and `FollowOwnerAnswer` (the edit after every answer, from the bot or the Mini App);
   `RequestAnswerCallbackTest`, `OwnerMessageFollowsTest`; transcripts `request-give`, `request-decline-reason`,
   `request-undo`, `request-late`, `request-closed`.
6. `SimilarListings` and the soft refusal; `SimilarListingsTest`, `SoftRefusalTest`; transcript `soft-refusal`.
7. The erasure and retention entries, `SeekerNoticeEraser`; `NoticeErasureTest`, `NoticeLeakTest`.
8. `make ci-backend`; PR A; deploy with the cabinet off.

Part B.

9. `ListingCardData` and `ListingCardKeyboard`: `origin`, `contactMode`, `requestStatus`, «Связаться с хозяином»;
   `NativeCardKeyboardTest`; transcript `native-card`.
10. `WithdrawNativeCards`; `WithdrawNativeCardsTest` with WP-57's `WithdrawnCardEditTest` green.
11. `SendModerationNotice` (publications, edits, holds, the hold reminder, the erased edit), `ModerationCallback`,
    `ModerationNoticeRenderer`, `notices:test-moderators`; `ModerationNoticeTest`, `ModerationCallbackTest`;
    transcripts `moderation-hold`, `moderation-held-review`, `moderation-edited`.
12. `OwnerCabinetSwitchTest`; the registry rows and the switch-on section of `docs/infrastructure/telegram-webhook.md`;
    `make ci-backend`; review by the `security-reviewer` agent (names and numbers in messages, the operators'
    button, the switch); PR B; deploy.
13. The procedure of "Switching the cabinet on" on staging (DEC-88), the checklist below with test accounts; the
    production switch-on stays the production track's step after the gates.

## Behaviour to reproduce

Owned: BOT-087 … BOT-090 (the bot's side of the requests) and the operators' notice of DEC-73. None was ever observed
in legacy (`04` §5); the rows below are closed by this specification.

| # | Scenario | What the user sees | Rules, questions |
| - | -------- | ------------------ | ---------------- |
| 1 | A seeker sends a request on a native listing (BOT-087) | the owner gets «📩 Отклик на квартиру…» with «Имя в Telegram: …», who, how many, the move-in and the message, and `[Дать номер][Не подходит]`; «Отклики придут в бот. Ответить можно там или в «Мои объявления»» holds; from the sixth request on one listing in an hour, one «Ещё N откликов…» at the hour's end | BR-API-180, BR-APP-090; Q-BOT-048 |
| 2 | The owner presses «Дать номер» in the bot or in the Mini App (BOT-088) | the owner's message reads «Номер дали» with «Отменить» for ten minutes, then «Оказался риелтором» for seven days; the seeker gets «✅ Хозяин готов поговорить…» with «📞 Показать номер», which shows the number only after the press | BR-API-181, BR-API-187; DEC-52 |
| 3 | «Не подходит», then a reason or none (BOT-089) | the owner's message offers «Уже договорился» / «Похоже на риелтора» and «Отменить»; ten minutes later the seeker gets the soft refusal with up to three similar listings — the same whatever reason | BR-API-181; item 13; Q-API-075 |
| 4 | «Отменить» within ten minutes | the previous answer returns (`pending` today); no soft refusal is sent; a `given` seeker's message loses its button | BR-API-181 |
| 5 | «Похоже на риелтора» or «Оказался риелтором» | the seeker is marked and can no longer write to this owner's flats (WP-85); the seeker sees a decline | BR-API-181, BR-APP-098 |
| 6 | The owner marks the flat «Сдано» (BOT-090) | every seeker still waiting gets «Квартиру … уже сдали…»; their requests are `cancelled` | BR-API-176 |
| 7 | Nobody answers in time | the seeker gets «Хозяин квартиры … не ответил вовремя…» with «Откликнуться ещё раз» (DEV-060) | BR-API-186; Q-API-075 |
| 8 | A press after a window closed, or on a request changed meanwhile | the alert «Этот ответ уже нельзя изменить»; the message shows the current state | BR-APP-090 |
| 9 | A bot card of a native listing in `request` mode | «Это риелтор» as on any card; the last row «✉️ Связаться с хозяином» opens the request sheet in the Mini App | DEC-77, DEC-52 |
| 10 | A native listing is removed, let, held or withdrawn | its sent cards become «🚫 Объявление снято»; a paused one keeps them | BR-API-176, BR-API-177, BR-BOT-092 |
| 11 | An owner publishes a listing, or the operators release a held one | each operator gets «🆕 Объявление хозяина №…» with «Снять»; «Снять» → «Да, снять» → the listing is held and leaves the feed; the owner cannot resume it | DEC-73; BR-API-177 |
| 12 | The owner changes the photos or the description of a published listing | each operator gets «✏️ Объявление №… изменено…» with «Снять», at most once an hour per listing | DEC-73, DEC-80 |
| 13 | The realtor check or the votes hold a listing | each operator gets «⏸ Объявление №… на проверке…» with the reason and the counts; the owner sees «На проверке» and is not told he was marked | DEC-77; `16` SEC-REQ-045 |
| 14 | The cabinet is switched off | rows 1 – 10 keep working for the listings that exist; owners publish and edit nothing (WP-80) | DEC-81 |

Edge cases:

- A request arrives while the owner blocked the bot: the notice fails as `chat_unreachable`; the request stays in
  «Отклики» of the Mini App.
- The seeker blocked the bot between the request and the answer: his notices fail the same way; the answer stands.
- Two operators press «Да, снять» at once: one hold, both notices read «Снято с публикации».
- The owner answers in the Mini App before the `request_new` notice was sent: the notice is `stale` and not sent; the
  owner sees the request in «Отклики».
- No message of this package carries a phone number, the seeker's message text to anyone but the owner, or a name to
  anyone but the owner.
- A seeker erases his data: the owner's sent «📩 Отклик…» messages become «Отклик удалён по просьбе пользователя».
  An owner listing is withdrawn, purged or erased: the operators' notices become «Объявление удалено» without the
  cover.
- An id of `OWNER_MODERATOR_IDS` belongs to a user who never started the bot: its notices fail as
  `chat_unreachable`; `notices:test-moderators` shows it before the switch-on.

## Tests

Conversation tests use the runner of WP-51; the Bot API through `FakeBotApi` of WP-50; requests, owner listings and
users from the factories of WP-84 and WP-85; the cabinet switch on (`phpunit.xml`, WP-80) unless a case says
otherwise; time frozen with `travelTo` in Asia/Tashkent. After every case a scan of the Bot API calls, the job
payloads and the log records finds no digit run of the owner's synthetic number (`+998000000081`).

| # | Test | Cases |
| - | ---- | ----- |
| 1 | `SendBotNoticeTest` | one dispatch → one send and a `sent` row; the same dispatch twice → one send; the same kind and subject in two occasions → two sends; a `claimed` row older than five minutes → not resent, counted; a gone subject → row deleted, nothing sent; a `stale` subject → nothing sent; inside quiet hours → `disable_notification: true`; `429` → released for `retry_after`, sent once afterwards; `403` → `markBlocked`, `failed`; `delivery:pause on` → released |
| 2 | `RequestNoticesTest` | `ContactRequested` → `request_new` to the owner with the first name and the answers escaped; a relayed request (no owner) → nothing to an owner; `give` → `request_given` to the seeker with `k1:cd:<n>:ct`; `RequestDeclined` → the soft refusal; `RequestsCancelledByRent` with three ids → three notices; `RequestExpired` → the expiry notice with the `c_<n>` link; a first name with bidi and zero-width characters is shown escaped after «Имя в Telegram:» |
| 2a | `RequestBurstTest` | six requests on one listing in a clock hour → five `request_new` and one `request_more` at the hour's end with N = 1; the sixth answered before the hour's end → `request_more` `stale`, nothing sent; the next hour starts a new burst |
| 3 | `RequestAnswerCallbackTest` | each of `gv`, `dc`, `rf`, `ra`, `ud`, `lt` → WP-85's action and the edited message; another owner's request id → the stale alert, nothing changed; a press after the undo window → the alert and the re-rendered message; the per-user limit counts the writes |
| 4 | `OwnerMessageFollowsTest` | an answer given through `POST /owner/requests/{id}/answer` edits the owner's bot message; an undo of a `give` edits the seeker's message to «Хозяин отменил ответ…»; «message is not modified» is success |
| 5 | `SoftRefusalTest`, `SimilarListingsTest` | three similar listings from the merged feed, without the declined number and the seeker's hidden ones; none → the `…_none` text; the source down → the `…_none` text at once; an `agent` answer sends the same refusal |
| 6 | `NativeCardKeyboardTest` | a native card: «Это риелтор» as WP-53 gives it, and also with `bot.dev010` on (DEC-86); «Связаться с хозяином» with `startapp=c_<n>` for no request and for `expired`; absent for `pending`, `declined`, `cancelled`; `📞 Показать номер` instead for `given`; a legacy `hidden` listing → no row; an `ag` press on a native card → WP-44's vote on the owner's phone author key |
| 7 | `WithdrawNativeCardsTest` | `paused` → no `ListingWithdrawn`; `held` (by «Снять» and by votes), `removed`, rented → cause `source`; `withdrawn` → `takedown`; WP-57 then edits the sent copies |
| 8 | `ModerationNoticeTest`, `ModerationCallbackTest` | a first publication → one notice per moderator id, as a photo with the cover; a release of a held listing → one `owner_published` again; a resume from `paused` → no `owner_published`, and with `fields` `photos` → one `owner_edited` under the hourly rule, without a change → none; empty ids → none; a photo change of an active listing → one `owner_edited`, a second change in the same hour → one more notice at the start of the next hour, a third in that hour → no third; a price change → none; `OwnerListingHeld` with `check_agent` and with `votes_agent` → one `owner_held` per id with the reason and the counts, no key, number or voter; `moderator` → no `owner_held`; `OwnerHoldOverdue` → one `owner_hold_reminder` per id, a second dispatch for the same hold → none (DEC-83); a withdrawn, purged or erased listing → every sent notice edited to «Объявление удалено» with the placeholder; `notices:test-moderators` → one message per id; no notice holds a number, a Telegram id of the owner or the true point; `hd` → the confirm keyboard; `hdy` → WP-84's hold with reason `moderator` and the presser's id; a presser outside the list → the stale alert, nothing held; two presses → one hold |
| 9 | `OwnerCabinetSwitchTest` | switch off: `POST /owner/listings` → `403 owner_disabled`, `GET /reference` `owner_enabled: false`, `/start owner_new` → welcome only, a request on an existing listing is still delivered and answerable, `PUT …/status` with `paused`, `rented` and `removed` still works (WP-80's list); switch on: the reverse |
| 9a | `NoticeErasureTest` | the erasure of a seeker with two sent `request_new` → both edited to «Отклик удалён…» without name, message or buttons before his requests go, and his own `bot_notices` rows deleted |
| 10 | `NoticeLeakTest` | after every scenario of tests 2 – 9a: no first name, message text or number in the logs, `failed_jobs`, the Horizon payloads, `bot_notices` or `telescope_entries` (Telescope on with the configuration of WP-84 and WP-88) |
| 11 | Transcripts | the fourteen files of "Files" in ru; `request-new`, `request-given-seeker` and `soft-refusal` also in uz and en |

## Acceptance checklist

Run in ru, uz and en on the staging bot with `OWNER_CABINET_ENABLED=true` (DEC-88) after gate 5 holds on staging,
`OWNER_CABINET_ALLOWED_IDS` set to the test accounts, a test owner, a test seeker and an operator's test account; the
staff whose real numbers are shared agree in writing, and every test account is erased at the end of the run (the
erasure recorded in the PR); attach screenshots to the PR. The texts are HOMI's and wait for the product owner's
approval; the checks are about behaviour, not about parity with legacy.

- [ ] The gates of `25` §5, gates 5 – 7 included, are listed in the PR with their state on staging and on
      production (the table of "Switching the cabinet on").
- [ ] `notices:test-moderators` reached every id of `OWNER_MODERATOR_IDS`, each confirmed by the person behind it.
- [ ] `OWNER_CABINET_ENABLED=true` was set on staging with a Horizon restart; `GET /reference` answers `owner_enabled:
      true`; the Mini App shows «Сдаю квартиру».
- [ ] A test owner publishes a listing; the operator's account gets the notice with the cover and «Снять». A change
      of its photos gets «✏️ Объявление … изменено» once in the hour.
- [ ] A test listing held by the check or by votes reaches the operator as «⏸ … на проверке» with the counts;
      `owner:release` brings it back and announces it again; the owner saw «На проверке» only.
- [ ] A test hold left undecided for a day reaches the operator once more as «⏰ … ждёт решения», and the listing
      stays held until `owner:release` (DEC-83).
- [ ] A test seeker sends a request; the owner gets it in the bot with «Имя в Telegram: …» and the answers.
- [ ] Once WP-87 is merged and its switch is on with the operator's test account: the outcome of a relayed request
      reaches the seeker in this package's messages (moved here from WP-87's checklist).
- [ ] «Дать номер» in the bot: the seeker gets «✅ Хозяин готов поговорить…»; «📞 Показать номер» shows the number
      only after the press; another account pressing a forwarded copy gets no number.
- [ ] «Дать номер» in the Mini App instead: the owner's bot message follows it.
- [ ] «Не подходит» with and without a reason: ten minutes later the seeker gets the soft refusal with similar
      listings; «Отменить» inside the ten minutes sends nothing.
- [ ] «Оказался риелтором» after a give marks the seeker; his next request on this owner's flats is refused.
- [ ] «Сдано» tells the waiting seeker that the flat is let; a request left unanswered past the expiry tells the seeker
      and offers «Откликнуться ещё раз».
- [ ] A bot card of the native listing shows «Это риелтор» as any card (DEC-86) and opens the request sheet from
      «Связаться с хозяином».
- [ ] «Снять» → «Да, снять» holds the listing: it leaves the feed, its sent cards read «Объявление снято», and the
      owner cannot resume it.
- [ ] No message in any chat holds a phone number unasked; the seeker's message text reached the owner only.
- [ ] With the switch off again, publishing is refused, the owner can still pause, mark «Сдано» and remove the test
      listing, and its requests are still delivered.
- [ ] After the run the production track's scan of `telescope_entries`, the Laravel log and `failed_jobs` on staging
      finds no test number and no test first name (`16` SEC-REQ-051, SEC-REQ-053).
- [ ] Tests of this package and of WP-53, WP-57, WP-85 are green; `make ci-backend` is green; the security review
      is recorded in the PR.
- [ ] Production: the switch-on is recorded only after the gates are closed, by the production track, with the
      product owner's go; the checks above are repeated there with real accounts the product owner names.

## As built (part A, 2026-12-13)

### How it was built

1. **Research.** A Codex research run (8.5 minutes) compared this specification with the code as built. The lead
   then wrote decisions N1–N16.
2. **Build.** Codex built steps 1–7 in 29 minutes.
3. **Reviews.** Two Claude agents reviewed the build:
   - security review: no High finding; two Medium findings (the seeker's texts left in the owner's chat after
     retention and after erasure) and six Low findings;
   - spec review: one High finding (a `401` failed every notice for good), three Medium findings and test gaps.
4. **Decisions.** From both reviews the lead wrote decisions P1–P16.
5. **Fix round.** Codex built the fix round in 24 minutes.
6. **Lead's work.**
   - Merged `main` with WP-57 part B (#219).
   - Ran the gate and the mutations.
   - Added one test: another user's press on a seeker's «📞 Показать номер» discloses nothing.

### Checks on the final tree

- `php artisan test --compact`: 9 433 tests; 9 284 passed, 149 skipped, 0 failed.
- PostgreSQL (`--testsuite=Pgsql --fail-on-skipped`): 116 of 116, including `Notices/NoticeClaimTest`.
- PHPStan: 0 errors. `pint --test` and `npm run check`: passed.
- `openapi:check`: exit 0. The API contract is unchanged.

### Mutations

The lead ran 16 mutations; 15 are caught.

| # | Mutation | Caught by |
| - | -------- | --------- |
| 1 | A `401` is recorded as `failed` | `SendBotNoticeTest` |
| 2 | A `5xx` drops the claim, so the notice would be sent again | `SendBotNoticeTest` (error) |
| 3 | A stale claim never becomes `unknown` | `SendBotNoticeTest` (2) |
| 4 | An answer without a `message_id` counts as sent | `SendBotNoticeTest` |
| 5 | Quiet hours are ignored | `SendBotNoticeTest` |
| 6 | The burst has no limit | `RequestBurstTest` (2) |
| 7 | `request_more` counts answered requests too | `RequestBurstTest` |
| 8 | The seeker's line breaks are kept | `NoticeRendererTest` |
| 9 | Erasure deletes the tombstone instead of keeping it | `NoticeErasureTest` and others (4) |
| 10 | Retention prunes the owner's copies by age | `NoticeErasureTest` (error) |
| 11 | There is no cap of three `request_given` messages | `RequestGivenContactTest` |
| 12 | A give in the same second is not refreshed | `RequestGivenContactTest`, `NoticeLeakTest` (5) |
| 13 | A press does not promote an `unknown` row | `RequestAnswerCallbackTest` (2) |
| 14 | An undone request still discloses | `RequestGivenContactTest` |
| 15 | `finish()` runs outside `PersonalWrites` | 31 tests |
| 16 | `CardCallback` does not bind the request to the presser | not caught: an equivalent mutant |

Mutant 16 changes nothing a user can see. The card's `hasPhone` is computed for each viewer, and
`NativeContact::forCaller()` checks the presser's own request, so a stranger is refused at both. The added test
pins down that behaviour.

### Second and third fix rounds

- **Review of the first fix round.** A `security-reviewer` read it (`0dc285f2..225563bf`). It found no High finding
  and two Medium findings, both confirmed by the lead in the code:
  - `owner:purge` deleted requests before their owner copies were redacted;
  - the owner's erasure destroyed pending tombstones.
- **Second fix round.** The lead wrote P17–P21. Codex was out of credits, so `executor` built them.
  - The lead added a test that an erasure is never turned into a retention redaction (P17).
  - Mutations X1–X10: all 10 caught, X4 only after that test.
- **Review of the second round.** A `security-reviewer` read it (`0d418de8..b05f0aff`). It found no High or Medium
  finding; M1, M2, L1, L2 and L3 are closed. Six new Low findings:
  - **Fixed by the lead (third round):**
    - **N3.** A departed owner's redaction uses the bot's default locale, not `app.locale`.
    - **N4.** `EraseBotNotice` deletes the row only if its cause is unchanged since it read it, so a cause flipped
      mid-edit gets its own edit. No test: the fake Bot API has no hook in the middle of a call.
    - **N5.** A late send into an erasure dispatches with the row's pacing key.
    - **N6.** The sweep also gives up an `erasing` row without a start time after 30 days.
    - Tests for N3 and N6, each caught by its mutation.
  - **Left for part B:**
    - **N1.** The arch guard `tests/Arch/RequestDeleteRedactionTest.php` misses other delete forms: a model
      `->delete()`, `DB::delete`, a `users` delete. No such path exists today.
    - **N2.** Erasures of two users who requested each other's listings lock in opposite orders. Postgres aborts one
      side and `ErasureService` retries it; add a `concurrently()` Pgsql test.
    - **Disclosure.** An erased owner's chat id stays in `erasing` rows for up to 30 days. The receipt and the
      privacy text (WP-70) should say so.
    - **Alerts.** `notice_redaction_gave_up_total` above 0 on a day, and `erasing` rows older than 2 days.

### The migration

One additive migration, `2026_12_13_120000_create_bot_notices_table`. The production track approves it at deploy.

### Code of earlier packages changed

- WP-53: `CardCallback` and `ShowContact`. A `ct` button may carry a request id, and it then only discloses (P10).
- WP-85: `PruneRequestTexts` dispatches the edit of P5. `ContactRequestEraser` runs `SeekerNoticeEraser` (P16).
  `RequestAnswers` is unchanged.
- WP-86: `NativeListingSource::noticeSummary`.
- Shared files: `PersonalWrites::TABLES`, `TelescopeServiceProvider`, `MetricLabels`, `TelegramServiceProvider`,
  and `routes/console.php`, which gains `BotNotice` in `model:prune` and `notices:sweep-erasing`.

### Tests of earlier packages changed

- `TranscriptTest`: its list of transcripts.
- `ErasureServiceTest` and `RequestErasureTest`: their receipts gain `bot_notices` (P4).
- `txt-keys.json` and `translation-status.json`: the new texts.
- `tests/Support/Bot/Conversation.php`:
  - new helpers for notice scenes;
  - `expectEdit` takes a nullable text in its signature but still asserts it is not null (P14).

### Recorded, not fixed

- **P11.** A number the seeker got before an undo stays in his chat.
- **`unknown` rows.** They have no `message_id`, so they cannot be redacted.
- **Similar listings.** They come from the feed at send time. A listing hidden after that can still appear in a sent
  refusal.

### Waiting

1. **Production track.**
   - Approve the migration and deploy with the cabinet off.
   - The scheduler gains `notices:sweep-erasing`, daily at 05:20 Tashkent time.
   - Nothing is sent until requests exist, and they exist only for native listings.
2. **Product owner.** Approve the texts `requests.*` in ru, uz and en; all are drafts.
3. **Part B** of this package, decided before its build:
   - the native cards;
   - the native withdrawal bridge with the takedown mark;
   - the moderators' notices and `mo`;
   - `notices:test-moderators`;
   - WP-56's queued `pv:dly` erasure;
   - the switch-on.

## As built (part B1, 2026-12-13)

### How it was built

1. Gemini compared part B with the code as built (read-only); the lead checked its key facts in the code and wrote
   R1 – R12 (`96bc28e9`).
2. Codex built B1 (`35328c32`, 37 files); its report is "Part B1, build run (Codex)" under Handoff, with the R10
   guard's first run.
3. Two Claude reviews of the build: security (no High, five Medium) and against R2 – R12 (one High: R11 unproven).
   The lead wrote R13 – R22 (`c2103d07`); Codex built the fix round (`8e4e41b0`, "Part B1, fix round (Codex)").
4. The lead's own changes:
   - `9ec88802`: the race helper counted every `owner_listings … for update` of the purge as an attempt, but
     `OwnerPhotoService::forget()` locks the same row a second time inside the transaction, so it read a retry where
     there was none (the PostgreSQL log showed no deadlock of the purge). It now counts `TransactionBeginning`. Two
     processes faking the same disk emptied each other's directory (`FilesystemIterator` errors): the helper uses
     `Storage::persistentFake`.
   - `9d6efe29`: the retry of `purge()` and `deleteStale()` had no test (the mutation `attempts = 1` survived); a test
     on a connection of its own (RefreshDatabase keeps the default one inside a transaction, where the helper does not
     retry) covers `40P01`, `40001` and another failure.
   - `c9df9167`: the format of the `native-card` transcript.
5. A second security review of the fix round: no High; M1, M3, M5 and L1 closed, M2, M4 and L2 closed with residues;
   three new Medium (F1 – F3). The lead wrote R23 – R30 (`45c8f037`); Codex built the second round (`b6f909e2`,
   "Part B1, second fix round (Codex)").
6. A third, short security pass on the second round: no High or Medium. The lead fixed its Lows L1–L3: `failed()`
   frees the running mark whenever it holds a token (also when the user row cannot be read), logs and counts before
   it releases, and a release failure is only logged; the retention failure log carries the exception class and a
   12-character subject prefix, and `owner_retention_failed_total` counts failed listings. L4 (the sweep's counter
   is reset by the runbook's `cache:clear`; still bounded by the seven-day window) is accepted.

### Checks on the final tree

- `php artisan test --compact --parallel` (random `APP_KEY`): 9 549 tests, 9 398 passed, 151 skipped, 0 failed (on
  `b6f909e2`).
- `make test-pgsql` equivalent (`--testsuite=Pgsql --fail-on-skipped`, `homi_test`): 119 of 119 passed on `9ec88802` and
  again on `b6f909e2`.
- The three race tests (`tests/Pgsql/Privacy/ErasureLockOrderRaceTest.php`):
  - on the old lock order (`96bc28e9` with the final tests): tests 1 and 2 fail in 3 of 3 runs for the real reasons
    — an erasure transaction run again (attempts 2), and `owner:purge` aborted with `PersonalDataWriteFailed`;
  - on the B1 build (`35328c32`, the mark written after the requests): test 3 (a vote and a request against
    `owner:purge`) fails in 2 of 3 runs;
  - on the final code: 3 of 3 pass in 14 of 14 runs (6 before and 8 after the disk change of `9ec88802`).
- `phpstan analyse` 0 errors; `pint --test` passed; `npm run check` passed.

### Mutations

Each applied alone, the named tests run, the file restored.

| # | Mutation | Caught by |
| - | -------- | --------- |
| 1–3 | the mark dropped in `withdraw()`, the eraser, `purge()` (build round, the spec review re-ran them) | `WithdrawNativeCardsTest`, `RetentionTest` |
| 4 | the `paused` branch dispatches; `withdrawn` maps to `source` | `WithdrawNativeCardsTest` |
| 5 | R3: no description on a native card; R4: `agentShown` ignores `origin` | `NativeCardKeyboardTest`, `ListingCardKeyboardTest` |
| 6 | the job not encrypted; the Telescope entry removed; `seeker_id` dropped from the erasure's lock | `PrivacyDeleteTest`, `NoticeErasureTest` |
| Y1 | `failed()` treats the user as present | `EraseUserFromBotTest`, `PrivacyDeleteTest` |
| Y2 | a `429` on the last edit fails the attempt instead of releasing | `PrivacyDeleteTest` |
| Y3 | no running mark | `PrivacyDeleteTest` |
| Y4 – Y6 | the sweep without the native floor, without the seven-day bound, with digest rows | `WithdrawNativeCardsTest` |
| Y7 | `--restore` of a native number allowed | `TakedownTest` |
| Y8 | no retry counter | `ErasureHardeningTest` |
| Y9 | no mark in `deleteStale()` | `RetentionTest` |
| Y10 | the request row on a withdrawn card | `NativeCardKeyboardTest` |
| Y11 | the purge transaction not run again (survived the fix round; caught after `9d6efe29`) | `RetentionTest` |
| Y12 | `contact_requests` before `bot_notices` in the erasure registry | the registry-order test |
| Y13 | a third SQL state (`23505`) retried | `RetentionTest` |
| Z1 | `failed()` does not release the mark | `PrivacyDeleteTest` |
| Z2 | the release ignores the token | `PrivacyDeleteTest` |
| Z3 | an unreadable user row throws from `failed()` | `PrivacyDeleteTest` |
| Z4 | the `429` delay uncapped | `PrivacyDeleteTest` |
| Z5 | the sweep runs during a pause | `WithdrawNativeCardsTest` |
| Z6 | no limit of three dispatches (both checks removed; one alone is equivalent: the other holds) | `WithdrawNativeCardsTest` |
| Z7 | a later mark overwrites the first time | `WithdrawNativeCardsTest` |
| Z8 | a failing listing aborts `owner:purge` | `RetentionTest` |
| Z9 | `owner:purge` exits 0 after a failure | `RetentionTest` |
| Z10 | no retention retry counter | `RetentionTest` |
| Z11 | the alert gauge counts `edit_failed` rows | `WithdrawNativeCardsTest` |

### Code of earlier packages changed

- WP-56: `PrivacyDeleteCallback` queues the erasure (`EraseUserFromBot`), WP-56 S8 closed.
- WP-57: `delivery:withdraw` uses `TakedownMarks` and refuses `--restore` of a native number.
- WP-84: `OwnerModeration::withdraw()`, `OwnerRetention::purge()` / `deleteStale()` and `OwnerListingEraser` write the
  mark right after the listing lock; `purge()` and `deleteStale()` retry a deadlock.
- WP-89 part A: `SeekerNoticeEraser` folded into `BotNoticeEraser` (one ordered lock over both sides of the user's
  requests); part A's notice and erasure tests are unchanged and green.

### Recorded, not fixed (R22)

- The erasure's request lock is unbounded for a busy owner (bounded by the listing and request limits).
- A worker killed after the erasure's commit but during its after-commit steps leaves those steps undone.
- «Это риелтор» on native bot cards widens the audience of WP-84's votes.
- R30: a native takedown cannot be undone (F8; since 2026-12-24 `owner:restore` undoes an `owner:withdraw`, not a
  `delivery:withdraw`); the erasure holds its own listings' marks for its whole transaction (F10).
- The sweep's dispatch counter lives in the cache, so the runbook's `cache:clear` (which lifts a pause) resets it; the
  seven-day window still bounds the retries (third pass, L4).

### Waiting

1. Production track, at deploy: the hourly `delivery:sweep-native-takedowns` joins the scheduler; alerts on
   `native_takedown_unedited` > 0 for an hour, `delivery.native_withdrawal_*_failed`,
   `privacy_bot_erase_failed_total` and `erasure_transaction_retries_total` > 0 a day; a monitoring query for
   `votes_agent` holds later released (R22); `owner:purge` now exits non-zero when a listing fails, so its scheduler
   alert fires; `owner_retention_retries_total` and `owner_retention_failed_total` (> 0 alerts). No migration.
2. Product owner: the drafts `card.contact_owner`, `privacy.deleting`, `privacy.delete_failed`,
   `privacy.delete_running` in ru, uz and en.
3. Done 2026-12-24 for `owner:withdraw`: the restore path for an operator's mistaken native takedown (R30, F8),
   `owner:restore` ("Closeout"). A `delivery:withdraw` of a native number still has none.
4. Part B2 (steps 11 and 12), decided before its build.

## As built (part B2, 2026-12-13)

### How it was built

1. **Decisions.** Codex checked the lead's draft against B1's head (read-only). The lead wrote S1–S11 (`d60ecbbb`),
   then corrected four of them before the build (`7f6c1660`):
   - the lock order of the tombstones, after `contact_requests`;
   - a stale claim is deleted, not kept;
   - every release gets its own occasion;
   - the photo refusal is recorded on the row.
2. **Build.** Codex built B2 (`f3cd9174`, 40 files). It could not boot Laravel in its sandbox, so the lead ran the
   gate.
3. **Gate fixes** (`9edf90f7`): the catalogue map, the command test that asserted before the command ran, phpstan, and
   the format. That commit also narrowed the redactor; T1 reverted the narrowing.
4. **Reviews.**
   - Security: no High; M1 (an erased operator's copies deleted, not redacted); L1–L7; I1.
   - Spec: S1–S10 built, but S11's leak test could not fail; the Pgsql case was broken by the gate fix; seven missing
     tests (mutations survived).
5. **Fix round.** The lead wrote T1–T12 (`1cef5fa7`), and Codex built them (`02309d81`). Codex ran the suite on an
   isolated SQLite configuration: 9 470 tests, 9 438 passed (reported, not re-run).

### Checks on the final tree (`02309d81`, the lead)

- `php artisan test --compact --parallel` (random `APP_KEY`): 9 606 tests, 9 454 passed, 152 skipped, 0 failed.
- Pgsql suite (`--testsuite=Pgsql --fail-on-skipped`, `homi_test`, run alone): 120 of 120 passed. This includes the
  new case where an operator is erased while the listing is purged.
- `phpstan analyse` 0 errors; `pint --test` passed; `npm run check` passed.

### Mutations

The lead's mutations of the fix round. Each was caught.

| # | Mutation | Caught by |
|---|---|---|
| T1 | the erased recipient's moderation copies are not redacted | `NoticeRedactionTest`, the erased-operator test |
| T2 | the description is not masked | the held and reminder leak test, the zero-width test |
| T3 | the release occasion is the plain hour | the two-releases test, `ModerationCallbackTest` |
| T4 | `OWNER_CABINET_ENABLED` fails open | the switch parsing dataset |
| T5 | an unreadable cover is not caught | the corrupt and missing original cases |
| T6 | no quiet drop of a tombstone with nothing to edit | the hour-old tombstone test |
| T7 | zero-width characters are not stripped | the zero-width test |

The spec reviewer's mutations of the build:
- **Caught:**
  - the `r` prefix;
  - the allow-list at the press;
  - the late send and the `unknown` tombstone;
  - the purge, withdrawal and erasure redaction;
  - the next-hour fold and the resumed routing;
  - the moderator hold and the reminder occasion;
  - the caption-only edit and the image size;
  - the allow-list middleware.
- **Survived, and given tests by T10:** M11–M13, M17, M20–M22. Codex reports its nine targeted mutations of T10 as
  caught (reported, not re-run).

### Code of earlier packages changed

- `OwnerNoticeRedactor`: `forListing()`, and moderation copies by listing and by erased recipient.
- `BotNoticeEraser`: passes the erased owner's listings.
- `EraseBotNotice`:
  - the `owner_*` edits;
  - the quiet drop of a tombstone with nothing to edit;
  - an explicit empty `reply_markup` on request copies.
- `SendBotNotice`:
  - the moderation renderer, the photo and its text retry, the stale drop, the late send;
  - `recordErasing` also fills an `erasing` row.
- `OwnerModeration`:
  - `record()` no longer logs `by`;
  - `withdraw()` locks the requests by name and redacts.
- `OwnerRetention`: `purge()` and `deleteStale()` redact.
- `CardEditor::replacePhoto` is public, and `CardSender::refusesPhotoBytes` is extracted.
- `RequestMessageRenderer` uses `NoticeText`.
- `BotNotice::prunable` keeps the `owner_*` rows of a living listing.
- **`config/owner.php`:** `OWNER_CABINET_ENABLED` is on only for a value PHP reads as true (`true`, `1`, `yes`, `on`).
  Before, `off`, `no` and other words turned it on (T4).

### Recorded, not fixed

- Two releases of one listing within the same second share their occasion.
- `owner_held` shows `hold_reason` with the latest check row's counts (T12).
- The three moderation transcripts carry no cover.
- The "Files" list names differ from the build: `TestModerators.php`, `ModerationNoticeRenderer` in
  `Services/Notices`, and `OwnerCabinetSwitchTest` in `Feature/Owner`.

### Waiting

1. **Production track, at deploy:**
   - the additive migration `bot_notices.is_photo`, beside part A's `bot_notices`;
   - `OWNER_MODERATOR_IDS`, and each operator presses Start in the bot;
   - `php artisan notices:test-moderators` prints `sent` for every position;
   - alerts:
     - `notice_moderator_unreachable_total` > 0;
     - `moderation_cover_failed_total` > 0;
     - `notice_redaction_gave_up_total` > 0;
     - a daily query of `owner_moderation_actions` holds by `user:*`;
   - offboarding an operator: change the key, run `config:cache`, then `horizon:terminate`.
2. **The switch-on** ("Switching the cabinet on", DEC-81): staging first, with staff on `OWNER_CABINET_ALLOWED_IDS`.
   Production only after the lawyer-approved consent text (WP-70).
3. **Product owner:** the `moderation.*` drafts in ru, uz and en.
4. Done 2026-12-24 for `owner:withdraw`: the restore path of a mistaken native takedown (R30), `owner:restore`
   ("Closeout").

## Handoff

### Part A, build run (Codex)

Step 1 reviewed the WP-85 after-commit events `ContactRequested(requestId)`, `RequestAnswered(requestId, OwnerRequestAction)`,
`RequestDeclined(requestId, ?reason)`, `RequestsCancelledByRent(?listingId, requestIds)` and `RequestExpired(requestId)`.
`RequestAnswers::answer(User, string, OwnerRequestAction)` throws `RequestAnswerClosed`. `OwnerRequestList` exposes
`can_undo`, `can_reason` and `can_late` through `OwnerRequestList::view()` / `OwnerRequest`. The reason constants
belong to `ContactRequest`. `CallbackCodec` and `HandlerRegistry::callback()` register `rq`, and `CardCallback` routes
`cd:<base36 number>:ct` to `ShowContact`. WP-57 uses `PacedTelegramJob` and `PaceTelegramSends` with an internal
user ID. `SettingsService::get($user)->quietHours` returns a `QuietWindow`. `ChatReachability::canWrite()` checks
reachability and `MarkChatBlocked` handles `ChatUnreachable`. The cabinet middleware is `EnsureOwnerCabinetEnabled`.

WP-84's listing events carry `listingId` and, where useful, `number`, `reason` and `fields`. `OwnerListingEdited`
takes `listingId` and `fields` only. `OwnerHoldOverdue` names its two hold fields `holdReason` and `heldAt`.
WP-57's `ListingWithdrawn(int $number, string $cause)` and the WP-84 listing events are part B inputs.

#### Files added

- `backend/database/migrations/2026_12_13_120000_create_bot_notices_table.php`,
  `backend/database/factories/BotNoticeFactory.php`, `backend/app/Models/BotNotice.php` and
  `backend/app/Enums/NoticeKind.php`.
- `backend/app/Jobs/Notices/{SendBotNotice,EditBotNotice,EraseBotNotice}.php`.
- `backend/app/Services/Notices/{NoticeDispatcher,NoticeRenderer,RequestBurst,SimilarListings,SeekerNoticeEraser}.php`.
- `backend/app/Listeners/Notices/{SendRequestNotices,FollowOwnerAnswer,SendSoftRefusal}.php`,
  `backend/app/Telegram/Handlers/Requests/RequestAnswerCallback.php` and
  `backend/app/Telegram/Rendering/RequestMessageRenderer.php`.
- `backend/tests/Feature/Notices/{SendBotNotice,NoticeRenderer,RequestNotices,RequestBurst,OwnerMessageFollows,SimilarListings,SoftRefusal,RequestGivenContact,NoticeErasure,NoticeLeak}Test.php`,
  `backend/tests/Feature/Bot/RequestAnswerCallbackTest.php`, `backend/tests/Support/NoticeFixtures.php`,
  and `backend/tests/Support/Bot/RequestNoticeScene.php`.
- `backend/tests/Fixtures/Bot/transcripts/{request-new,request-give,request-decline-reason,request-undo,request-late,request-closed,request-given-seeker,soft-refusal,flat-let,request-expired}.json`.

#### Files changed

- `backend/config/{owner,erasure,retention}.php` and `backend/routes/console.php` configure notices, erase recipient
  rows and prune all statuses by creation date.
- `backend/app/Providers/{TelegramServiceProvider,TelescopeServiceProvider}.php` register `rq` and exclude notice jobs.
  `backend/app/Services/Telegram/Metrics/MetricLabels.php` bounds notice labels and
  `backend/app/Services/Owner/PersonalWrites.php` masks notice query bindings.
- `backend/app/Services/Privacy/Erasers/ContactRequestEraser.php` runs the seeker notice eraser before request deletion.
  `backend/app/Services/Privacy/ErasureService.php` reports the recipient's notice count when it is nonzero.
  `backend/app/Services/Requests/RequestAnswers.php` allocates a distinct give timestamp on collision.
  `backend/app/Services/Listings/Native/NativeListingSource.php` supplies the existing title presentation for notices
  about listings that are outside the public feed.
- `backend/lang/{ru,uz,en}/bot.php`, `backend/tests/Fixtures/Bot/{txt-keys,translation-status}.json`,
  `backend/tests/Feature/Bot/TranscriptTest.php` and `backend/tests/Support/Bot/Conversation.php` add the draft copy,
  transcript list and queue playback support. `docs/infrastructure/telegram-webhook.md` records `rq`.

#### Decisions during the build

- N1–N16 override the original Design on ledger keys, send outcomes, occasions, current-state edits, soft-refusal
  timing, recipient erasure, retention and observability. The four `owner_*` values are enum entries for part B.
- `ContactRequestEraser` invokes `SeekerNoticeEraser` before deleting requests. The registry validates that every
  key is a real table, so the two erasers share its existing `contact_requests` entry. The send records a late
  acceptance against the request lock and queues a redaction if the seeker was erased while Telegram accepted it.
  The erasure receipt includes `bot_notices` when it deleted rows for that recipient. Empty receipts preserve the
  existing table-count contract.
- WP-85 stores `answered_at` only to the second. A give that collides with an earlier recorded give uses the next
  available second for `answered_at`. The undo and late deadlines still use the actual action time.
- The burst uses the request's creation hour. A delayed listener crossing the clock-hour boundary therefore preserves
  the same grouping. `request_more` counts pending rows beyond that hour's first five. Its plural forms use separate
  draft keys and Laravel's plural selection, preserving the existing catalogue test for legacy pipe-delimited keys.
- The `ct` path works through `CardCallback`, `ShowContact` and `ContactService` with the current WP-85 overlay.
  Only the resulting phone reply is registered as a `phone` copy. Notice edits use the existing pacer and a shared
  lock per Telegram message, including refreshes after a closed-window alert.
- The refusal listener is queued separately so its retry behavior is independent of the other request events.
  The native title uses WP-86's presenter with persisted listing details and a reference-data fallback.

#### Checks

Commands ran from `backend/`. Pest used a temporary Laravel storage directory. The initial run also set
`LOG_CHANNEL=null`, which produced extra logging errors in the warning-count tests. The follow-up used the
default log channel.

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` returned this
  summary before the plural and receipt compatibility fixes:

  ```text
  "result":"failed","tests":9403,"passed":9244,"assertions":88720,"duration_ms":139573,"failed":7,"errors":4,"skipped":148
  ```

  The four storage errors were three cases of `PrivateMediaAccessTest` and the file upload case of
  `StickerRegistryTest`. These tests write directly to the sandbox-protected `backend/storage` path. The
  follow-up included the previously failing compatibility and log tests and returned:

  ```json
  {"tool":"pest","result":"passed","tests":285,"passed":285,"assertions":17399,"duration_ms":6648}
  ```

  The first wider rerun still included the sticker test because Pest filters by its display name. It returned
  `file_put_contents(): Failed to open stream: Operation not permitted` for that case. The verified exclusion
  `--exclude-filter 'PrivateMediaAccessTest|uploads a file sticker once'` on the same command returned:

  ```json
  {"tool":"pest","result":"passed","tests":9399,"passed":9251,"assertions":88784,"duration_ms":180953,"skipped":148}
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G` was blocked when its parallel runner tried to bind a socket:

  ```text
  Failed to listen on "tcp://127.0.0.1:0": Operation not permitted (EPERM)
  ```

  `vendor/bin/phpstan analyse --memory-limit=2G --debug` returned:

  ```json
  {"tool":"phpstan","result":"passed","errors":0}
  ```

- `vendor/bin/pint --test` returned:

  ```json
  {"tool":"pint","result":"passed"}
  ```

  `vendor/bin/pint --dirty --format agent` returned `The [--dirty] option is only available when using Git.`
  The worktree's Git metadata was inaccessible. The PHP changes were formatted by explicit path.


#### Open

- PostgreSQL/PostGIS tests were not run. The suite's guard skipped the PostgreSQL cases in this sandbox. Live Redis
  pacing and Telegram delivery remain unverified.
- The final Pest run excluded the four existing tests that write directly under protected `backend/storage`.
- The product owner still needs to approve the ru, uz and en copy.
- The worktree's Git metadata could not be read to independently verify the branch or base commit.

### Part A, fix round (Codex)

The changes are in the delegated worktree. No commit was made. The change to `RequestAnswers.php` identified in
“Part A, build run (Codex)” was removed and `answered_at` again uses the action time. `git show
origin/main:backend/app/Services/Requests/RequestAnswers.php` failed because this worktree's gitfile could not
resolve a repository. Byte-for-byte equality with `origin/main`, the branch and HEAD remain unverified.

| Decision | Result and regression coverage |
| --- | --- |
| P1 | Done. A 401 clears the claim and the next attempt records the only accepted send (`SendBotNoticeTest`). |
| P2 | Done in the notice flow. A same-second give edits the first copy, a give one second later sends a second, and the fourth give edits the third (`RequestGivenContactTest`). The send claim counts in-flight and ambiguous outcomes toward the cap because Telegram may have accepted them. Exact Git comparison of `RequestAnswers.php` remains open. |
| P3 | Done. A press recovers an unknown owner copy and edits the pressed message, including after a closed window (`RequestAnswerCallbackTest`). |
| P4 | Done. Every registered table keeps its receipt entry. The two receipt expectations include `bot_notices` (`ErasureServiceTest`, `RequestErasureTest`). |
| P5 | Done. Text pruning queues owner edits with `requests.owner.texts_pruned` and no buttons. Day 91, day 95, the seven-day grace period, and notices whose requests disappeared are covered by `NoticeErasureTest`. The ru, uz and en strings are drafts in the catalogue and status fixtures. |
| P6 | Done. Owner rows stay `erasing` across failed jobs. The daily 05:20 Tashkent sweep runs on one server. `NoticeErasureTest` covers two copies, an exhausted job and its sweep retry, all three terminal Telegram edit responses, and an unknown row with no target. The Telegram runbook records the unknown-send limit. |
| P7 | Done. Claim, outcome and send writes use `PersonalWrites::run()`. The failed finish test forces stack arguments on, injects a `QueryException` and verifies the real failed-job record omits the chat ID (`SendBotNoticeTest`). |
| P8 | Done. The seeker quote collapses Unicode line breaks to spaces before escaping (`SendBotNoticeTest`). |
| P9 | Done. A late Telegram success recovers an unknown claim while the request is live (`SendBotNoticeTest`). A success after the subject disappeared leaves an erasing row and queues redaction (`NoticeErasureTest`). |
| P10 | Done. New notice buttons append the request ULID to `cd:…:ct` so the disclosure-only behavior survives notice ledger expiry. Existing notice buttons keep that behavior while their ledger rows are available. Both routes use `ShowContact` and check the presser’s current request. `RequestGivenContactTest` covers the phone reply, an unchanged notice and card-open counter, and a withdrawn listing before or after ledger pruning. |
| P11 | Recorded. Undo edits the given notice. The phone reply remains in the seeker’s chat after undo because it was disclosed while the request was given, and WP-85 logs that disclosure (`RequestGivenContactTest`). |
| P12 | Done. `SendSoftRefusal` runs on `notifications` and Telescope filters `App\Listeners\Notices` (`SoftRefusalTest`, `NoticeLeakTest`). |
| P13 | Done. Removed the unreachable generic 403 arm, added the counted title fallback warning, and documented the eraser relationship (`SendBotNoticeTest`). |
| P14 | Done. `Conversation::expectEdit` checks the complete text, and the five edited transcripts specify every edit (`TranscriptTest`). |
| P15 | Done except for the PostgreSQL execution gate. `RequestNoticesTest` covers three rent cancellations and the expiry `c_<n>` link. `RequestAnswerCallbackTest` covers `ra` and the per-user limit. `OwnerMessageFollowsTest` covers an unchanged edit, undo on a rented flat, and a send racing an answer. `NoticeLeakTest` covers new, give, decline and soft refusal, expiry, flat let and erasure with recording enabled. `SoftRefusalTest` uses a stored owner phone and checks a successful empty feed. `SendBotNoticeTest` covers the unknown metric, 401 and an unwritable chat. `NoticeErasureTest` covers two owner edits. `tests/Pgsql/Notices/NoticeClaimTest.php` uses `concurrently()` to check two claims produce one send. |
| P16 | Accepted as built. |

#### Files changed

- `backend/app/Jobs/Notices/{SendBotNotice,EditBotNotice,EraseBotNotice}.php`, `backend/app/Models/BotNotice.php`,
  `backend/app/Services/Notices/{NoticeRenderer,SeekerNoticeEraser}.php`,
  `backend/app/Listeners/Notices/{SendRequestNotices,SendSoftRefusal}.php`, and `backend/app/Console/Commands/Notices/SweepErasingNotices.php`.
- `backend/app/Console/Commands/Requests/PruneRequestTexts.php`, `backend/app/Services/Requests/RequestAnswers.php`,
  `backend/app/Services/Privacy/{ErasureService,Erasers/ContactRequestEraser}.php`,
  `backend/app/Providers/TelescopeServiceProvider.php`, `backend/app/Services/Listings/Native/NativeListingSource.php`,
  `backend/config/{erasure,retention}.php`, and `backend/routes/console.php`.
- `backend/app/Telegram/Handlers/{Card/CardCallback,Card/ShowContact,Requests/RequestAnswerCallback}.php`,
  `backend/app/Telegram/Rendering/RequestMessageRenderer.php`, `backend/lang/{ru,uz,en}/bot.php`,
  `backend/tests/Fixtures/Bot/{translation-status,txt-keys}.json`, and the `request-closed`, `request-decline-reason`,
  `request-give`, `request-late` and `request-undo` JSON transcripts under `backend/tests/Fixtures/Bot/transcripts/`.
- `backend/tests/Feature/Notices/{NoticeErasure,NoticeLeak,OwnerMessageFollows,RequestBurst,RequestGivenContact,RequestNotices,SendBotNotice,SoftRefusal}Test.php`,
  `backend/tests/Feature/{Bot/RequestAnswerCallback,Privacy/ErasureService,Requests/RequestErasure}Test.php`,
  `backend/tests/Support/Bot/Conversation.php`, and `backend/tests/Pgsql/Notices/NoticeClaimTest.php`.
- `docs/infrastructure/telegram-webhook.md` and this Handoff.

#### Checks

Commands ran from `backend/` except `make ci-backend`. Laravel used a temporary storage directory. The unfiltered
Pest command was not run because the PostgreSQL suite requires a sandbox-inaccessible database and four unrelated
cases write directly to protected `backend/storage`. The SQLite command excluded only those suites or cases.

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --testsuite=Feature --filter 'Notices|RequestAnswerCallbackTest|RequestTextsRetentionTest|ErasureServiceTest|RequestErasureTest|TranscriptTest|Translation.*Test|Catalogue.*Test|Card.*Test|ShowContactTest'`

  ```json
  {"tool":"pest","result":"passed","tests":773,"passed":769,"assertions":20222,"duration_ms":19632,"skipped":4}
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G` exited 1.

  ```text
  Failed to listen on "tcp://127.0.0.1:0": Operation not permitted (EPERM)
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G --debug`

  ```json
  {"tool":"phpstan","result":"passed","errors":0}
  ```

- `vendor/bin/pint --dirty --format agent` exited 1. Pint on the explicit PHP paths and `vendor/bin/pint --test` passed.

  ```text
  The [--dirty] option is only available when using Git.
  ```

  ```json
  {"tool":"pint","result":"passed"}
  ```

- `npm run check` exited 255, including with offline mode and `CI=1`.

  ```text
  > check
  > vp check
  ```

- `make ci-backend` exited 1 before running the recipe.

  ```text
  xcrun: error: invalid active developer path (/Library/Developer/CommandLineTools), missing xcrun at: /Library/Developer/CommandLineTools/usr/bin/xcrun
  ```

  The direct `composer ci:check` fallback exited 255.

  ```text
  > check
  > vp check

  Script npm run check handling the ci:check event returned with error code 255
  ```

- `node node_modules/oxfmt/bin/oxfmt --check` with the repo formatting options and the seven changed JSON paths passed.

  ```text
  Checking formatting...

  All matched files use the correct format.
  Finished in 8ms on 7 files using 10 threads.
  ```

- `php -l tests/Pgsql/Notices/NoticeClaimTest.php`

  ```text
  No syntax errors detected in tests/Pgsql/Notices/NoticeClaimTest.php
  ```

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact --testsuite=Unit,Feature,Arch --exclude-filter 'PrivateMediaAccessTest|uploads a file sticker once'`

  ```json
  {"tool":"pest","result":"passed","tests":9313,"passed":9280,"assertions":89066,"duration_ms":155357,"skipped":33}
  ```

#### Open

- The Pgsql test was not run because PostgreSQL is unavailable in the sandbox. It needs the lead’s PostgreSQL test database.
- Git metadata was unavailable for the origin comparison and worktree status. The Vite+ gate also needs a successful run.
- The `texts_pruned` translations remain drafts for product approval.

### Part A, second fix round (executor)

Built on `0d418de8` in this worktree; no commit. The migration `2026_12_13_120000_create_bot_notices_table.php` is
edited in place (not deployed).

| Decision | Result and regression coverage |
| --- | --- |
| P17 | Done. `App\Services\Notices\OwnerNoticeRedactor::forRequests(list<string>, RedactionCause)` (enum `App\Enums\RedactionCause`: `Erased`, `Pruned`) runs in the caller's transaction: each owner's `request_new` row that is `sent` or `erasing` becomes `erasing` with `redaction_cause` and `redaction_started_at` (kept when set), and `EraseBotNotice` is dispatched after commit. Callers: `SeekerNoticeEraser` (`erased`), `PruneRequestTexts` (`pruned`, in place of `FollowOwnerAnswer::refreshOwners`), `OwnerRetention::purge` and `::deleteStale` (`pruned`), `OwnerListingService::destroy` and `OwnerListingEraser` (`erased`), and the owner's erasure through `BotNoticeEraser` (P18). `EraseBotNotice` renders `RedactionCause::textKey()` read from the row. `requests:prune-texts` runs at 04:30, before `owner:purge` (04:45). Tests: `NoticeRedactionTest` 'leaves an erasing pruned tombstone when owner:purge deletes the requests on day 90, then renders texts_pruned' and 'runs requests:prune-texts before owner:purge, and the bot_notices eraser before every request and listing delete'; `NoticeErasureTest` 'redacts the owner copy as pruned on day 91, and an erasure before the edit lands keeps the erasure wording' (replaces the day 91/95 test of P5); the guard `tests/Arch/RequestDeleteRedactionTest.php` ('finds an unguarded delete and accepts a guarded one', 'calls the owner notice redactor before every delete of contact requests or owner listings in app'). Removing the redactor call from `OwnerRetention::purge` turns the guard red (checked). |
| P18 | Done. `bot_notices.user_id` is nullable with `nullOnDelete()`. The registry entry `bot_notices` is the custom `App\Services\Privacy\Erasers\BotNoticeEraser`, still before `contact_requests`: it redacts the user's requests as owner (`erased`), then deletes his rows except `erasing` ones and counts them. `EraseBotNotice` finds the row by id and status only and uses its chat id, message id and cause; the locale is the owner's when he exists, else `app.locale`. `SendBotNotice::recordSend` records a `request_new` message that lands after its request was deleted or its owner erased as `erasing`/`erased` (re-inserted with a null `user_id` when the owner is gone, since his eraser deleted the claim), and one whose request texts were pruned meanwhile as `erasing`/`pruned`. Tests (`NoticeRedactionTest`): 'still edits the owner message when the seeker and then the owner erase before the queue runs', 'redacts every seeker text in the owner chat when the owner erases first', 'redacts a message that lands during the owner erasure'. |
| P19 | Done. New columns `redaction_cause`, `redaction_started_at`, `redacted_at`. `EraseBotNotice` sets `redacted_at` and deletes the row in one transaction after a successful edit or «not modified» / «can't be edited» / «not found». `BotNotice::prunable()` skips `erasing` rows and every row with `redaction_started_at` set and `redacted_at` null. Test: `NoticeRedactionTest` 'never prunes a notice whose redaction started and did not land'. |
| P20 | Done. `notices:sweep-erasing` (daily 05:20) deletes tombstones whose `redaction_started_at` is more than 30 days old (`SweepErasingNotices::GIVE_UP_DAYS`), logs one warning `bot.notice.redaction_gave_up` with the count and counts `notice_redaction_gave_up_total` (no labels, no ids), then re-dispatches tombstones whose redaction started more than an hour ago. The runbook section `notices:sweep-erasing` of `docs/infrastructure/telegram-webhook.md` describes the redactor, the tombstones, the give-up and that a chat which blocked the bot cannot be edited. Test: `NoticeRedactionTest` 'gives up a redaction after 30 days with one counted log line and retries the others older than an hour'. |
| P21 | Done. `RequestGivenContactTest` 'discloses nothing to another user who presses a seeker's given button, even with the request given' now sends the seeker's real `request_given` notice and presses its own button with its `message_id`, asserts the answer is `stale.alert` and not `card.phone_unavailable`, and counts resolutions of `ContactService` (it is `final readonly`, so Mockery cannot spy on it; not resolved means `disclose` is never called). It runs for a `request`-mode and a `phone`-mode listing. With the lead's mutation (the `seeker_id` filter removed from `CardCallback`) both cases fail: request mode on the resolution count (the reply is still the stale text, because the stranger's card has no phone), phone mode on the phone reply that leaks. |

#### Decisions

- The cause never goes from `erased` back to `pruned`: an erasure keeps its wording when retention meets the same row.
- `BotNotice::pacingKey()` (`user_id ?? 0`) is the pacer key of `EditBotNotice` and `EraseBotNotice`; a tombstone
  without a user shares key `0`. It is never a chat id. `ChatUnreachable` with a missing user is skipped by both
  listeners.
- `OwnerListingService::destroy` (the owner deletes a draft or a rejected listing) redacts as `erased`;
  `OwnerRetention::deleteStale` as `pruned`. Both, and `OwnerListingEraser`, call the redactor although such listings
  rarely hold requests, so the guard test has no exceptions.
- `SendBotNotice::recordSend` also catches a request whose texts were pruned during the send (`pruned`); the claim was
  not yet `sent`, so the redactor could not see it.
- The guard is an Arch test over `php_strip_whitespace()` of `app/`; the `users` cascade is covered by the registry
  order assertion in `NoticeRedactionTest`.

#### Tests of earlier packages changed

- `tests/Feature/Requests/ExpiryTest.php`: the `requests:prune-texts` schedule expectation is `30 4 * * *`.
- `tests/Feature/Notices/NoticeErasureTest.php`: the day 91/95 test of P5 is replaced (P17 overrides it).
- `tests/Feature/Notices/RequestGivenContactTest.php`: the stranger test (P21). It counts container resolutions of
  `ContactService` instead of a Mockery spy (`final readonly`), which is stricter than "never called".

#### Files changed

- Added: `backend/app/Enums/RedactionCause.php`, `backend/app/Services/Notices/OwnerNoticeRedactor.php`,
  `backend/app/Services/Privacy/Erasers/BotNoticeEraser.php`, `backend/tests/Arch/RequestDeleteRedactionTest.php`,
  `backend/tests/Feature/Notices/NoticeRedactionTest.php`.
- Changed: `backend/app/Console/Commands/Notices/SweepErasingNotices.php`,
  `backend/app/Console/Commands/Requests/PruneRequestTexts.php`,
  `backend/app/Jobs/Notices/{EraseBotNotice,SendBotNotice}.php`,
  `backend/app/Listeners/Notices/{FollowOwnerAnswer,SendRequestNotices}.php`, `backend/app/Models/BotNotice.php`,
  `backend/app/Services/Notices/SeekerNoticeEraser.php`,
  `backend/app/Services/Owner/{OwnerListingService,OwnerRetention}.php`,
  `backend/app/Services/Privacy/Erasers/{ContactRequestEraser,OwnerListingEraser}.php`,
  `backend/config/{erasure,retention}.php`,
  `backend/database/migrations/2026_12_13_120000_create_bot_notices_table.php`, `backend/routes/console.php`,
  `backend/tests/Feature/Notices/{NoticeErasure,RequestGivenContact}Test.php`,
  `backend/tests/Feature/Requests/ExpiryTest.php`, `docs/infrastructure/telegram-webhook.md` and this Handoff.

#### Checks

Run from `backend/`.

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact`

  ```json
  {"tool":"pest","result":"passed","tests":9445,"passed":9296,"assertions":89174,"duration_ms":160251,"skipped":149}
  ```

- `DB_CONNECTION=pgsql DB_DATABASE=homi_test … php artisan test --compact --testsuite=Pgsql --fail-on-skipped`

  ```json
  {"tool":"pest","result":"passed","tests":116,"passed":116,"assertions":487,"duration_ms":390085}
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G`

  ```json
  {"tool":"phpstan","result":"passed","errors":0}
  ```

- `vendor/bin/pint --test`

  ```json
  {"tool":"pint","result":"passed"}
  ```

- `npm run check`

  ```text
  pass: All 161 files are correctly formatted (428ms, 10 threads)
  pass: Found no warnings or lint errors in 8 files (694ms, 10 threads)
  ```

- Mutations, restored afterwards: without the redactor call in `OwnerRetention::purge` the guard test fails; without
  the `seeker_id` filter in `CardCallback` both datasets of the P21 test fail.

#### Open

- `docs/migration/wave-1/WP-85-contact-requests.md:549` still says `requests:prune-texts` runs at 05:10 after
  `owner:purge`; it is another package's specification, left for the lead.
- The `texts_pruned` translations remain drafts for product approval.

### Part B1, build run (Codex)

#### Files added

- `backend/app/Listeners/Notices/WithdrawNativeCards.php`, `backend/app/Services/Listings/TakedownMarks.php` — native lifecycle fan-out and the shared mark.
- `backend/app/Jobs/Privacy/EraseUserFromBot.php` — encrypted erasure delivery and the terminal chat edit.
- `backend/tests/Feature/Bot/Card/{NativeCardKeyboardTest,NativeCardVoteTest}.php`, `backend/tests/Fixtures/Bot/transcripts/native-card.json` — native card behaviour.
- `backend/tests/Feature/Delivery/WithdrawNativeCardsTest.php` — lifecycle edits, marks and delayed fan-out.
- `backend/tests/Pgsql/Privacy/ErasureLockOrderRaceTest.php` and `backend/tests/Support/ErasureLockRace.php` — races using `concurrently()` and bounded rendezvous at the previous order's lock acquisitions.

#### Files changed

- `backend/app/Telegram/Rendering/ListingCardData.php`, `backend/app/Telegram/Keyboards/ListingCardKeyboard.php`, `backend/tests/Support/Bot/CardFixtures.php`, `backend/tests/Feature/Bot/Card/ListingCardKeyboardTest.php` and `backend/tests/Feature/Bot/TranscriptTest.php` — native data, buttons, and transcript registry.
- `backend/app/Console/Commands/Delivery/WithdrawListing.php`, `backend/app/Services/Owner/{OwnerModeration,OwnerRetention}.php`, and `backend/app/Services/Privacy/Erasers/OwnerListingEraser.php` — shared transactional mark writes.
- `backend/app/Telegram/Handlers/PrivacyDeleteCallback.php`, `backend/app/Services/Telegram/BotUserState.php`, `backend/app/Providers/TelescopeServiceProvider.php`, `backend/tests/Feature/Bot/PrivacyDeleteTest.php`, and `backend/tests/Fixtures/Bot/transcripts/privacy-delete.json` — async confirmation and erasure verification.
- `backend/app/Services/Privacy/ErasureService.php`, `backend/app/Services/Privacy/Erasers/{BotNoticeEraser,ContactRequestEraser}.php`, `backend/app/Services/Notices/OwnerNoticeRedactor.php`, `backend/config/erasure.php`, and `backend/tests/Arch/RequestDeleteRedactionTest.php` — ordered ledger/request writes, retry telemetry and the guard.
- Removed `backend/app/Services/Notices/SeekerNoticeEraser.php`. Its work runs in the same request and notice pass as the owner's side.
- `backend/lang/{ru,uz,en}/bot.php`, the bot translation-status and text-key fixtures, and `docs/infrastructure/telegram-webhook.md` — draft texts and callback documentation.

#### R10 first run

The widened scanner was run before changes outside the guard. It found these paths on the starting application code.

| Path under `backend/app/` | Redaction before delete |
| --- | --- |
| `Services/Owner/OwnerListingService.php` — `destroy` | Yes, directly |
| `Services/Owner/OwnerRetention.php` — request delete in `purge`, listing delete in `deleteStale` | Yes, directly for each |
| `Services/Privacy/Erasers/ContactRequestEraser.php` | Yes, via `SeekerNoticeEraser`, with the owner side already redacted |
| `Services/Privacy/Erasers/OwnerListingEraser.php` | Yes, directly |
| `Services/Privacy/ErasureService.php` — registry `delete` and `last` | The generic `delete` branch handles other registry entries. The `users` branch follows the registered notice, request and listing erasers. Both are allow-listed with their reasons. |

The first Pest run reported 12/14 passing and included false positives in `PartitionManager`, `DeliveryLedger`,
`OwnerPhotoService`, `OwnerVerificationService`, `BlockedAuthorService`, `FavoriteService`, `HiddenService`,
`HistoryService`, `VoteService`, and `ErasureService`, and duplicated one synthetic relationship match. The tightened
matcher passes. The configured analytics partitions in `PartitionManager` have an explicit allow-list entry. R11
moved both sides of redaction into `BotNoticeEraser`, so the request delete now has an allow-list entry tied to the
registry transaction. No additional application delete of these tables was identified by the scanner.

#### Implementation decisions

- `deleteStale()` ordinarily deletes unnumbered drafts and rejections. A replay can delete a numbered row restored
  from an earlier state, so it writes the mark in that case. Replay keeps its existing no-event behaviour.
- `dly` sends the progress edit before dispatch so a fast worker cannot overwrite its result with progress.
  Dispatch still runs if the Telegram reply fails. The handler clears the replaced wizard's save keys before
  forgetting the conversation. The unique lock expires after ten minutes so a lost job can be requested again.
- A native withdrawal dispatch failure is logged independently of the repeat dispatch. This preserves the rest of
  erasure's post-commit work when the queue is unavailable, as required by the existing erasure hardening test.
- The guard scans application PHP source and recognizes the deletion forms in its datasets. Dynamic table deletion
  sites found in the tree are recorded explicitly.
- The PostgreSQL tests count actual starts of the erasure transaction as well as checking its retry metric. This
  makes them usable against the previous order, which had no retry counter.

#### Mutations

`php artisan test --compact tests/Feature/Delivery/WithdrawNativeCardsTest.php` with disposable Laravel storage
failed with `Expecting null not to be null .` on the corresponding `withdrawn`, `erased`, and `purged` dataset
when each mark write was removed independently. Each run had 7 tests, 6 passed, and 1 failed. All three writes were restored.

#### Checks

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` exited 2. The reporter
  began with `"tests":9504,"passed":6979,"assertions":45245,"duration_ms":131989,"failed":139` and reported
  `"skipped":150`. The default repository storage path is denied. See the disposable-storage rerun below.
- `vendor/bin/phpstan analyse --memory-limit=2G` exited 1 with
  `Failed to listen on "tcp://127.0.0.1:0": Operation not permitted (EPERM)`.
  `vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress` exited 0 with
  `{"tool":"phpstan","result":"passed","errors":0}`.
- `vendor/bin/pint --test` exited 0 with `{"tool":"pint","result":"passed"}`.
  The required `vendor/bin/pint --dirty --format agent` reported
  `The [--dirty] option is only available when using Git.` Pint was run against the edited paths after each batch.
- `vendor/bin/pest --compact tests/Arch/RequestDeleteRedactionTest.php` exited 0 with
  `{"tool":"pest","result":"passed","tests":16,"passed":16,"assertions":40,"duration_ms":175}`.
- Focused SQLite run with disposable Laravel storage, including `WithdrawnCardEditTest`, the bot transcripts,
  `NoticeRedactionTest`, owner retention, and `ErasureHardeningTest`:
  `{"tool":"pest","result":"passed","tests":263,"passed":263,"assertions":13277,"duration_ms":8569}`.
- `make ci-backend`: not run. Its npm phase needs project configuration closed by the sandbox, and the OpenAPI drift
  check needs accessible Git metadata.
- `git status --short --branch` and `git log -1 --oneline` each exited 128 with
  `fatal: gitfile does not point to a valid repository` followed by the checkout path.
- Final full rerun of the same Pest command with `LARAVEL_STORAGE_PATH` set to a fresh temporary directory with
  `framework/views` and `framework/cache`: exit 2. The reporter's summary was
  `"tests":9507,"passed":9353,"assertions":89432,"duration_ms":131799,"errors":4` and `"skipped":150`.
  Three `PrivateMediaAccessTest` cases reached the protected repository storage path and returned
  `mkdir(): Operation not permitted`. One `StickerRegistryTest` case returned
  `file_put_contents(): Failed to open stream: Operation not permitted`.
  The earlier disposable-storage run also exposed a post-commit queue-failure regression in `ErasureHardeningTest`.
  The listener now logs each failed dispatch independently, and that regression passed in the final rerun.

#### Open

- PostgreSQL race tests and their pre-fix failure runs: not run. This sandbox has no permitted PostgreSQL test
  database. Both cases are ready for the lead's before-and-after validation.
- The branch and starting commit could not be independently verified because this checkout's Git metadata is
  inaccessible from the sandbox.

### Part B1, fix round (Codex)

#### Changed

- `backend/app/Jobs/Privacy/EraseUserFromBot.php`, `backend/app/Telegram/Handlers/PrivacyDeleteCallback.php` and
  `backend/app/Services/Telegram/BotUserState.php` distinguish an erasure failure from a Telegram edit failure,
  release a rate-limited final edit, and claim each confirmation for five minutes.
- `backend/app/Console/Commands/Delivery/SweepNativeTakedowns.php`, `backend/routes/console.php` and
  `docs/infrastructure/telegram-webhook.md` add and document the hourly native card sweep, gauge and dispatch log,
  and document the bot’s erasure texts and counters. `backend/app/Console/Commands/Delivery/WithdrawListing.php`
  refuses to restore any set containing a native number.
- `backend/app/Services/Owner/OwnerModeration.php`, `backend/app/Services/Owner/OwnerRetention.php`,
  `backend/app/Services/Privacy/ErasureService.php` and
  `backend/app/Services/Privacy/Erasers/OwnerListingEraser.php` move marks before request locks. The two retention
  writes retry SQLSTATE `40P01` and `40001` up to three attempts when they own the transaction.
- `backend/tests/Arch/RequestDeleteRedactionTest.php` covers the additional delete forms and scans the application,
  routes and database sources. `backend/tests/Feature/Privacy/ErasureRegistryTest.php` checks registry order.
- `backend/tests/Support/ErasureLockRace.php` and `backend/tests/Pgsql/Privacy/ErasureLockOrderRaceTest.php`
  rendezvous at the first request lock and cover a simultaneous purge and erasure of a seeker with a live vote.
- `backend/tests/Feature/Bot/PrivacyDeleteTest.php`, `backend/tests/Feature/Bot/Card/NativeCardKeyboardTest.php`,
  `backend/tests/Feature/Delivery/WithdrawNativeCardsTest.php`, `backend/tests/Feature/Delivery/TakedownTest.php`,
  `backend/tests/Feature/Owner/RetentionTest.php`, `backend/tests/Feature/Privacy/ErasureHardeningTest.php` and
  `backend/tests/Unit/EraseUserFromBotTest.php` cover the new paths and the R20 regressions.
- `backend/lang/{ru,uz,en}/bot.php` and `backend/tests/Fixtures/Bot/{translation-status,txt-keys}.json` add
  `privacy.delete_running` in three locales and label the Russian drafts.

#### Decisions and open verification

- The sweep measures outstanding rows before dispatch. The one-hour age is measured from the takedown mark.
- A completed erasure clears the confirmation claim with the other bot state. A failed erasure lets the claim
  expire, so a late worker cannot clear a newly acquired claim.
- In the shared-listing race, the purge pauses at its first request lock. The erasure signals it just before the
  contested listing lock on the new order, or just after acquiring its first request lock on the old order. This
  lets the test synchronize even when the listing lock serializes access to the requests.
- PostgreSQL runs and pre-fix failure demonstrations for R18 and R19 are pending. The sandbox cannot access the
  PostgreSQL test database. The lead runs the three races and records the before/after results in “As built”.
- Git metadata is inaccessible from this worktree. The supplied branch and starting commit are unverified.

#### Checks

The Laravel checks used an isolated configuration built from `phpunit.xml` and temporary Laravel storage.

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` exited 2.
  Reporter summary fields:

  ```json
  {"tool":"pest","result":"failed","tests":9531,"passed":9376,"assertions":89574,"duration_ms":128490,"errors":4,"skipped":151}
  ```

  Three `PrivateMediaAccessTest` cases reported `mkdir(): Operation not permitted`. One `StickerRegistryTest` case
  reported `file_put_contents(): Failed to open stream: Operation not permitted`. Both suites write directly under
  the protected checkout storage path. The same four errors were reported in the B1 build.
- `vendor/bin/phpstan analyse --memory-limit=2G` exited 1:

  ```text
  Failed to listen on "tcp://127.0.0.1:0": Operation not permitted (EPERM)
  ```

  `vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress` exited 0:
  `{"tool":"phpstan","result":"passed","errors":0}`.
- `vendor/bin/pint --test` exited 0: `{"tool":"pint","result":"passed"}`.
  `vendor/bin/pint --dirty --format agent` exited 1: `The [--dirty] option is only available when using Git.`
  Pint passed on the edited paths.
- The focused Pest run of the nine changed unit, architecture and feature test files exited 0:
  `{"tool":"pest","result":"passed","tests":150,"passed":150,"assertions":1366,"duration_ms":3917}`.
- `php -l tests/Support/ErasureLockRace.php` and `php -l tests/Pgsql/Privacy/ErasureLockOrderRaceTest.php`
  each reported `No syntax errors detected`.
- `make test-pgsql`: not run. PostgreSQL is unavailable in the sandbox.
- `make ci-backend`: not run. Its npm configuration and the Git metadata required for the OpenAPI drift check
  are inaccessible in the sandbox.

### Part B1, second fix round (Codex)

Implemented R23–R29 and added the regression tests before changing the implementation. R30's restore path is in
“Waiting” for WP-70, and F10 remains accepted.

#### Changed

- `backend/app/Services/Telegram/BotUserState.php`, `backend/app/Telegram/Handlers/PrivacyDeleteCallback.php` and
  `backend/app/Jobs/Privacy/EraseUserFromBot.php` carry the cache lock's owner through the encrypted job, release it
  on a confirmed failure and report failure when the database verdict is unavailable. Final-edit waits are capped.
- `backend/app/Console/Commands/Delivery/SweepNativeTakedowns.php` respects the delivery pause, caps dispatches per
  copy and adds the informational gauge. `backend/app/Services/Listings/TakedownMarks.php` preserves the first mark.
- `backend/app/Services/Owner/OwnerRetention.php` and `backend/app/Console/Commands/Owner/OwnerPurge.php` count and
  log retries, continue past a listing failure and return a non-zero command status when a listing failed.
- `backend/tests/Feature/Bot/PrivacyDeleteTest.php`, `backend/tests/Unit/EraseUserFromBotTest.php`,
  `backend/tests/Feature/Delivery/WithdrawNativeCardsTest.php` and `backend/tests/Feature/Owner/RetentionTest.php`
  cover the erasure, timing, sweep, mark and retention changes. `backend/tests/Arch/RequestDeleteRedactionTest.php`
  adds the R29 probes and preserves function boundaries when inspecting a query with a closure argument.
- `docs/infrastructure/telegram-webhook.md` documents the erasure job, sweep and gauges. This handoff records
  the implementation and checks.

#### Implementation details

- R25 uses 290 seconds as the maximum uniqueness window. If the Telegram acknowledgement consumes the ten-second
  margin, the job shortens its window to keep the unique lock from outliving the running mark.
- R26 reserves a sweep attempt in the cache before dispatch, so overlapping sweeps share the same budget.
  `native_takedown_edit_failed` covers the full eligible window, while the actionable gauge uses the one-hour cutoff.
- The other R23–R29 behaviors follow the decisions as written. Git metadata was inaccessible, so the branch and
  starting commit could not be verified locally.

#### Checks

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` — not run as
  written. The checkout configuration can load the protected dotenv file, and two test suites write directly to
  protected checkout storage. With an isolated SQLite configuration from `phpunit.xml`, temporary Laravel storage
  and `--exclude-group=pgsql --exclude-filter='PrivateMediaAccessTest|StickerRegistryTest'`, it exited 0:

  ```json
  {"tool":"pest","result":"passed","tests":9414,"passed":9382,"assertions":89639,"duration_ms":126458,"skipped":32}
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G` — not run as written. The parallel runner needs a loopback
  listener, which the sandbox blocks. With the isolated configuration and `--debug --no-progress`, it exited 0:

  ```json
  {"tool":"phpstan","result":"passed","errors":0}
  ```

- `vendor/bin/pint --test` exited 0:

  ```json
  {"tool":"pint","result":"passed"}
  ```

- `vendor/bin/pest --compact tests/Unit/EraseUserFromBotTest.php tests/Arch/RequestDeleteRedactionTest.php tests/Feature/Bot/PrivacyDeleteTest.php tests/Feature/Delivery/WithdrawNativeCardsTest.php tests/Feature/Owner/RetentionTest.php`
  with the isolated configuration exited 0:

  ```json
  {"tool":"pest","result":"passed","tests":97,"passed":97,"assertions":1219,"duration_ms":3808}
  ```

- Before implementation, `vendor/bin/pest --compact tests/Unit/EraseUserFromBotTest.php tests/Arch/RequestDeleteRedactionTest.php`
  exited 1 with 26 passed and 8 expected failures. The added slow-acknowledgement unit case also failed before its
  fix, with `Failed asserting that 290 is identical to 284.`
- The initial isolated Pest and serial PHPStan runs were red because the temporary configuration omitted the
  application service providers. Pest exited 2 with 36 passed, 6 failures and 54 errors, including unresolved
  `BotMetrics`. PHPStan exited 1 with one `RadarPreviews::shared()` argument type error. Both passed after the
  isolated configuration included the normal providers.
- Pint passed on each edited PHP batch. `vendor/bin/pint --dirty --format agent` exited 1 with
  `The [--dirty] option is only available when using Git.` `git status --short` exited 128 because the worktree's
  Git metadata is inaccessible.
- `make test-pgsql` — not run. PostgreSQL is unavailable in the sandbox.
- `make ci-backend` — not run. The npm configuration and Git metadata it needs are inaccessible.

### Part B2 (Codex build)

Moderation dispatch, rendering, photo fallback, redaction and the `mo` callback are wired into the existing bot.
The cabinet switch tests, moderator command, draft translations and three moderation transcripts are in place.
The PostgreSQL purge-versus-operator-erasure case is written and awaits a run.

#### Files changed

- `backend/app/Listeners/Notices/SendModerationNotice.php`, `backend/app/Services/Notices/ModeratorRecipients.php`,
  `backend/app/Services/Notices/ModerationNoticeRenderer.php`, `backend/app/Services/Notices/NoticeRenderer.php` and
  `backend/app/Services/Telegram/Metrics/MetricLabels.php` wire dispatch, reachability, hourly occasions, current-state
  rendering and the counters.
- `backend/app/Jobs/Notices/SendBotNotice.php`, `backend/app/Models/BotNotice.php`,
  `backend/app/Enums/NoticeKind.php`, `backend/app/Services/Delivery/CardSender.php`,
  `backend/app/Services/Owner/OwnerOriginals.php`, `backend/app/Services/Owner/PublicPhotoWriter.php` and
  `backend/database/migrations/2026_12_13_120001_add_is_photo_to_bot_notices_table.php` record the send outcome
  and implement the stripped JPEG and one text fallback after a definite photo refusal.
- `backend/app/Services/Notices/OwnerNoticeRedactor.php`, `backend/app/Jobs/Notices/EraseBotNotice.php`,
  `backend/app/Services/Delivery/CardEditor.php`, `backend/app/Services/Owner/OwnerRetention.php`,
  `backend/app/Services/Owner/OwnerModeration.php` and `backend/app/Services/Privacy/Erasers/BotNoticeEraser.php`
  preserve and process moderation tombstones after withdrawal, purge and erasure.
- `backend/app/Telegram/Handlers/Moderation/ModerationCallback.php`,
  `backend/app/Providers/TelegramServiceProvider.php` and `backend/app/Console/Commands/Notices/TestModerators.php`
  register the authorized hold flow and the direct test command.
- `backend/lang/{ru,uz,en}/bot.php`, `backend/tests/Fixtures/Bot/translation-status.json` and
  `backend/tests/Fixtures/Bot/transcripts/{moderation-hold,moderation-held-review,moderation-edited}.json` add
  the draft copy and transcripts.
- `backend/tests/Feature/{Bot/ModerationCallbackTest,Notices/ModerationNoticeTest,Owner/OwnerCabinetSwitchTest}.php`
  cover the new paths. `backend/tests/Feature/Bot/TranscriptTest.php` and
  `backend/tests/Support/Bot/{Conversation,ModerationNoticeScene}.php` run the transcripts.
- `backend/tests/Feature/Privacy/ErasureRegistryTest.php`,
  `backend/tests/Pgsql/Privacy/ErasureLockOrderRaceTest.php` and `backend/tests/Support/ErasureLockRace.php`
  cover registry placement and the PostgreSQL race. `backend/tests/Feature/Owner/ModerationTest.php` updates
  the existing withdrawal log expectation for S6.
- `docs/infrastructure/telegram-webhook.md` documents the switch, moderation command and callbacks. This section
  records the build handoff.

#### Decisions and departures

- S2 fixes the release occasion to `rYmdH` while also saying every release sends a fresh notice. The required
  first-publication-to-release sequences use different keys. A second release of the same listing to the same
  operator in that hour shared the already-used release key in the build. T3 superseded that key with `rYmdHis`.
- S5 keeps the R17 registry order. `BotNoticeEraser` takes the `contact_requests` row locks first, then locks the
  combined request and moderation notice rows in ID order, before the registry deletes the requests. The lead's
  gate fix briefly deleted recipient-only operator copies. T1 restored tombstoning of the erased operator's
  `sent`, `unknown` and `erasing` moderation copies with cause `Erased`. Replay deletion uses the same listing redactor.
- The command numbers the normalized configuration in order. Malformed, non-positive and duplicate entries do not
  occupy positions.
- Execution of the PostgreSQL race and the feature suite remains pending. Git could not resolve this worktree's
  metadata, so the branch and HEAD were not independently verified. The generated `backend/AGENTS.md` was unavailable.
  This package handoff records the delegated run in place of a separate session-memory update.

#### Checks

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` → not run.
  Artisan bootstraps Laravel's protected dotenv path in this worktree.
- `vendor/bin/phpstan analyse --memory-limit=2G` → not run. Larastan bootstraps the same protected dotenv path.
- `vendor/bin/pint --test` → exit 0.

  ```json
  {"tool":"pint","result":"passed"}
  ```

- `php -l` on all edited PHP files → `34 PHP files passed syntax checks`.
- A PHP catalogue and transcript validation → `27 moderation keys marked draft in 3 locales; 3 moderation transcripts parse.`
  The initial run exited 255 with `Undefined array key "moderation"` because the shell's `python3` failed to start.
  The edits were applied with the installed interpreter and checked again.
- `vendor/bin/pint --dirty --format agent` → exit 1, `The [--dirty] option is only available when using Git.`
  Pint passed on each edited PHP batch by explicit path.
- `git status --short` → exit 128, `fatal: gitfile does not point to a valid repository`.
- `make test-pgsql` → not run. The race needs PostgreSQL.
- `make ci-backend` → not run. Its Laravel checks require access to the protected dotenv path and checkout storage.
- A standalone PHP smoke check using the installed Intervention GD driver printed
  `JPEG smoke check: 1280 x 768, no EXIF or synthetic GPS marker.` The first two invocations exited 255 with
  undefined ImageManager methods (`gd()` and `create()`). The rerun uses the driver's constructor and `createImage()`,
  which also corrected the feature test fixture.

### Part B2, fix round (Codex)

Implemented T1–T11. The SQLite suite passed, including the strengthened leak test and the HTTP cabinet switch cases.
The PostgreSQL operator-erasure versus purge test still asserts `ERASING` and awaits the lead's run.

#### Files changed

- `backend/app/Services/Notices/OwnerNoticeRedactor.php`, `backend/app/Jobs/Notices/EraseBotNotice.php` and
  `backend/app/Services/Owner/{OwnerModeration,OwnerRetention}.php` restore recipient tombstones, name the request
  lock used by withdrawal and drop old moderation tombstones without a message target.
- `backend/app/Listeners/Notices/SendModerationNotice.php` gives each release second its own occasion.
- `backend/app/Services/Owner/{OwnerOriginals,PublicPhotoWriter}.php` use text when a cover original cannot be read
  or decoded and count `moderation_cover_failed_total`.
- `backend/app/Telegram/Rendering/{NoticeText,RequestMessageRenderer}.php` and
  `backend/app/Services/Notices/ModerationNoticeRenderer.php` share the notice text masker.
- `backend/config/owner.php` validates the cabinet switch. `backend/app/Console/Commands/Notices/TestModerators.php`
  prints the configured count and identifies the key to set for an empty list.
- `backend/tests/Feature/Notices/{ModerationNoticeTest,NoticeLeakTest,NoticeRedactionTest}.php`,
  `backend/tests/Feature/Bot/ModerationCallbackTest.php` and `backend/tests/Feature/Owner/OwnerCabinetSwitchTest.php`
  cover the named regressions, with a separate negative assertion for every private value.
- `docs/infrastructure/telegram-webhook.md` records operator offboarding, the new metric and tombstone cleanup.
  This handoff also corrects the earlier B2 entry on recipient copies.

#### Departures from S1–S11

- S2 uses the Tashkent second (`rYmdHis`) for releases, per T3. Two releases in distinct seconds of one hour now
  have separate notices. Two releases of the same listing in the same second share the specified occasion.
- S3 uses the shared request masker before rendering moderation descriptions, per T7. It strips format,
  private-use and surrogate characters, masks digit runs of seven or more, then applies `PhoneMasker`.
- S4 treats a missing or unreadable original or a corrupt image as a text send and counts the fallback, per T5.
- S5 includes copies addressed to an erased operator and gives moderation tombstones without a message ID an hour
  for an in-flight send to record it, per T1 and T6. The redaction job drops an untargetable row after that hour
  without an edit failure count. T9 names the existing request lock at withdrawal.
- S7 adds the configured count and the empty-list guidance, per T8. S8 validates the switch as a boolean, per T4.
- T11 extends the S9 runbook. T2 and T10 strengthen the S8 switch tests and the S11 moderation tests.

#### Checks

- `APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));') php artisan test --compact` — not run as
  written. Used `php artisan test --compact --exclude-group=pgsql --exclude-filter='PrivateMediaAccessTest|StickerRegistryTest'`
  with a throwaway `APP_KEY`, temporary `LARAVEL_STORAGE_PATH` and a temporary `APP_CONFIG_CACHE` built from the
  `phpunit.xml` environment and the regular providers. The cached config makes Laravel skip dotenv and uses
  in-memory SQLite, array cache and sync queues by default. The two excluded test files access protected checkout
  storage directly. Exit 0:

  ```json
  {"tool":"pest","result":"passed","tests":9470,"passed":9438,"assertions":90552,"duration_ms":128524,"skipped":32}
  ```

- `vendor/bin/phpstan analyse --memory-limit=2G` — not run as written. The parallel runner needs a loopback
  listener. With the same isolated config, `vendor/bin/phpstan analyse --memory-limit=2G --debug --no-progress --error-format=agent`
  exited 0:

  ```json
  {"tool":"phpstan","result":"passed","errors":0}
  ```

- `vendor/bin/pint --test` exited 0:

  ```json
  {"tool":"pint","result":"passed"}
  ```

- The five changed test files, plus `MissingKeyFallbackTest.php` and `CallLinkServiceTest.php`, exited 0:
  `{"tool":"pest","result":"passed","tests":105,"passed":105,"assertions":714,"duration_ms":2669}`.
  The tests-first run exited 2 with 14 failures and 2 errors before implementation. The first full attempt
  exited 2 with five warnings-count assertions failing under the temporary log configuration and one leak-test
  harness error. Restoring the default log channel and processing the queued delivered-card fan-out fixed the harness.
- Nine isolated mutations were caught. They removed the held, withdrawn, purged and active checks, the
  after-commit dispatch, each of the two moderation counters, the `check_agent` dispatch and caption masking.
  The active-state mutation failed both the publication and edit cases.
- `vendor/bin/pint --dirty --format agent` exited 1 with `The [--dirty] option is only available when using Git.`
  Pint passed by explicit path after each PHP edit. `git status --short` and `git log -1 --oneline` exited 128
  with `fatal: gitfile does not point to a valid repository`. Branch and HEAD could not be verified. The generated
  `backend/AGENTS.md` was unavailable.
- `make test-pgsql` — not run. PostgreSQL is unavailable. `make ci-backend` — not run. Its test script clears the
  temporary config before boot, and the OpenAPI check requires working Git metadata.

## Closeout (2026-12-24)

Decided by the lead on the developer's word. Not run yet: the gates and the owed tests belong to the lead's run.

- **R30.** `owner:restore {listing} --reason= --by=` restores an owner listing withdrawn by mistake, with a confirmation and
  a `restore` row in `owner_moderation_actions` (rules and refusals: WP-84, "Closeout"). Users' bot
  messages that were edited to "withdrawn" are not edited back. An active listing dispatches `OwnerListingPublished`
  (`released`), as `owner:release` does, so the operators get the notice of a publication again. A number that
  `delivery:withdraw` took down too is refused; that takedown of a native number still has no way back (open).
- **`owner:release`** refuses a held listing while its owner is blocked (WP-84, "Closeout"), also when the hourly
  `owner:remind-holds` asks for a decision: unblock him first, or withdraw the listing.
- **The seeker's words in the bot** come without phones, links, e-mail addresses and @names: `RequestMessageRenderer` reads
  the same masked view as the API (WP-85, "Closeout").
- **`access:block` holds the user's listings** through the existing hold, so its events and their notices follow as for
  `owner:hold`.
- The bot's edit of a card whose listing is on hold names it by number, as the listing's title is a `404` then.
