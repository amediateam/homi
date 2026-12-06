# Developer's answers of 2026-12-06

Conventions: [`../README.md`](../README.md). The record of the question asked on 2026-12-06 during WP-53 (listing
cards in the bot); the security review of WP-53 part A had found it (F4). The answer is quoted in Russian as the option
chosen. It is a **decision of the developer**, registered in
[`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-126.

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
