# Listing intake API

Collectors such as `telegram.uz` push listings into HOMI. A push stores what the collector sent. It does not publish
a listing or wait for publishing. Use the reconciliation method to check the version HOMI has stored.

## Addresses and token

HOMI gives the base address of each environment together with its token. Every path below follows `/api/v1` of that
address.

Use one collector token per environment. Send it on both methods as `Authorization: Bearer <token>`. HOMI issues the
token on that environment with `php artisan intake:token telegram_uz`. HOMI adds `--name="telegram.uz"` to create a
source that does not exist. The token has the `intake:write` ability and is printed once. Store it as a secret. It lasts
365 days by default. HOMI can set `--days` to a whole number from 1 to 3650.

To rotate, ask HOMI to issue a new token for the same source. Switch the client to the new token while the old one still
works. The old token stays valid until it expires or HOMI revokes it. `intake:token telegram_uz --revoke` revokes **all**
tokens for that source, including any new one, and issues none. To retire a compromised token using that command, HOMI
revokes all tokens first, then issues a replacement. Rotation keeps the source's listing IDs and idempotency keys.

## Push listings

Send `POST /intake/listings` with `Content-Type: application/json`, `Accept: application/json`, and a unique
`Idempotency-Key` header. Use a JSON object with the integer `schema_version` set to `1` and an `items` array of 1 to 100
objects. The batch below contains one daily rent and one long-term rent.

```json
{
  "schema_version": 1,
  "items": [
    {
      "event": "created",
      "external_id": "post-42:0",
      "source_version": 1,
      "occurred_at": "2026-12-27T10:05:00+05:00",
      "moderation_status": "approved",
      "lifecycle_status": "active",
      "post": {
        "channel": {"tg_id": -1001234567890, "username": "example_channel", "title": "Example listings"},
        "message_id": 42,
        "segment_index": 0,
        "url": "https://t.me/example_channel/42",
        "posted_at": "2026-12-27T10:00:00+05:00"
      },
      "text": "Furnished one-room apartment for daily rent.",
      "language": "en",
      "deal_type": "rent",
      "rent_term": "daily",
      "property_type": "apartment",
      "rooms": 1,
      "area_total_m2": 32,
      "area_living_m2": 20,
      "floor": 2,
      "floors_total": 5,
      "has_furniture": true,
      "has_appliances": true,
      "pets": false,
      "price": {"amount_minor": 35000000, "currency": "UZS", "type": "fixed", "negotiable": false},
      "location": {"city": "tashkent", "district": "chilonzor", "lat": 41.28, "lng": 69.20},
      "contacts": [{"phone": "+998001234567", "role": "owner", "is_primary": true}],
      "media": [{"type": "photo", "url": "https://media.example.test/post-42.jpg", "order": 0}]
    },
    {
      "event": "created",
      "external_id": "post-43:0",
      "source_version": 1,
      "moderation_status": "auto_approved",
      "lifecycle_status": "active",
      "post": {
        "channel": {"tg_id": -1001234567890, "username": "example_channel"},
        "message_id": 43,
        "url": "https://t.me/example_channel/43",
        "posted_at": "2026-12-27T10:15:00+05:00"
      },
      "text": "Two-room apartment for long-term rent.",
      "deal_type": "rent",
      "rent_term": "long",
      "property_type": "apartment",
      "rooms": 2,
      "price": {"amount_minor": 50000, "currency": "USD", "type": "fixed"},
      "location": {"city": "tashkent", "district": "chilonzor"},
      "contacts": [{"telegram_username": "example_contact", "role": "agent"}],
      "media": [{"type": "photo", "url": "https://media.example.test/post-43.jpg", "order": 0}]
    }
  ]
}
```

### Item fields

“Listing” means any event other than `withdrawn`. Optional fields accept `null` unless the table says otherwise. Send
dates as ISO 8601 strings with a time zone. Numeric ranges include both ends. HOMI keeps extra fields in the encrypted
event. Use the fields below for behavior the contract defines.

| Field | Type | Required | Meaning and rules | Example |
|---|---|---|---|---|
| `event` | string | Always | `created`, `updated`, `withdrawn`, `duplicate_changed`, `media_added` | `"created"` |
| `external_id` | string | Always | Stable ID at the collector. 1 to 64 ASCII letters, digits, dots, underscores, colons or hyphens | `"post-42:0"` |
| `source_version` | integer | Always | Version of this listing at the collector, at least 1 | `1` |
| `occurred_at` | date string | No | When this change happened at the collector | `"2026-12-27T10:05:00+05:00"` |
| `lifecycle_status` | string | No | `active`, `published`, `sold`, `rented`, `stale`, `withdrawn`, `archived`, `deleted` | `"active"` |
| `moderation_status` | string | No | `pending`, `needs_review`, `auto_approved`, `approved`, `rejected`, `spam` | `"approved"` |
| `post` | object | Listing | Original Telegram post | `{"channel":{"tg_id":-1001234567890},"message_id":42,"posted_at":"2026-12-27T10:00:00+05:00"}` |
| `post.channel` | object | Listing | Channel that carried the post | `{"tg_id":-1001234567890}` |
| `post.channel.tg_id` | integer | Listing | Telegram channel ID | `-1001234567890` |
| `post.channel.username` | string | No | 4 to 32 ASCII letters, digits or underscores. Starts with a letter | `"example_channel"` |
| `post.channel.title` | string | No | Channel title, up to 255 characters | `"Example listings"` |
| `post.message_id` | integer | Listing | Telegram message ID, at least 1 | `42` |
| `post.segment_index` | integer | No | Index when one post contains several listings, 0 to 1000 | `0` |
| `post.url` | string | No | HTTPS link to the post, up to 255 characters. Use `https://t.me/<username>/<message_id>` or `https://t.me/c/<digits>/<message_id>` with an optional numeric topic segment before the final ID, which must match `post.message_id`, and no query or fragment | `"https://t.me/example_channel/42"` |
| `post.posted_at` | date string | Listing | Original post time | `"2026-12-27T10:00:00+05:00"` |
| `post.edited_at` | date string | No | Last Telegram edit time | `"2026-12-27T11:00:00+05:00"` |
| `text` | string or null | Listing | Original post text, up to 12,000 characters. Send `null` when there is no text | `"Apartment for rent."` |
| `language` | string | No | Language code, up to 16 characters | `"uz"` |
| `deal_type` | string | Listing | `sale`, `rent`, `buy`, `rent_wanted` | `"rent"` |
| `rent_term` | string | For `rent` | `long` or `daily` | `"daily"` |
| `property_type` | string | Listing | `apartment`, `house`, `land`, `commercial`, `room` | `"apartment"` |
| `rooms` | integer | No | Room count, 0 to 100. A studio is `1`; HOMI reads `0` as unknown | `2` |
| `area_total_m2` | number | No | Total area in m², 1 to 1,000,000 | `52.5` |
| `area_living_m2` | number | No | Living area in m², 1 to 1,000,000 | `28` |
| `area_land_sotka` | number | No | Land area in sotka, 0.01 to 1,000,000 | `6` |
| `floor` | integer | No | Listing floor, −5 to 200 | `2` |
| `floors_total` | integer | No | Floors in the building, 1 to 200 | `5` |
| `condition` | string | No | Property condition, up to 64 characters. HOMI shows `euro`, `cosmetic`, `none` and `shell` (bare walls) and ignores other words | `"euro"` |
| `building_type` | string | No | Building type, up to 64 characters | `"brick"` |
| `has_furniture` | boolean | No | Whether furniture is included | `true` |
| `has_appliances` | boolean | No | Whether appliances are included | `true` |
| `pets` | boolean | No | Whether pets are allowed | `false` |
| `price` | object | No | Price in the original currency | `{"amount_minor":50000,"currency":"USD","type":"fixed"}` |
| `price.amount_minor` | integer | For `fixed`, `from`, `range` | Amount in minor units, 1 to 1,000,000,000,000,000 | `50000` for USD 500 |
| `price.currency` | string | With `price.amount_minor` | `UZS`, `USD` or `EUR` | `"USD"` |
| `price.type` | string | With price data | `fixed`, `from`, `range`, `negotiable_no_price`, `on_request` | `"fixed"` |
| `price.negotiable` | boolean | No | Whether the stated price can be negotiated | `false` |
| `location` | object | No | Location given by the collector | `{"city":"tashkent","district":"chilonzor"}` |
| `location.city` | string | No, strongly requested | HOMI city or region code, up to 64 characters | `"tashkent"` |
| `location.district` | string | No | District code, up to 64 characters | `"chilonzor"` |
| `location.landmark` | string | No | Nearby landmark, up to 255 characters | `"Near the metro"` |
| `location.lat` | number | With `location.lng` | Latitude in degrees, −90 to 90 | `41.28` |
| `location.lng` | number | With `location.lat` | Longitude in degrees, −180 to 180 | `69.20` |
| `contacts` | array | No | List of up to 10 contacts | `[{"phone":"+998001234567","role":"owner"}]` |
| `contacts.*` | object | Each contact | One contact | `{"role":"owner"}` |
| `contacts.*.phone` | string | No | E.164 form. A plus sign and 8 to 15 digits, first digit nonzero | `"+998001234567"` |
| `contacts.*.role` | string | No | `owner`, `agent`, `agency`, `unknown` | `"owner"` |
| `contacts.*.telegram_username` | string | No | Same format as the channel username, without `@` | `"example_contact"` |
| `contacts.*.is_primary` | boolean | No | Whether this is the main contact | `true` |
| `media` | array | No | List of up to 30 photos or videos | `[{"type":"photo","url":"https://media.example.test/1.jpg"}]` |
| `media.*` | object | Each media item | One photo or video | `{"type":"photo","url":"https://media.example.test/1.jpg"}` |
| `media.*.type` | string | Each media item | `photo` or `video` | `"photo"` |
| `media.*.url` | string | Each media item | HTTPS media URL reachable by HOMI, up to 2048 characters | `"https://media.example.test/1.jpg"` |
| `media.*.sha256` | string | No | SHA-256 of the media bytes, 64 lowercase hex digits | `"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"` |
| `media.*.order` | integer | No | Position in the album, 0 to 1000 | `0` |
| `duplicate` | object | No | Collector's duplicate group information | `{"group":"group-7","master_external_id":"post-42:0"}` |
| `duplicate.group` | string | No | Stable group key, up to 64 characters | `"group-7"` |
| `duplicate.master_external_id` | string | No | Collector ID of the group's main listing, in the `external_id` format | `"post-42:0"` |

Read city codes from `data.cities[].code` in `GET /api/v1/reference`. Use the matching city's `districts[].code` when you
know the district. Send `location.city` whenever possible. HOMI covers all of Uzbekistan, and a listing without a known
city is ineligible to show.

## Events and order

Send the whole current listing on every event except `withdrawn`. Include the current values for photos, contacts,
price and other fields even when only one field changed.

| Event | When to send it |
|---|---|
| `created` | The listing first becomes ready to publish, including during backfill. Wait for moderation and the initial contact, media and duplicate checks. |
| `updated` | The current listing changes, for example after an edit, price change or reactivation. |
| `withdrawn` | The listing is sold, rented, deleted or otherwise no longer publishable. Send `event`, `external_id` and `source_version`. You can also send `occurred_at` and `lifecycle_status`. |
| `duplicate_changed` | The collector's duplicate group or main listing changes. |
| `media_added` | More photos or videos arrive. Send the whole current media list. |

Keep `external_id` stable for the life of a listing, including after withdrawal. Use the collector's stable listing ID,
such as `public_id`. Give separate listings from one Telegram post separate IDs. Increase `source_version` for every
change to that listing. Store the version with the event in your outbox so retries keep it. A counter works even when
two edits happen within the same timestamp. Versions can have gaps.

HOMI compares versions for each pair of source and external ID. A higher version wins, even when it arrives first.
Sending the current version again is a duplicate even if the new body differs. A lower version is stale.
`occurred_at` is for context. A corrected snapshot whose version HOMI already has needs a higher version.

## Idempotency-Key

Generate a new key for each new batch, for example a UUID. Use 8 to 128 ASCII letters, digits, dots, underscores, colons
or hyphens. Store the key and serialized request body together before sending. Retrying means sending the same key and
the exact same body bytes. Even a change in JSON whitespace or in the order of fields changes the body.

Keys are scoped to the collector. HOMI keeps the result for seven days. While it is kept, the same key and body return
the original item results with HTTP `200`. The same key with different bytes returns `409`. After the key expires, HOMI
can process the push again. Its per-listing version checks still apply.

## Answers and retries

A new batch answers `202` with `{"success":true,"data":[...]}`, even if some or all items are rejected. The result array
has one element per item, in request order. The example shows an accepted item.

```json
{
  "success": true,
  "data": [
    {"external_id": "post-42:0", "id": "01JFAKELISTING0000000000001", "status": "accepted", "errors": null}
  ]
}
```

`id` is HOMI's ID of the source listing. A rejected item has `id: null`. Its `external_id` can be null when the input
has no string ID, and strings longer than 64 characters are shortened in the answer. Match results by position.
`errors` is null except on `rejected`, where it maps field paths such as `post.message_id` to arrays of messages.

| Item status | Meaning | Client action |
|---|---|---|
| `accepted` | HOMI stored the event and recorded that version. | Mark the item delivered. |
| `duplicate` | HOMI already has that version. | Mark the item delivered. |
| `stale` | HOMI has a newer version. The old event was stored without applying it. | Mark the item superseded. Reconcile if the newer version was unexpected. |
| `rejected` | This item's fields failed validation. The item was not stored. | Fix it and send it in a new batch with a **new key**. Use the same version if it is still current and HOMI has not recorded it. |

An API error has `success: false`, a machine-readable `code` and a `message`. A validation error also has `errors`.
Use exponential backoff with jitter on `429`, `5xx` and network errors, including timeouts. Retry a push with the
**same key and body**. Stop automatic retries on all other `4xx` responses.

| HTTP status | Meaning | Client action |
|---|---|---|
| `200` | Push replay or successful reconciliation. | Read the results or the listing state. |
| `202` | New push stored with per-item results. | Read every result. |
| `401 unauthenticated` | Missing, invalid, expired or revoked token. | Stop and check the token and environment with HOMI. |
| `403 forbidden` | The token lacks `intake:write` or belongs to a user. | Stop and ask HOMI for a collector token. |
| `403 source_inactive` | HOMI has disabled the source. | Stop and contact HOMI. |
| `404 not_found` | Reconciliation did not find that ID for this source, or the ID format is invalid. | Check the source and ID. If the listing should exist, send its current snapshot. |
| `409 idempotency_conflict` | A key was reused with different bytes. | Check the outbox. Send the original bytes with the original key, or use a new key for a new batch. |
| `413 payload_too_large` | The request body is too big. | Split the batch or reduce the item size. Use new keys. |
| `422 validation_failed` | The batch envelope or `Idempotency-Key` header is invalid. | Read `errors`, correct the request and use a new key. |
| `429 rate_limited` | The source reached its limit. | Wait at least the `Retry-After` time in seconds, then retry with backoff. |
| `5xx` or network error | The push may already have been stored. | Retry with backoff. |

## Limits and backfill

A batch can contain at most 100 items. The HTTP body can be up to 5 MB (5,242,880 bytes). The limit is 600 requests per
minute per source, shared by pushes and reconciliation. Requests that fail body validation also count toward that limit.

For the initial backfill, send the current approved and active listings as `created`, with their stable IDs and current
versions. Use ordinary batches and pace them below the request limit. Save your progress and keep sending new changes
through the same outbox. A late backfill item cannot replace a newer version. Store the per-item results and reconcile
any unexpected versions or missing listings.

## Reconciliation

Send `GET /intake/listings/{externalId}` with the collector's bearer token and its own `external_id` in the path.
Encode it as a URL path segment. A missing ID and another collector's listing both return `404`.

```json
{
  "success": true,
  "data": {
    "id": "01JFAKELISTING0000000000001",
    "external_id": "post-42:0",
    "source_version": 1,
    "status": "active",
    "first_seen_at": "2026-12-27T05:05:01+00:00",
    "last_event_at": "2026-12-27T05:05:01+00:00"
  }
}
```

`active` means the latest accepted event was a listing snapshot. `withdrawn` means it was a withdrawal. These are intake
states. Both timestamps are HOMI's receive times. An old event or replay does not advance `last_event_at`.

## What HOMI stores and shows

HOMI stores raw events encrypted, including phone numbers in contact fields or post text. The raw event is deleted after
90 days. Phone numbers are shown only through HOMI's contact method when a listing is published. Intake responses and
reconciliation contain no phones or post text.

An accepted event is processed within seconds. HOMI shows a listing when all of this holds, and hides it again when an
event says otherwise:

- `moderation_status` is `approved`, `auto_approved` or absent, and `lifecycle_status` is `active`, `published` or absent;
- the deal is `sale` or `rent` (demand posts, `buy` and `rent_wanted`, are stored and never shown), and the property type
  suits it: `land` is only for sale, `room` only for rent, and `commercial` is not for daily rent;
- the city is known: from `location.city`, else from a district only one city has, else from the point, else from the
  city HOMI set for the channel;
- the channel's admin has not asked HOMI to leave the channel out, and no contact of the listing has asked HOMI to remove
  the phone. Such a push is still answered `accepted`, but HOMI keeps nothing of its content;
- HOMI got an event of the listing within the last 60 days: send an `updated` event for a listing that is still open.

A price in `EUR`, `on_request` or `negotiable_no_price` is shown as no price. A district HOMI does not know is left out;
the listing is still shown. Photos appear once HOMI has made its own copy, so the media host has to be agreed with HOMI
first.

A listing that left the feed keeps its number for 90 days with its text, phone and photos; after that they are erased.
An event that brings it back sends the whole listing, so nothing is lost.
