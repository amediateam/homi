# WP-113 — Catch-up: the check of a new owner listing asks for more photos

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#349, built with its intake in one pull request, and the fixes of its review #350; production track: the regular deploy) |
| Depends on | intake `index-DCrcEeq-` ([baseline.md](baseline.md#built-code-behind-the-pin), rows 87 and 88), WP-80, WP-81, WP-82, WP-94, WP-95 |
| Size | about 1,000 changed lines with tests, M |
| Behaviour reference | `03` SCR-052, SCR-057, SCR-059, BR-APP-141, LB-APP-106, LB-APP-107; `08` API-037, API-039, API-041 … API-043; `02` BR-API-201, BR-API-203, Q-API-098; `24` DEC-160, Q-SYS-010; WP-33's seven scenarios of the release |
| Needs from the production track | The regular deploy of the backend and the Mini App. No environment key and no migration. |

## Goal

The check before a publication can lack photos. The owner then reads what to add, on the card of «Мои объявления» and on
the panel «Ваше объявление», and «Добавить фото» leads to a place where photos can really be added. HOMI's own server
never asks (DEC-73); the Mini App and the contract are ready for it, as WP-94 and WP-95 left them for the check itself.

## Scope

- Row 87: `review_photos` on the owner listing answers; the request in the note of the card and of the panel; the action
  «Добавить фото» on both.
- Row 88: a listing in review takes photos: the three photo methods, and the form as a page of photos.
- The two new texts, through the import of the catalogue.
- The intake of the release: the pin, the audits, the registers and DEC-160 ([baseline.md](baseline.md#intake-log)).

## Out of scope

- A check before the publication on HOMI's side: DEC-73 says no; Q-SYS-010 is the product owner's.
- An operator of HOMI who asks for photos of a published listing: a feature of its own, not of this release.
- The done step: legacy does not read `review_photos` there either (Q-API-098).
- Legacy's «Сохранить изменения» of a listing in review (`POST …/publish`) and the screen after it: see L3.

## Decisions that bind this package

- DEC-160: this release is an exception to DEC-154.
- DEC-73: HOMI publishes at once and checks afterwards; its server answers `review: false` and `review_photos: false`.
- DEC-81: while the cabinet is off nothing opens the form.
- `25` §4.2: the contract grows by a field; no method is added and none changes its address.

### Decided by the lead

Technical decisions, without DEC ids. "Legacy" is release `index-DCrcEeq-.js`.

- **L1 — The field.** New contract field `review_photos: boolean` on both owner listing answers, `false` from HOMI's
  server. Legacy's client only asks whether it is truthy (Q-API-098); HOMI's contract makes it a boolean.
- **L2 — The predicates.** A listing is *in review* when it has `review` and is neither withdrawn, nor let, nor removed;
  then its form is the page of photos and the photo methods work. Photos are *asked for* when it is in review and has
  `review_photos`; then the note and the action appear. In `status.ts` they are `inReview()`, which no longer covers a let
  or removed listing, and `photosAsked()`; the backend's data object has `inReview()` with the same rule. Legacy's card offers the button for `paused` + `held` whatever `review` says, so
  it stands beside the text of a refusal or of a hold: not taken over (LB-APP-106).
- **L3 — What opens is the photos.** HOMI locks a listing in review (WP-94), so a copied button would lead to a form that
  saves nothing. The three photo methods (add, delete, order) now work for the whole review, asked or not: legacy's API
  document wants the upload to work then, and a flag that goes away in the middle of a batch cannot refuse the rest of it. `locked()`
  stays true, and every other write keeps its answer: `PATCH`, the contact mode and `DELETE` are `409
  owner_listing_locked`, a status change may still mark the listing let or removed. Legacy opens the whole form and lets
  «Сохранить изменения» publish it once more. HOMI does not publish an edit (DEC-80) and every photo is live at once
  (DEV-062), so a server with such a check decides by the photos themselves.
- **L4 — The form is a page of photos.** For a listing in review the form of `/owner/<id>` shows only: the title
  `own.addPhotos`; the notes of the listing (L5); the photo section with its counter, cover, delete and upload; at the
  limit `own.photosMax` under it; and one full-width primary button `own.doneClose` («Готово»), disabled while photos
  upload. No other field, no demand line and no demand request, no city written by default, no «Дальше».
  «Готово» first sends the deletes that still wait in their «Вернуть» window, then closes the form to the page below; when
  a delete fails it stays, with the photo back and `common.saveFailed`. While «Готово» waits for the deletes, and until
  the page below shows, nothing on the page can be changed. The questionnaire draws the file input once, outside both
  pages, so files picked while the review starts or ends are uploaded too.
  Only what the questionnaire draws changes: its hooks, `OwnerFormContext` and the steps over it stay, so the mode and the
  done step work when the publish itself answers a review, and a batch goes on when the review ends meanwhile. `?focus=`
  is consumed as in the whole form.
- **L5 — Both notes.** The request `own.reviewPhotos` stands first and the line of the video after it: `own.reviewNote`
  with the code, `own.reviewGot` without. The card, the panel and the form show the same. Legacy's card shows the request
  instead of its line about the check, so an owner whose video has come no longer reads that there: not taken over
  (LB-APP-107). The legacy report says «вместо строки с кодом», but legacy's card never showed the code (WP-95, L6).
  `ownerNote()` becomes `ownerNotes()`, a list.
- **L6 — One action.** «Добавить фото» (`own.addPhotos`, action `photos`) is the only action of a listing that is asked for
  photos, on the card and in the panel's footer, primary, and opens `routes.ownerForm(id, { focus: 'photos' })` after it
  has marked the kept copy of the listing stale. «Мои объявления» stays mounted below the form and has a `?focus=<id>` of its
  own: it reads the parameter only at its own address, else it would take the form's and close the form (KI-43). It needs the cabinet, so it goes while that is off (DEC-81). Legacy's card
  also has «Отклики» and «Поддержка» there: not taken over, as for every listing in review (WP-94 L10, LB-APP-102).
- **L7 — The bar.** Only a listing in review can be without a bar: `useOwnerBar` is false when the listing is in review and
  the panel has no visible action for it. A listing that loads, a read that failed without a kept copy of the listing and
  every other state keep the bar, with `MineBar` as the last resort (LB-APP-070).
- **L8 — The event.** The panel sends `owner_hint_opened { field: 'photos' }`, the card sends nothing, as legacy: the event
  counts the hints of the panel.
- **L9 — The stub.** The scenarios `review_photos` (with the code) and `review_photos_no_code` answer `paused` + `held` +
  `review` + `review_photos` on the complete draft: publish, the show answer and the list. The stub stores nothing, so the
  flag and the old photos are back at the next read. A listing marked let or removed answers without the hold and the
  review, as `OwnerListingView::held()` says for the native one.
- **L10 — Repairs of the photo hook.** Two are on the way of an owner who is asked for photos. At the limit a deleted
  photo frees its place at once: `add` counts the visible photos and sends the waiting deletes before the first upload
  (today a photo added within 6 s of the delete is dropped with «Не больше 10 фото.»); when that delete fails, the photo
  comes back with `common.saveFailed` and the batch is not sent. And `409 owner_listing_locked` on an
  upload, a delete or an order reads the listing again and ends the batch, instead of «Попробуйте ещё раз». The others
  hold in ordinary drafts too. A delete that failed also stops «Дальше» and the publish (in the mode step it goes back to
  the questionnaire); the edited fields still save on their own 600 ms timer (BR-APP-079). `403 owner_disabled` on a
  delete or an order closes the form as an upload does. An upload that was given up is not repeated after the sign-in. The
  save-failed line under the photos and the one of the footer go with the
  next delete that succeeds. While «Дальше» waits for the deletes and the save it takes no second tap and no photo
  change, and its answer opens no step once the form was left.

## Contract changes

| Answer | Change | HOMI's server |
| ------ | ------ | ------------- |
| `GET /owner/listings` (its items), `GET /owner/listings/{id}` and every answer that returns an owner listing | `review_photos: boolean` | `false` |
| `POST /owner/listings/{id}/photos`, `DELETE /owner/listings/{id}/photos/{photo}`, `PUT /owner/listings/{id}/photos/order` | work on a listing in review (L2); before this package `409 owner_listing_locked` | never in review |

A server that asks clears the flag when its check has what it needs, not with the first upload: an owner sends several
photos one after another.

## Rules and states

Additions to the table of [WP-95](WP-95-catch-up-owner-refusal.md#rules-and-states); the order of the states is the same.

| State | Status chip | Notes on the card, the panel and the page of photos | Actions |
| ----- | ----------- | --------------------------------------------------- | ------- |
| in review, photos asked for, with a code | `own.status.review` | `own.reviewPhotos`, `own.reviewNote` | «Добавить фото» |
| in review, photos asked for, without a code | `own.status.review` | `own.reviewPhotos`, `own.reviewGot` | «Добавить фото» |
| `review_photos` with a withdrawal, a refusal, a hold or a published listing and no review | as without the flag | as without the flag | as without the flag |

## Texts

From the release (`legacy` layer). None names the legacy brand.

| Key | ru | uz | en |
| --- | -- | -- | -- |
| `own.reviewPhotos` | «Для проверки нужны ещё фото: комната целиком, кухня, ванная.» | «Tekshiruv uchun yana rasm kerak: xona toʻliq, oshxona, hammom.» | «The check needs more photos: the whole room, the kitchen, the bathroom.» |
| `own.addPhotos` | «Добавить фото» | «Rasm qoʻshish» | «Add photos» |

## Files

| File | Change |
| ---- | ------ |
| `backend/app/Services/Owner/Data/OwnerListing.php`, `backend/app/Services/Owner/OwnerListingView.php`, `backend/app/Http/Resources/Api/V1/{OwnerListingResource,OwnerListingItemResource}.php` | `review_photos`, `false` from HOMI's server; `inReview()` and `photosLocked()` (`locked()` and not `inReview()`). |
| `backend/app/Services/Sources/Stub/StubOwner.php`, `backend/resources/fixtures/v1/owner/list.json`, `backend/tests/Support/ContractShapes.php` | The two scenarios in `publish()`, `listed()`, `scenario()` and `waiting()`; the photo methods with a guard of their own; the field in the nine fixtures. |
| `frontend/app/features/owner/{normalize,status}.ts`, `lists/{parts,OwnerActions,OwnerListingCard,OwnerListingsPage}.tsx`, `lists/useVisibleActions.ts` (new: the panel takes the hook without the buttons, whose footer loads lazily), `panel/{OwnerPanel,OwnerPanelFooter}.tsx` | The predicates, the notes, the action, the bar. |
| `frontend/app/features/owner/form/Questionnaire.tsx`, `form/PhotosOnly.tsx` (new), `photos/{PhotoGrid.tsx,upload.ts,usePhotos.ts}` | The page of photos and the repairs of L10. |
| `frontend/packages/i18n/messages/legacy/*.json` | The import of the release. |
| `docs/api/README.md` | The row of `owner_listing_locked` and the list of the owner scenarios. |
| `docs/api/openapi.json`, `frontend/packages/types/src/generated/api.ts` | The exported contract and the generated types. |
| `backend/tests`, `frontend/app/{tests,e2e}`, `frontend/packages/i18n/tests` | See [Tests](#tests). |

The native services (`OwnerPhotoService`, `App\Models\OwnerListing::locked()`) do not change: no listing of HOMI is ever in
review.

## Behaviour to reproduce

The release stands in the legacy checkout as uncommitted changes over r61, so its lines are those of the working copy of
2026-12-28, under `$KVADRO_ROOT/demo/app/src/features/owner/` unless a path is given.

- BR-APP-141: `OwnerListings.jsx:64-97` (the note and the focus), `:200-219` (the card's button), `OwnerPanel.jsx:141-143`
  and `:218-225` (the bar), `:271-279` (the event), `:305-320` (the notes); `OwnerForm.jsx:544-567` (the scroll and the
  highlight), `:591-698` and `:1341-1423` (the photos).
- BR-API-203: `$KVADRO_ROOT/docs/api.md` §13 and §16, `review_photos`; its open question 26.

## Tests

- Backend: `OwnerPublishContractTest` — the two scenarios after the publish, on its own and in the list; in all four
  scenarios of a review the three photo methods work, `PATCH`, the contact mode and `DELETE` stay `409` and the status
  `rented` works; `rented` and `removed` out of a review or a hold answer without both; in `refused`, `held_check` and `listing_locked` the photo methods
  stay `409`; no `review_photos` without the scenario. One assertion in a native test (`tests/Feature/Owner`): HOMI's
  server answers `review_photos: false`.
- A unit test of `OwnerListing::inReview()`, `locked()` and `photosLocked()` over the states: in review alone, with a
  hold, after a refusal, withdrawn, let, removed; withdrawn, let and removed without a review; refused; held; a plain
  draft.
- `tests/owner/{normalize,status}.test.ts`: the field and a wrong type; the predicates; the notes with their order; the
  actions on both places with the cabinet on and off.
- `tests/owner/{OwnerListingsPage,OwnerPanel}.test.tsx`: the two notes, the one button, its address; the button of the
  card leaves the kept copy to be read again; the event from the panel and none from the card; the list leaves the
  `?focus=` of the form above it alone.
- `tests/listing/ListingScreen.wiring.test.tsx`: the bar of a listing asked for photos with the cabinet on and off; a let
  listing with the cabinet off and a held one without support keep `MineBar`.
- `tests/owner/Questionnaire.test.tsx`: the page of photos and nothing else, the focus consumed; in review without a
  request, at the limit, the line about the video alone, `own.photosMax`, no add button, cover and delete still there and
  no city written; «Готово» waits for an upload, sends a waiting delete and closes, and while it waits add, cover, delete
  and the file input are disabled and a late choice starts no upload; it stays open when the delete failed; Back during a
  delete closes neither the page below nor a later opening of the same form; the steps over the form stay when the listing
  goes into review; a choice from the system picker opened in review is uploaded after the review ends; no demand request;
  a listing whose review ended shows the whole form. «Дальше» with deletes that fail saves and opens nothing, with one
  error haptic, and its text goes when the retry succeeds; with a locked listing it stops without a text; while it waits
  it takes no second tap and no photo change; it opens no step over a later opening; in the mode step such a delete publishes nothing and goes back to the questionnaire, and `owner_disabled`
  closes the form, each once.
- `tests/owner/photos.test.ts`: at the limit, a delete and an upload right after it, and the same with a failed delete;
  `owner_listing_locked` on an upload, a delete or a cover change ends the batch without a text; the save-failed line goes
  with the next delete that succeeds, and a successful delete keeps the error of an upload; several `owner_disabled`
  deletes close the form once, and one on a cover change closes it, neither with an error text.
- `tests/owner/upload.test.ts`: a `401` is not sent again when the upload was given up during the sign-in.
- End to end, in cookie and header modes, against the API on stubs: the card's button opens the page of photos, an upload
  answers `201` and shows no error, «Готово» returns to «Мои объявления». The panel's button has no stub listing in
  review to stand on, so it is tested in `OwnerPanel.test.tsx`.

| Legacy scenario | HOMI test |
| --------------- | --------- |
| `owner-mine-review-photos` | `tests/owner/{OwnerListingsPage.test.tsx,status.test.ts}`, `e2e/owner-lists.spec.ts` |
| `owner-mine-review-photos-withdrawn` | `tests/owner/status.test.ts` |
| `owner-mine-review-photos-uz` | the catalogue import (`frontend/packages/i18n/tests/catalogue.test.ts`) |
| `owner-mine-review-photos-add` | `e2e/owner-lists.spec.ts`; `tests/owner/OwnerListingsPage.test.tsx` |
| `owner-listing-mine-review-photos`, `owner-listing-mine-review-photos-en` | `tests/owner/OwnerPanel.test.tsx` |
| `owner-listing-mine-review-photos-add` | `tests/owner/OwnerPanel.test.tsx` |

## Acceptance checklist

- [ ] A listing in review that lacks photos says so on its card and on the panel, with the code or the received video below.
- [ ] «Добавить фото» on both opens the photos, a photo is added, and nothing on the way says that the listing cannot be
      changed.
- [ ] A withdrawn, refused, held or published listing shows neither the request nor the button.
- [ ] With the cabinet off there is no button and no empty bar.
- [ ] The done step still shows after a publish that answers a review.
- [ ] HOMI's server answers `review_photos: false` for every owner listing.
- [ ] `make ci-frontend`, `composer ci:check` and the Playwright specs are green; rows 87 and 88 of the baseline are closed
      when this package merges.

## Open points

- Q-SYS-010: whether HOMI wants a check before a publication. The request for photos belongs to it.
- Q-API-098: legacy's own question 26 — the type of `review_photos` (a flag or a number); when the server clears it (with
  the upload, with «Сохранить изменения», or by hand); whether it comes without `review` or with `refused`; and whether the
  publish answer carries it.
