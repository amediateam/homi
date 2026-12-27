# WP-105 — channel listings: removal, expiry and the fixes of the security review

Depends on: WP-104. Source: the security review of WP-102 to WP-104 on 2026-12-27.

The people in channel listings never signed up with HOMI. Before a server shows these listings, a person and a channel
must be able to leave, and nobody may use a merge to take over somebody else's listing.

## Decided by the lead

- **R1. A phone can leave.** `intake:remove-phone` takes a listing number, or the phone from standard input, and never
  prints it. It erases every listing with this phone and every stored event that names it, and refuses the phone in later
  pushes. The list `channel_phone_denials` holds author keys only, for three years after the last hit. It is apart from
  the owners' list: a person may take the channel posts down and still place an own listing. `--allow` takes it back.
- **R2. A channel can leave** at once: `--opt-out` erases what `intake:purge` would erase after 90 days. While it is out,
  HOMI stores no content of its posts.
- **R3. Silence.** `intake:expire` (daily) withdraws a listing without an event for 60 days, and every listing of a
  collector that is switched off. `intake:purge` erases them 90 days later, the post's address too.
- **R4. One author for every merge** (changes M3 of WP-104): photos alone never merge posts of two people. One author is
  one phone, or one Telegram username where neither post has a phone; one channel is not an author.
- **R5. The numbers of a post's contacts leave its text and landmark** before they are stored, in any form of writing
  (`ContactScrubber`). A number that is in the text and not in `contacts` is masked by its form, with the gap of KI-80.
- **R6. Limits.** A channel photo has at most 10 MB and 12 megapixels. A price beyond four bytes, a forged price position
  and an area outside Uzbekistan find nothing instead of failing.
- **R7. Smaller ones.** Copies go to the configured public media disk; Telescope keeps no entry of these models, jobs and
  commands; `post.url` is the address of the post itself on `t.me`; only the collector that named a channel renames it.

## Left open

- A radar card already sent to a chat is not edited when a channel listing leaves the feed: WP-109.
- A phone written on a photo is not found.
- A review queue for one flat offered by two people.
- `--opt-out` and `intake:remove-phone` read every stored event of the last 90 days: measure them with real volumes. A run
  that broke off is finished by running it again.
