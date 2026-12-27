# WP-112: a removal reaches the sent cards

Status: REVIEW. Follows WP-109 (K2). Found on 2026-12-27 while the privacy texts of WP-107 were compared with the code.

## The defect

`intake:remove-phone` and `intake:channel --opt-out` raised `ListingWithdrawn` with the cause `takedown`, and no message was
edited. `EditCardWithdrawn` and `EditDigestWithdrawn` edit for that cause only when `TakedownListingSource::isTakenDown()` is
true, and a removal set no mark. The test of WP-109 faked the event, so it saw the event and not the missing edit. The daily
`delivery:recheck-delivered` still changed the cards of the last 14 days, but the author's phone stayed in the phone replies.

## Decided by the lead

- **M1. `channel_listings.removed_at`.** A removal sets it, `isTakenDown()` reads it. It is not the shared mark
  `listing_marks.taken_down_at`: that one is an operator's decision and no push lifts it.
- **M2. The mark ends by itself.** When the phone is allowed or the channel is taken again and the post is pushed, the listing
  returns under its number and `removed_at` is empty.
- **M3. One repeat after five minutes** (`RepeatTakedownFanOut`), as `delivery:withdraw` does.
- An expiry and the purge after 90 days set nothing: they are not a removal.

## Left open

- A post without a phone cannot be erased on request: `delivery:withdraw` hides it, the text and photos go with the ordinary
  periods, and `GET /listings/count` still counts it.
- `intake:channel --opt-out` asks for no confirmation and writes no audit row.
- Listings removed before this migration carry no `removed_at`. No server had channel listings then.

## Checked

`ChannelCardsTest` runs the real edit of a card and of a phone reply for both commands, and the return of a listing.
