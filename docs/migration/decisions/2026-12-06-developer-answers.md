# Developer's answers of 2026-12-06

Conventions: [`../README.md`](../README.md). The record of the two questions asked on 2026-12-06 during WP-53 (listing
cards in the bot); the security reviews of WP-53 part A (F4) and part B (F2) had found them. Each answer is quoted in
Russian as the option chosen. They are **decisions of the developer**, registered in
[`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-126 and DEC-127.

## Whether the bot's card opens count toward the daily cap (DEC-126)

Question (asked in Russian): by a number from the radar list or the favourites (`ln`) the bot shows a full card —
photos, the address on the map, the description. The Mini App counts such opens toward the daily cap of DEC-104 (100
different full cards per user in 24 hours); the bot does not, so the security review called it a scraping channel of
up to 30 cards a minute. Cards the bot sends on its own for radars (WP-57) do not count in any case. What should happen
to the opens by a press?

Options:

- The shared cap (recommended): a card opened by a press in the bot counts toward the same cap of 100 different cards a
  day as in the Mini App, the same card once; past the cap the bot answers a short text about the daily limit (a new
  key, uz/en drafts).
- A cap of the bot's own: a separate daily cap for the bot only (for example 100 a day), not linked to the Mini App.
- No cap: as now, only the bot's general limit of 30 actions a minute.

Answer: «Общий лимит (Рекомендуется)». Registered as **DEC-126**. Consequences:

- WP-53 counts every full card the user opens by a press in the bot (`ln` from the radar list or `/fav`) with the
  marker and counter of `CountListingOpens` (`rate_limits.listing_opens_per_day`, DEC-104); a listing already counted
  that day, in the bot or the Mini App, is not counted again. Decided once per update, so a retry neither counts again
  nor loses an allowed open.
- Past the cap no card is sent; the bot answers `bot.card.daily_limit` (a toast for a button).
- Not counted: the cards of radar deliveries (WP-57), the listing hand-off of WP-52 (a preview, DEC-105) and the
  `/fav` list itself (previews).

## Whether the bot's rented and realtor marks count toward the daily report cap (DEC-127)

Question (asked in Russian): the card buttons «Уже сдано» and «Это риелтор» (the second still behind a flag). In the
Mini App such marks are capped at 30 a day (`v1-reports`); the bot has only its general limit of 30 presses a minute,
as the specification intended. The security review found a risk: a few accounts can mark dozens of listings a minute
rented or realtor, and three votes are enough to hide a listing or mark its author a realtor. How should the bot's
marks be capped?

Options:

- The shared cap (recommended): the bot's rented and realtor marks count toward the same cap of 30 a day as in the Mini
  App; past it the bot shows a short toast and writes no mark; withdrawing a mark («↩️ Не сдано») is not counted.
- A cap of the bot's own: a separate cap for the bot's marks only (for example 30 a day), not linked to the Mini App.
- As in the specification: only the bot's general limit of 30 presses a minute.

Answer: «Общий лимит (Рекомендуется)». Registered as **DEC-127**. Consequences:

- WP-53 counts `rt:1` and `ag:1` with the per-day counter of the Mini App's `v1-reports` limiter, once per update;
  past the cap no vote is written and the bot answers the toast `bot.card.report_limit`. `rt:0` and `ag:0` are free.
