# WP-66 — Rich card style

| Field | Value |
| ----- | ----- |
| Stage | C (the bot) |
| Status | TODO — waits for Q-BOT-046 |
| Depends on | WP-53 (the card renderer and `CardSender`), WP-57 (sending, the card log, the withdrawn edits, the native card sample) |
| Size | not estimated until Q-BOT-046 is answered |
| Behaviour reference | `03` SCR-048, `04` §3.10, BOT-085; DEC-57; Q-BOT-046 |
| Needs from the production track | not known yet |

## Goal

The bot renders a listing card in the user's saved `card_style`: `classic` (WP-53, built) or `rich`, built from the
legacy Mini App's mock (DEC-57: both styles ship in Wave 1). Every send path — radar pushes, cards opened from a
digest, starter lists, by number, from `/fav`, by deep link and the sample card of `POST /settings/card-sample` —
passes the recipient's style.

## Why a package of its own

WP-57 decision B1 (2026-12-13). The mock shows photos that swipe inside the card together with buttons. The Bot API
offers that in one message only through `sendPaidMedia` (paid media) or the new `sendRichMessage` (Bot API 10.3,
2026-08-24); a media group carries no inline keyboard. Q-BOT-046 (the Telegram version floor and what an older client
receives) decides the shape. Whatever it is, the card log keeps one message per copy, or WP-57's withdrawn edits
(`CardEditor`, the digest re-render, the press on a dead copy) are extended in this package.

## Open

- Q-BOT-046, answered against the Bot API documentation and a test on the oldest supported clients.
- Then: the layout (price heading, bold title, market line, Район / Метро / Площадь / Сдаёт, expandable description,
  button rows [📱 📍] [🔗 ⭐] [… ]), the caption limits, the withdrawn variant, tests, and the specification of steps.
