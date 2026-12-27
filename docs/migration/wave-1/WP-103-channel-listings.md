# WP-103 — channel listings: from the intake to the feed

Depends on: WP-100, WP-102. Decisions: DEC-52, DEC-154, DEC-155. Next: photo copies, duplicates and medians (WP-104).

WP-102 stores what a collector pushes. This package turns the events into listings and shows them through the `native`
driver beside the owners' own. No default changes: a server shows them once its `source.listings.*` features are on
`native`.

## Decided by the lead

- **C1. A table of their own.** `channel_listings`, with `source_channels` and `channel_listing_photos`. The owners' table
  holds consents, checks and requests that a channel's post does not have.
- **C2. Numbers from 1 000 000** (`intake.number_start`), below the owners' floor of 10 000 000. `ListingNumber::isNative()`
  is false for them, so favourites, history, reports, blocked authors, radars and the contact quota treat them as the
  harvested listings they already know. In the contract `origin` is `legacy`, which means "harvested".
- **C3. One event, one job, one listing.** `ProcessIntakeEvent` (queue `ingest`) locks the source listing and writes the
  listing, its row in `listing_refs` and its photo rows in one transaction. An older version changes nothing, a second run
  changes nothing. `intake:process` picks up what a lost job left; `--failed` takes failed events again.
- **C4. Shown** when approved (or without a moderation status), active, for sale or for rent, of a type that suits the
  deal, in a known city, and of a channel that has not opted out. The event keeps the reason otherwise (`no_city`,
  `demand`, `not_approved`, …).
- **C5. The place.** The city: the code sent, else a district only one city has, else the boundaries, else the channel's
  city (`intake:channel @name --city=`). The district by code, then by its names, then by `intake.district_aliases`; an
  unknown one is left out.
- **C6. The price.** Dollars as they are, soums by HOMI's rate, euros as no price. `intake:reprice` follows the rate
  after `owner:reprice`. The history gets an entry when the asked price changes, not when the rate does.
- **C7. The author.** The primary contact with a phone. The key is `AuthorKey::forPhone()`, or the channel when no phone
  is given; with a phone and no secret there is none, so nobody blocks a whole channel by mistake.
- **C8. The phone.** `text` and `phone` are ciphertext. Only `ChannelListingSource::contact()` reads the phone, for
  `POST /listings/{number}/contact`. Texts and landmarks are masked, without the last two digits. Failed queries on
  these tables never carry their values (`PersonalWrites`), and Telescope does not keep them.
- **C9. One order.** Filters, order and position are in SQL; the driver merges the two streams by `FeedSortKey`, and one
  cursor position continues both. "Below the market" and the order by it look at the 5 000 newest matches, because the
  verdict is counted in PHP.
- **C10. After the feed.** A withdrawn, rented or sold listing answers a card without text, contact, point and photos.
  After 90 days `intake:purge` erases the text, the phone, the author, the landmark, the point and the photos.
- **C11. A channel can leave.** `intake:channel @name --opt-out` erases its listings and events at once and stores no
  content of new ones (WP-105).

## Not here

- Photo copies, duplicates, HOMI's own medians: WP-104. Until then a channel listing has no photo.
- Translation of the text, the owner or realtor tag by a model, metro stations and zones.
- The landing: it speaks of the owners' own listings (WP-101).

## Done when

- A pushed post reaches the feed, the card and the contact, and leaves them when it is withdrawn
  (`ChannelListingJourneyTest`).
- Every page of the mixed feed gives each listing once in every order, on SQLite and on PostgreSQL.
- No digit of the phone is in an answer before the contact is asked for.
