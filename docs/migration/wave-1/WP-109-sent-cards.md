# WP-109 — cards already sent follow a channel listing that left

Depends on: WP-105, WP-57. The privacy text promises that a card in a chat changes to «Объявление снято» when its listing is
taken down. Until now that worked for the old source and for the owners' listings, not for the channels' ones.

## Decided by the lead

- **K1. The writer tells the chats** (`ChannelCards`), at the moment a listing leaves: closed or withdrawn by its source, not
  publishable any more, or silent for 60 days. Only a number that some chat has raises the event `ListingWithdrawn`.
- **K2. A removal takes the whole message down.** When a phone or a channel is removed (WP-105), the cause is `takedown`: the
  card loses its content and the phone replies go too. As merged, only the event went out and no message was edited: closed by
  [WP-112](WP-112-removal-cards.md).
- **K3. `delivery:recheck-delivered` works on the `native` driver as well.** It finds a card that was sent while its listing was
  leaving. The guard against a half-broken source stays for the old one only: a whole channel may really leave at once.
- **K4.** A card names one post. When that post closes and the same flat is still offered by another one, the card says
  that the listing is closed.

## Left open

- The recheck looks at cards of the last 14 days and at 500 numbers a run, as before.
