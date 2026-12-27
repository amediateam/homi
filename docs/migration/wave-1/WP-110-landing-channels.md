# WP-110 — the landing over channel listings

Depends on: WP-101, WP-103, WP-105. Source: `docs/launch/plan.md` §4.

The `native` landing counted the owners' listings only, so on the day of the launch the site would look empty. Now its numbers,
map and districts count the channels' flats too. The answers keep their shape; the site itself does not change.

## Decided by the lead

- **L1. Which flats.** The rules of WP-101 (N2): a flat in Tashkent with a dollar price and a number of rooms, without a takedown
  mark. A repeat joined to another post is not counted (WP-104).
- **L2. Rent and sale.** The owners have rent only, the channels have both. So the sale map and `showcase.sale` are no longer empty;
  medians and bargains stay for rent.
- **L3. The database counts, PHP does not.** The numbers come grouped by district and rooms; only the 6 newest flats and the 300
  newest pins inside the map image are read. Answers are cached for a minute, as before.
- **L4. `is_owner`** says what the post says: an owner, an agent, or `null` when it is not known.
- **L5. What never leaves:** the phone, the text, the channel and the address of the post. A landmark with a masked number or a
  contact is left out whole. One photo is shown, HOMI's own copy.
- **L6. The switch of the owners' listings** (`owner.public`) no longer empties the site: the channels' flats stay.

## Left open

- The privacy text does not say yet that a channel's flat is shown on the site: WP-107.
- No query plan was read with real volumes. The feed index covers the city, the deal and the date.
