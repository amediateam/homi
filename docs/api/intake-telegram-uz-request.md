# What HOMI needs from `telegram.uz`

For the maintainer of `telegram.uz`. HOMI's intake is built. Use the [intake API contract](intake.md) to build the
client. The [source audit](intake-sources.md) explains where the data comes from.

## Delivery

- Push over HTTPS to `POST /api/v1/intake/listings` with a HOMI bearer token with `intake:write`. Send at most 100 items.
- Use an `Idempotency-Key` on every push. Retry `429`, server errors and network errors with backoff and the same key
  and body. Fix rejected items and send them with a new key.
- Send `created`, `updated`, `withdrawn`, `duplicate_changed` and `media_added` to the same method. Send the whole
  current listing for every event except `withdrawn`.
- Backfill active listings that are already approved. Check stored versions with `GET /api/v1/intake/listings/{externalId}`.

## One listing

| Group | Needed |
|---|---|
| Identity | `external_id` (stable), `source_version` (grows with every change) |
| Post | channel (Telegram id, username, title), message id, segment index, post link, `posted_at`, edit time |
| Text | the post's text as written, its language |
| Classification | deal type, property type (including `room`), rooms, areas, floor, floors |
| Rent term | `long` or `daily` for every rent listing |
| Price | amount in minor units, currency, price type, negotiable |
| Location | `location.city` from `GET /api/v1/reference` whenever known, with district code, landmark and coordinates when available |
| Contacts | phone in E.164, role, Telegram username. HOMI encrypts the raw event |
| Media | every photo or video in order, with an HTTPS URL reachable by HOMI and `sha256` when available |
| Status | moderation and lifecycle status |

## Also

- A reparse must not undo a manual moderation decision.
- Channels can be added in bulk, and a channel's admin can have it removed.
- A production deployment.

## To agree on

The list of channels and the cities they cover (HOMI launches with every region of Uzbekistan, DEC-155, so channels are needed country-wide); the dates for the first test push and for production.
