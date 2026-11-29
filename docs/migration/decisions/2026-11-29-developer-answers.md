# Developer's answers of 2026-11-29

Conventions: [`../README.md`](../README.md). The record of the questions asked on 2026-11-29, while WP-46 (radar
matching and delivery planning) and WP-47 (action log, analytics, retention, erasure) were being built. Each answer is quoted in Russian as the option chosen.

## A send whose outcome is unknown (DEC-114)

Question (asked in Russian): what happens when a worker dies in the middle of a send and nobody knows whether the card
reached Telegram? As built (AM-134), a stuck item was sent again after 5 minutes — twice rather than never. The
security review of WP-46 found that the same rule made a card go out every 5 minutes without end when the sender
failed after the card had left. The reviewer proposed a `sending_at` mark written just before the send.

Options:

- At most once (recommended): a `sending_at` mark before the send. A claim that went stale before the mark is sent
  again; one that went stale after it (an unknown outcome) is marked failed and never sent again. This keeps the
  specification's rule "never delivered again", at the cost that after a rare crash a card may not arrive. AM-134 is
  revised.
- At least once, one repeat: the same mark, but an unknown outcome is allowed exactly one counted repeat; after a crash
  a card may arrive twice, never endlessly.
- Keep it as it is: repeat after every stuck claim and only fix the endless loop by counting an attempt on any error,
  the fifth being final; a card may arrive up to five times.

Answer: «Не больше одного раза (Рекомендуется)». Registered as **DEC-114**. Consequences: `radar_outbox.sending_at` is
written for an item (every item of a digest) just before the sender is called. A stale claim without it is released,
with its own ledger row, and claimed again; a stale claim with it, or a sender error other than `SendFailed` /
`SendDeferred` after it, fails the item as `unknown_outcome` and keeps its ledger row, so the listing counts as
delivered. A lifecycle listener that drops a claimed row releases its ledger row only when `sending_at` is not set.

## Radar messages for a user without a seat (DEC-115)

Question (asked in Russian): in `open` mode with a seat limit (`ACCESS_MAX_SEATS`) and every seat taken, should a
user without a seat — who cannot open the Mini App, though his radar was created when he still passed the gate — get
radar messages? The re-review of WP-46 found that the delivery's claim asked the gate's admitting decision, so a
delivery took a seat for the user from a background job; that is fixed whatever the answer, only the "no seat left"
branch depends on it. The seat limit is off by default, so the question is for later.

Options:

- Like the Mini App (recommended): while seats are left, messages leave and no seat is taken; with none left, the
  items wait, as for a user of a closed mode, and leave once a seat is free. A message never leads into an app the
  user cannot open.
- Messages need no seat: the limit caps only the Mini App; a radar's messages always leave, though the card leads
  into an app that shows "no seats".
- No seat — drop: with no seat left an item is failed as `access_full` at once instead of waiting up to 30 days; once
  a seat is free only new listings come.

Answer: «Как Mini App (Рекомендуется)». Registered as **DEC-115**. Consequences: the claim of the radar outbox asks a
read-only form of the access decision, which writes no grant, takes no seat lock and writes no cache entry of the API;
in `open` mode with `max_seats` a user without a grant is let through while the admitted grants are fewer than the
seats and is answered `full` otherwise, and a `full` item waits 15 minutes at a time, like `private`, `invite` and the
pause, until `radar:prune` drops it 30 days after its match.

## A blocked user who erases his data (DEC-116)

Question (asked in Russian, while WP-47 was being built): an operator has blocked a user (`access_grants` =
`blocked`), and the user erases his data («Удалить мои данные»). As specified, everything is deleted, the block
included, and his next sign-in with the same Telegram account is a new user without a block — so a block could be
escaped through an erasure. KV-BE-050 and SEC-REQ-036/038/039 do not say what happens to a block. What should an
erasure do with it?

Options:

- The block survives the erasure (recommended): every datum is deleted, but the erasure ledger (`erasure_requests`,
  keyed by an HMAC of the Telegram id, without the id itself) keeps a mark "was blocked". A new sign-in of the same
  Telegram account creates a user that is blocked at once, and only an operator lifts it. What is kept is the least:
  the hash and one mark.
- Delete everything, the block too: as specified; a returning user starts from nothing, without a block. A simpler,
  more complete erasure, but a blocked offender can return through an erasure.
- Erase, but no sign-in for a while: the block is not kept, but after the erasure of a blocked user the same Telegram
  account cannot sign in for 30 days; the mark by hash lives only those 30 days.

Answer: «Блок переживает удаление (Рекомендуется)». Registered as **DEC-116**. Consequences:
- `erasure_requests` gains `blocked_at`. An erasure sets it when the subject was blocked at that moment and clears it
  otherwise, so an operator's unblock followed by a new erasure leaves no mark.
- The ledger's copy outside the database carries the same flag, so the mark survives a restore and its replay.
- `UserResolver` creates a first contact whose subject hash carries the mark together with a `blocked` access grant
  (no admission) in one transaction. The gate then refuses him like any blocked user until `access:unblock`.
- Nothing else of the old user survives.
