# Developer's answers of 2026-12-24

Conventions: [`../README.md`](../README.md). The record of the question asked on 2026-12-24 after the security review of the
owner cabinet (WP-70, `docs/security/checklist.md`, finding C1a). The answer is quoted in Russian. It is a **decision of the
developer**, registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-135.

## Whether an operator's release takes the realtor mark off the owner's number (DEC-135)

Question (asked in Russian): when an operator gives a listing back to the feed, should the mark «риелтор» go from the owner's
number? The mark acts on every listing with that number.

Options:

- Take it off (recommended): otherwise three reports are enough to leave an owner a "realtor" for long, even when the operator
  found his listing in order.
- Leave it: the mark stays, and nothing can take it off one number; only the whole detector can be switched off, for everybody.

Answer: «метку «риелтор» снимать». Registered as **DEC-135**. Consequences:

- `owner:release` clears `author_marks.realtor_marked_at` of the listing's number and writes a `released` row of
  `vote_decisions`, whatever the listing was held for. The owner's label returns on every listing with the number, the legacy
  ones too, and his next publish is not held for the mark.
- The `agent` votes cast before the release count no more. New voters can mark the number again.
- It is less than the `votes:unmark` command that DEC-112 did not choose: there is no command of its own. When reports on legacy
  listings marked a number while no listing of the owner was held, `owner:hold` and `owner:release` of one of his listings take the
  mark off.
- The other signal of the realtor check stays: a number with three or more legacy listings is held at its publish (DEC-77).
