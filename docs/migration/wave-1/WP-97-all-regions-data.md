# WP-97 — every region in the reference data

Depends on: WP-96. Decision: DEC-155.

## Work

- Thirteen region entries (twelve viloyats and Karakalpakstan) with their towns and districts, in ru, uz and en, in
  the data file of WP-96. Data only.
- The list comes from an official or openly licensed source, named in the file.
- The Uzbek and Russian names go to the developer's text review.

## Done

- Every first-level unit is in `GET /reference` of the `native` driver; the existing codes are unchanged.
- The city pickers of the Mini App and the bot stay usable with the longer list.
