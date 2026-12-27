# Developer's decision of 2026-12-28: one more release of the old product

Conventions: [`../README.md`](../README.md). Quoted in Russian. It is a **decision of the developer**, registered in
[`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-160.

The developer pointed at the changelog of the old Mini App, where `index-DCrcEeq-.js` of 27 December 2026 stands above
HOMI's pin: a new owner listing in review can lack photos, so the owner is asked for more and gets «Добавить фото». Told
that DEC-154 ended the intakes, that HOMI's server has no such review (DEC-73) and that the lead advised against it, the
developer answered «надо перенести грамотно и умно», and confirmed this record the same day.

## DEC-160

Release `index-DCrcEeq-.js` is taken in, as an exception to DEC-154 for this release only.

What it does not change:

- DEC-154 stands: rule 7 of the queue stays out of force, and the next release of the old product waits for a word of its
  own.
- DEC-73 stands: HOMI publishes at once and checks afterwards. Its server answers `review_photos: false`, so no user of
  HOMI sees the request until the product owner wants a review before the publication (Q-SYS-010).

What the lead settled itself is in [WP-113](../wave-1/WP-113-catch-up-review-photos.md), "Decided by the lead".
