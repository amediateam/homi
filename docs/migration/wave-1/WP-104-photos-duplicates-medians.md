# WP-104 — photo copies, duplicates and HOMI's own medians

Depends on: WP-103. Decisions: DEC-154, BR-DATA-026.

WP-103 shows channel listings without photos, once per post. This package gives them HOMI's own photo copies, shows one
flat once, and counts the market from HOMI's own feed.

## Decided by the lead

- **P1. HOMI shows only its own copy.** `photos:fetch` (every minute) queues the pending photos, `FetchChannelPhoto`
  downloads one, and `ChannelPhotoWriter` encodes it anew: at most 1600 px and a copy of 480 px, without metadata.
- **P2. From named hosts only.** `INTAKE_MEDIA_HOSTS` lists them; empty means nothing is fetched. HTTPS on port 443, no
  redirects, the connection pinned to a checked public address, the size counted while reading, three requests to a host
  at a time.
- **P3. The address is a media address**: `channel/<3 digits>/<96 digits>.jpg?v=1`, named after the content. The Mini App
  derives the small copy only from this form (`frontend/app/features/feed/images.ts`). Two posts with one picture share
  the file, so only `photos:sweep` (daily) deletes files: those older than a day that no row names.
- **P4. A fingerprint** (`channel_listing_photos.fingerprint`, a 64-bit difference hash) finds the same picture saved
  again. A picture too plain to be told from another has none.
- **M1. A wrong merge is worse than a missed one.** There is no review queue: a pair is merged by a certain rule or left.
- **M2. Never merged**: another deal, type or city; two known and different districts, rooms or floors; areas more than
  3 % apart; prices more than 15 % (rent) or 10 % (sale) apart; a listing out of the feed.
- **M3. Merged** when nothing of M2 holds and one of these does:
  - `phone`: one author's phone, the same rooms and district, and a shared photo, or the same floor and area, or one of
    these two with the same price. A realtor has many flats alike, so one agreeing fact is not enough;
  - `group`: one `duplicate_group` of one collector and one author;
  - `photos`: two shared photos, the same rooms and one author.

  One author is one phone, or one Telegram username where neither post has a phone. Photos alone never merge two people's
  posts (WP-105): anybody can copy them into an old post of their own, become the main listing and get the calls. So one
  flat offered by two realtors stays two cards until there is a review queue.
  A shared photo is the same file or the same fingerprint, and it counts only when at least half of the smaller set is
  shared: channels put one banner into every post.
- **M4. The oldest post is the main one**, so a number people saved stays. A repeat always points at the main listing
  itself. When that one leaves the feed, its repeats are matched again and one of them takes its place.
- **M5. Every merge is logged** (`channel_listing_merges`: rule, version, fact codes; no text, no phone) and can be undone:
  `matching:revert {number}`; the pair is then never merged again. `matching:run --dry-run` only counts.
  `MATCHING_ENABLED=false` stops new merges.
- **M6. When.** After each write of a listing, and again when its last photo is ready.
- **D1. Medians** (`medians:compute`, daily): flats, 1 to 5 rooms, long-term rent and sale, per district and whole city,
  from listings in the feed or gone for less than 60 days, repeats counted once. At least 8 listings to a group; in the
  city of Tashkent at most 3 of one channel. They go to `harvested_medians`, which the verdict, the owners' price hint and
  the landing already read.

- **I1. Skipped posts can come back**: `intake:process --again=no_city` takes the events skipped for that reason again,
  after a channel got its city (`intake:channel`) or a server its reference data. An event a newer one replaced stays old.

## Not here

- A review queue for doubtful pairs, matching a channel listing with an owner's own one, matching by the text.
- The owner or realtor tag by a model.

## Before it runs on a server

- The collector's media host in `INTAKE_MEDIA_HOSTS`, agreed with the colleague who maintains `telegram.uz`.
- `AUTHOR_KEY_SECRET` set (`security:check` names it when it is missing): without it no phone author key exists, so the
  `phone` rule finds nothing and authors cannot be blocked.
- `matching:run --dry-run` over the first real posts, and a look at the pairs, before trusting the numbers.
