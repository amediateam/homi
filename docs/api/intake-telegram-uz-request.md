# What HOMI needs from `telegram.uz`

For the maintainer of `telegram.uz`. A request, not yet a contract: HOMI's intake is not built, so paths and field names
may still change. Background and the data model audit: [`intake-sources.md`](intake-sources.md). Accepted values:
`backend/config/intake.php`.

## Delivery

- Push over HTTPS to `POST /api/v1/intake/*` with a HOMI token (ability `intake:write`); batches of at most 100.
- An `Idempotency-Key` on every request; retries with backoff until HOMI accepts.
- Events: `created`, `updated`, `withdrawn` (sold, rented, post deleted), `duplicate_changed`, `media_added`.
- A backfill of the listings that are already approved.

## One listing

| Group | Needed |
|---|---|
| Identity | `external_id` (stable), `source_version` (grows with every change) |
| Post | channel (Telegram id, username, title), message id, segment index, post link, `posted_at`, edit time |
| Text | the post's text as written, its language |
| Classification | deal type, property type (including `room`), rooms, areas, floor, floors |
| Rent term | `long` or `daily` for every rent listing |
| Price | amount in minor units, currency, price type, negotiable |
| Location | district slug, landmark, coordinates when known |
| Contacts | phone in E.164 (HOMI hashes it with its own key), role, Telegram username |
| Photos | every photo of an album, in order: URL reachable by HOMI and `sha256` |
| Status | moderation and lifecycle status |

## Also

- A reparse must not undo a manual moderation decision.
- Channels can be added in bulk, and a channel's admin can have it removed.
- A production deployment.

## To agree on

The list of channels and the cities they cover (HOMI launches with every region of Uzbekistan, DEC-155, so channels are needed country-wide); the dates for the first test push and for production.
