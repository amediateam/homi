# Developer's answers of 2026-12-04

Conventions: [`../README.md`](../README.md). The record of the question asked on 2026-12-04 after WP-85 (contact
requests) was merged (#161); the security review of WP-85 had left it open (M1). The answer is quoted in Russian as
the option chosen. It is a **decision of the developer**, registered in
[`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-125.

## What an erasure does with a seeker's request blocks (DEC-125)

Question (asked in Russian): an erasure deletes the operator's block of a seeker's contact requests
(`requests:block`, table `request_blocks`) and the owners' realtor and late marks on him (`owner_seeker_blocks`, the
input of the several-owners warning) with everything else, so the same Telegram account comes back as if it had never
been blocked. WP-47 already keeps an access block across an erasure through the erasure ledger (DEC-116). What should
happen to the request blocks?

Options:

- Only the operator's block (recommended): the ledger keeps one flag "requests blocked" (no reason, no link to
  anyone) and a new sign-in of the same Telegram account gets the block back. The owners' marks are erased.
- The operator's block and the marks: the same flag, plus "marked a realtor by N owners" (a number only, no owners),
  which is restored and counts in the monitoring warning. More data is kept after the erasure.
- As the specification says: the erasure deletes everything and the account comes back clean; an operator can block
  it again by hand.

Answer: «Блок оператора и отметки». Registered as **DEC-125**. Not the recommended option. Consequences:

- `erasure_requests` gains `requests_blocked_at` and `seeker_marks`; the ledger's copy outside the database gains
  `requests_blocked` and `marks` in a `user` object, signed with the other fields. A copy written before DEC-125
  still verifies and reads as "not known": a replay then takes both from the restored database. An owner listing's
  object keeps WP-47's six fields.
- The marks are kept as the option says, a number only: how many owners marked the subject within the warning's
  window (`owner.requests.agent_alert.days`, 30) at the erasure, at most 50, with no owner and no time (`SeekerMarks`).
  The number counts while the erasure is within the window — its marks are all older than the erasure, so it counts at
  most one window longer than they would — and `privacy:purge-operational` clears it 30 days after the erasure. A
  second erasure adds the earlier number, while it still counts, to the new account's marks. A first build kept the
  marks' times; the security review found that more than the option allowed, and it was changed before the merge.
  Nothing is carried for a user without a Telegram id, whose hash no first contact can meet.
- A first contact whose ledger row has `requests_blocked_at` is created with a `request_blocks` row (reason
  `carried over an erasure`, by `erasure`; the old reason is not kept) in the same transaction, until an operator's
  `requests:unblock`.
- The carried marks are not copied to the new account: the several-owners warning reads them from the ledger row by
  the subject hash (`SeekerMarks::carried()`). It fires when the marks of the window, carried ones included, reach the
  threshold, and also at the first new mark of a returning seeker whose carried marks alone reach it, so the warning
  names the new user id. An owner who marked the account before its erasure and marks the new one again counts twice.
