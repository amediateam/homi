# WP-66 — Rich card style

| Field | Value |
| ----- | ----- |
| Stage | C (the bot) |
| Status | WAITING (merged with its tests in #288 on 2026-12-25, switched off: `BOT_RICH_CARDS`; owed: one real `sendRichMessage` answer, the device pass below and the client floor of Q-BOT-046) |
| Depends on | WP-53 (the card renderer and `CardSender`), WP-57 (sending, the card log, the withdrawn edits, the native card sample) |
| Size | about 700 changed lines without tests |
| Behaviour reference | `03` SCR-048, `04` §3.10, BOT-085; DEC-57; Q-BOT-046 |
| Needs from the production track | the additive migration `add_is_rich_to_bot_listing_messages_table` (a boolean with a constant default) and, after the device pass, `BOT_RICH_CARDS=true` with a Horizon restart: that also shows «Вид карточек» in the Mini App |

## Goal

The bot renders a listing card in the user's saved `card_style`: `classic` (WP-53, built) or `rich`, built from the
legacy Mini App's mock (DEC-57: both styles ship in Wave 1). Every send path — radar pushes, cards opened from a
digest, starter lists, by number, from `/fav`, by deep link and the sample card of `POST /settings/card-sample` —
passes the recipient's style.

## Why a package of its own

WP-57 decision B1 (2026-12-13): the mock shows photos that swipe inside the card together with buttons, and the answer to
Q-BOT-046 decides the shape.

## What the Bot API gives (read on 2026-12-24)

- `sendRichMessage` exists since Bot API 10.1 (2026-06-11); the form used here, `rich_message.blocks`, since 10.2
  (2026-07-14). WP-57 and the first version of this file said 10.3: that release added the buttons inside the body,
  which this card does not use.
- One message holds a slideshow of photos, a heading, a table, a block that opens on a tap, and an inline keyboard in
  `reply_markup`. Limits: 32 768 characters, 500 blocks, 50 media. A photo is a `file_id`, an address or an upload.
- `editMessageText` with `rich_message` replaces the body; `editMessageReplyMarkup` the keyboard alone.
  `editMessageCaption` is not documented for a rich message and is never used on one.
- Ruled out: `sendPaidMedia` (the reader would pay), `sendMediaGroup` (no keyboard), `sendWidget` (no network images).
- **Not documented** (the open part of Q-BOT-046): the oldest client that shows a rich message, what an older one shows,
  and how a refusal is worded. No field tells the bot the client's version, so it cannot choose `classic` by itself.

## Design

- **Switch.** `bot.card.rich` (`BOT_RICH_CARDS`), off by default: every new card is then `classic`, as before.
- **The Mini App offers «Новый» only while the switch is on.** `GET /reference` gives it as `rich_cards_enabled`
  (`bot.card.rich`, HOMI's own for every driver, always present), beside `radars_enabled` and `owner_enabled`; the client
  reads anything but `true`, a missing key included, as off (`useReference().richCardsEnabled`). While it is off:
  - one style is left, so there is nothing to choose: the settings show no group «Чат с ботом» (its only row is «Вид
    карточек») and `/settings/cards` gives way to `/settings` (`CardStyleRoute`). A page with «Классический» alone was
    the other way: its hint speaks of the new style, and its one use would be the sample button;
  - nothing else leads to the choice: no nudge, launch link or bot button names it, and `features` never announces it
    (DEC-57);
  - a saved `rich` stays saved. No screen writes `card_style`, `GET /settings` still answers it, and it works from the
    first card after the switch. `PATCH /settings` accepts both styles as before, for a client that read the old value;
  - `POST /settings/card-sample` sends the classic card to a user who saved `rich` and answers `sent: true`: the sample is
    the card the bot sends then. No screen of the Mini App asks for one while the switch is off.

  A running app follows a change of the switch when its copy of the reference data expires, normally within about ten
  minutes (`REFERENCE_LIFE`, as for the radars). The default end-to-end run has the switch on (SCR-048), the
  `@radars-off` run has it unset.
- **Layout** (`RichCardRenderer`): photos, price as a heading, title in bold with the deal, market line, the table
  Район / Метро / Площадь / Сдаёт (Продаёт for a sale), «📝 Описание» collapsed, the publication line. The stub marker, the
  radar's heading and the viewer's rented line stand above the price; repair, deposit, the summary and the post inside
  the description. A row without a value is left out, and so is a line of the post made only of invisible characters.
  The owner is named only where the source or HOMI says so: `is_owner`, or, while that is unknown, a confirmed number or
  a listing the owner placed himself (`owner_self`, as the Mini App's mark). A realtor or an unknown author has no row.
- **Buttons** (`ListingCardKeyboard::rich()`): [📱 📍] [🔗 ⭐], then the rest of the classic keyboard. No photo button.
- **Field names** of the Bot API stand in one class, `RichBlocks`. At most `bot.card.rich_photos` (10) photos.
- **Sending** (`CardSender`): rich, else the classic cover from its address, else a text — three calls at most, the
  budget of `TelegramRadarSender`. The sample takes one call, so a refused rich sample answers `sent: false`.
- **A refused listing goes classic for an hour.** A `400` of `sendRichMessage` marks the listing (`tg:rich-refused:<number>`,
  `CardSender::RICH_REFUSED_SECONDS`; the number only, no user), and its next cards skip the rich attempt. Telegram does
  not name the bad photo, so without the mark every recipient would cost a refused call. The sample ignores the mark (it
  shows the chosen style) but a refused sample sets it; a redraw neither reads nor sets it.
- **The copy keeps its kind.** `bot_listing_messages.is_rich` and the pressed message decide how a copy is edited, never
  the user's present style or the switch. `is_rich` is written only when true, so a classic card needs no new column.
- **Redraw of a pressed copy** (`CardSender::rerenderRich()`), two calls at most:
  - a favourite, realtor or lost-point press edits the keyboard alone, unless the copy shows the rented state: its
    keyboard is not given or holds `rt:0`, or its body has the rented line. Then the whole body is redrawn, so a mark
    withdrawn elsewhere leaves no false «Сдано»;
  - a whole redraw refused with a plain `400` is followed by the new keyboard alone: the old body and its photos stay,
    but `↩️ Не сдано` appears, so the mark can be undone. It is never repeated without photos;
  - "photos gone" is ignored where the copy shows photos: the `file_id`s still work. With no input for any photo, the
    keyboard alone is edited. A copy that shows no photo is redrawn whole.
- **Withdrawal and takedown** (`CardEditor`): the body becomes the title and the notice, or the notice alone; the photos go
  with the old body. A takedown refused with a plain `400` is tried once more as a plain `text` (two calls at most; that
  `text` may replace a rich body is read from «edit text, rich and game messages», not proven). One message per copy
  stays true, so the log and the fan-out of WP-57 are unchanged.

## Tests

Merged with the code in #288, after a green CI. Two differences from the list: `ownerSelf` is covered in
`tests/Feature/Bot/Card/ListingCardDataFactoryTest.php`, not in the unit file, and no case of its own shows that with the
switch off the refusal mark is not read.

- `tests/Feature/Bot/Card/RichCardRendererTest.php`: each block, each missing value, the three languages, the owner row
  for `true`, `null` and `false`, for `null` with `owner_verified` and with `owner_self`, and never for `false` with either;
  a post of more than 60 lines and of more than 4 000 characters; lines of only NBSP, U+200B, U+2800 or U+FE0F dropped and
  a line of one emoji kept; no HTML entity in a text. The classic card is the same with and without `owner_self`.
- `tests/Feature/Bot/Card/RichCardSenderTest.php`: the switch off; every origin; no photo, one, more than ten; a refusal
  with cached and with fresh photos (three calls at most); the cached `file_id`s after a send; `403`. After a refusal the next card of
  the listing, for another user too, makes no `sendRichMessage`, and does again an hour later; another listing is not
  affected; with the switch off the mark is not read. A classic send never names `is_rich` in its insert.
- `tests/Feature/Bot/Card/RichCardPressTest.php`: every button on a rich copy, with the style changed since, and on an
  inaccessible message (the kind comes from the log). ⭐ edits the keyboard alone; it redraws whole when the mark was
  withdrawn elsewhere (`rt:0` in the keyboard), when only the body still says rented, and when no keyboard is given.
  «Уже сдано» and «Не сдано» refused with a `400`: `editMessageText`, then one `editMessageReplyMarkup` with the new
  button, no third call, the `file_id`s dropped; no second call after "not modified", "not found" or "can't be edited".
  The "photos gone" flag with cached `file_id`s keeps the photos; no input for any photo edits the keyboard alone; a copy
  without photos is redrawn whole. A redraw goes rich although the listing is marked "send classic", and sets no mark.
- `tests/Feature/Delivery/RichWithdrawnEditTest.php`: source, takedown, a takedown after a source edit. A
  takedown refused with a plain `400` sends the notice once as `text` and ends `edited_takedown`; both refused end
  `edit_failed`; "not found" and a refused source edit make no second call.
- `tests/Feature/Api/V1/CardSampleTest.php`: a rich sample, a refused one, an unknown outcome logged with `is_rich`; a listing
  marked "send classic" still gets one rich call, and a refused sample stays one call.
- `tests/Unit/Telegram/IncomingUpdateTest.php`: `callbackMessageButtons()` and `callbackRichMessage()`, given and missing.
- `tests/Unit/Telegram/ListingCardDataTest.php`: `ownerSelf` from the answer.
- `tests/Feature/Api/V1/ReferenceContractTest.php`: `rich_cards_enabled` follows `bot.card.rich`, and nothing else of the
  answer changes with it; the legacy driver's answer has it too (the shape is in `ContractShapes`).
- `tests/Feature/Api/V1/SettingsTest.php`: with the switch off `PATCH {card_style: "rich"}` is saved, and a patch of
  another key leaves a saved `rich`. `CardSampleTest` already sends the classic sample to a user with `rich` saved.
- `frontend/app/tests/reference/useReference.test.tsx`: `richCardsEnabled` for `true`, `false`, a missing key, `"true"` and no
  reference data. `tests/settings/SettingsScreen.test.tsx`: off or missing, no group «Чат с ботом», also with `rich` saved;
  it appears when the data arrives with the switch on. `tests/settings/CardStylePage.test.tsx`: off, no option and no sample
  button. `tests/settings/CardStyleRoute.test.tsx` (new): one replace to `/settings` when off and after a failed read, none
  before the data is there (the frame stands, without options) or when on, `updateSettings` never called.
- `frontend/app/e2e/cards-off.spec.ts` in the `@radars-off` run: `/settings/cards` ends on `/settings` and the list has
  no row `cards`.
- The new texts in `txt-keys.json` and `translation-status.json` (`draft`), and the `card`
  keys in `BotConfigTest`.

## Device pass, before `BOT_RICH_CARDS` is switched on

On the staging bot, with the Android, iOS, Desktop and web clients, current and the oldest in use:

1. The sample card with 0, 1, 2 and 10 photos: the photos swipe, open full screen, and stay within the bubble. Open client
   reports name a first photo wider than the bubble (`bugs.telegram.org/c/63705`, `/c/63706`) and blank slides on Android
   (`/c/68122`). If they show, the price goes above the photos.
2. The table, the collapsed description and its lines; the notification and chat-list text.
3. Each button; ⭐ twice; «Уже сдано» and back.
4. A withdrawal and a takedown with the chat open: the photos must be gone. iOS 13.0 is reported to keep the old ones until
   the chat is opened again (`/c/66757`).
5. A takedown sent as plain `text` over a rich copy: Telegram accepts it and the photos are gone.
6. What a client without rich messages shows. Telegram Web is reported to show «not supported».

## Open

- Q-BOT-046: the client floor, from the device pass; what the legacy bot sends, from the operator.
- `UpdateRedactor::KINDS` and `IncomingUpdate::USER_CONTENT` do not name `rich_message`: one a user writes to the bot is
  stored as kind `other`.
