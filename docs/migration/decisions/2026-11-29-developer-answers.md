# Developer's answers of 2026-11-29

Conventions: [`../README.md`](../README.md). The record of the questions asked on 2026-11-29, while WP-46 (radar
matching and delivery planning) was being built. Each answer is quoted in Russian as the option chosen.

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
