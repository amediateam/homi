# WP-102 — the listing intake for collectors

Depends on: WP-97, ADR-0009. Decisions: DEC-154, DEC-155. Next: processing and publishing channel listings.

DEC-154 takes the listings of Telegram channels from `telegram.uz`. The collector pushes the current state of each
listing into HOMI. This package receives the pushes and gives the collector a way to check the version HOMI holds.
The [client contract](../../api/intake.md) gives the fields, examples and retry rules.

## Decisions

- **L1. A source has its own token.** Both routes use Sanctum, the `intake:write` ability and an active `Source`.
  The user access gate is outside these routes. The source owns the listings and shares a single limit of 600 requests
  per minute across both methods.
- **L2. HOMI issues the token in each environment.** `intake:token <source>` prints the token once and stores its hash.
  An unknown source needs `--name`. The default lifetime is 365 days. `--days` takes a whole number from 1 to 3650.
  A new token leaves earlier ones valid. `--revoke` ends all tokens of that source and issues none.
- **L3. One push method.** `POST /api/v1/intake/listings` takes schema version 1 and 1 to 100 items, up to 5 MB of
  request body. Every event except `withdrawn` carries the current listing. Withdrawals need only the event, ID and
  version. Every rent names its term, `daily` or `long`.
- **L4. One key per batch.** The push requires an `Idempotency-Key`. HOMI stores the hash of the body bytes and the
  per-item results under the source and key in the same transaction as the events. A fresh batch answers 202. A replay
  of the same bytes answers 200 with the stored results. Other bytes with the same key answer 409.
- **L5. Versions belong to the source.** A listing is unique by source and `external_id`. HOMI locks the listing rows
  in external ID order. A newer version is accepted, an equal version is a duplicate, and an older one is stale.
  Stale events are kept without changing the listing. A rejected item gives field errors while other items go on.
  The results follow the batch order.
- **L6. Reconciliation uses the collector's ID.** `GET /api/v1/intake/listings/{externalId}` returns HOMI's ID,
  the collector's ID and version, the intake state, and the first and last accepted receive times. A foreign listing
  answers 404 like an unknown one. The state is `active` or `withdrawn`.
- **L7. The raw event is private.** HOMI encrypts the payload, including any phone numbers and text. Telescope does
  not keep intake requests. The intake log carries counts and names of invalid fields. The operational purge deletes
  raw events after 90 days and stored push results after seven days.

## Not here

- The collector's outbox, retry worker and backfill job. The contract gives them the steps to follow.
- The worker that turns raw events into public listings. Approval, a known city and an offer are needed for a
  listing to show. Demand posts stay outside the public feed. Phone disclosure goes through HOMI's contact method.
- Copying photos, resolving districts, matching across sources, calculating medians and feeding radars.

## Done when

- Both methods require an active collector's token. A user token fails even with the intake ability. The rate and
  byte limits hold, and a bad push envelope returns field errors.
- The command issues a working, expiring token, requires a name for an unknown source and revokes all of that
  source's tokens when asked.
- Replays return the same result, a reused key with other bytes is refused, and older versions cannot replace newer
  ones. A mixed batch returns each result in order, and a new version can withdraw a listing.
- Reconciliation returns the stored state for the source alone. The raw event is encrypted, and no intake request is
  kept by Telescope.
- The collector has the contract for a daily and a long rent, backfill, retry and reconciliation.
