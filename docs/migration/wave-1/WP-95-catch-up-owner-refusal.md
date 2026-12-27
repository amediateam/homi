# WP-95 — Catch-up: the refusal of a new owner listing, the received video and the question in the bot

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#301, built with its intake in one pull request; production track: the regular deploy) |
| Depends on | intake `index-cC-e-lty` ([baseline.md](baseline.md#built-code-behind-the-pin), rows 84–86), WP-80, WP-81, WP-82, WP-94 |
| Size | about 450 changed lines with tests, S |
| Behaviour reference | `03` SCR-056, SCR-057, SCR-059, BR-APP-138, BR-APP-140, LB-APP-101 … LB-APP-105; `08` API-037, API-039, API-045, API-046; `02` BR-API-201, BR-API-202, Q-API-095, Q-API-097; `24` Q-SYS-010; WP-33's eight r61 scenarios |
| Needs from the production track | The regular deploy of the backend and the Mini App. No environment key and no migration. |

## Goal

The owner's screens can show how the check before a publication ends: the video has come and is being looked at, or the
listing was refused. A change of status that the bot first asks about says where to answer. HOMI's own server does none
of the three; the Mini App and the contract are ready for them, as WP-94 left them for the check itself.

## Scope

- Row 84: `refused` on the owner listing answers, the done step, the status, the note and the actions of a refused
  listing.
- Row 85: a listing in review without a code says that the video has come.
- Row 86: the error of a status change that waits for an answer in the bot's chat.
- The changed text `own.rejected.agent` and the four new texts, through the import of the catalogue.

## Out of scope

- A check before the publication on HOMI's side, and its refusal: DEC-73 says no; Q-SYS-010 is the product owner's.
- A question of HOMI's bot about a change of status. Legacy names it `fee`; what it asks is not known (Q-API-097).
- The reason of a refusal. HOMI shows none (default 26, DEC-82), so the new `own.rejected.agent` is imported and not
  used.

## Decisions that bind this package

- DEC-73: HOMI publishes at once and checks afterwards; its server answers `review: false`, `review_code: null` and
  `refused: false`.
- Default 26 and WP-70 row 45: no screen names the reason of a hold, a withdrawal or a refusal.
- `25` §4.2: the contract grows by a field and an error code; no method is added and none changes its address.

### Decided by the lead

Technical decisions, without DEC ids. "Legacy" is release `index-cC-e-lty.js`.

- **L1 — The field.** New contract field `refused: boolean` on both owner listing answers, `false` from HOMI's server.
  The stub scenario `refused` (publish, the show answer of the complete draft and the list) answers `paused` + `held` +
  `refused` without `published_at`, as legacy's own mock.
- **L2 — One order of the states.** The chip, the note, the actions and the done step ask in the same order: withdrawn,
  in review, refused, held, then the status. Legacy orders the chip that way but asks `refused` before `review` for the
  note of its list, so a listing with both has the status of one and the text of the other: not taken over
  (LB-APP-103).
- **L3 — A refused listing cannot be run.** Whatever its `status` and `held`, it offers the support, and on its card
  the requests when it has any; it is locked, and it has no fill hints. Legacy reads the refusal only together with
  `paused` and `held`; without `held` it keeps «Вернуть» and «Сдано» and shows no text: not taken over (LB-APP-103).
- **L4 — The done step.** A new kind `refused`: title `own.status.refused`, text `own.refused`, one full-width primary
  button «Мои объявления». It shows whatever was recorded, after a saved edit and on a direct load too. A refusal that
  ends while the step is open follows the listing, as an ended review does: the celebration only for a published one.
- **L5 — The haptic.** The publish answer of a refused listing plays the error haptic. Legacy plays the celebration
  before it knows (LB-APP-104): not taken over.
- **L6 — The received video.** `review` without `review_code` reads `own.reviewGot`: on the done step after
  `own.reviewText`, on the card and on the panel. It replaces L10 of WP-94, which showed `own.reviewText` there because
  legacy left a gap (LB-APP-101, fixed in legacy by this release). With a code the card keeps `own.reviewNote`, the
  panel's sentence with the code; legacy's card says `own.reviewText`, without the code.
- **L7 — The question in the bot.** HOMI's errors carry a `code`, not legacy's `detail`: `409 owner_answer_in_bot` on
  `PUT /owner/listings/{id}/status`. The status does not change; the card and the panel stay as they are and show the
  toast `own.feeInBot`. Legacy knows it on the panel only and says «Не получилось сохранить» in «Мои объявления»
  (LB-APP-105): not taken over. The stub scenario has the name of the code and holds for every new status.

## Contract changes

| Answer | Change | HOMI's server |
| ------ | ------ | ------------- |
| `GET /owner/listings` (its items), `GET /owner/listings/{id}` and every answer that returns an owner listing | `refused: boolean` | `false` |
| the same | `review_code: null` while `review: true` means that the video has come | never |
| `PUT /owner/listings/{id}/status` | `409 owner_answer_in_bot` | never |

## Rules and states

The first row that matches wins; "support" is the button of the support contact.

| State | Done step | Status chip | Note on the card and the panel | Actions |
| ----- | --------- | ----------- | ------------------------------ | ------- |
| `withdrawn` | — | «Снято с публикации» | `own.withdrawnNote` | as in WP-82 |
| `review` with a code | «На проверке», `own.reviewText`, `own.reviewCode`; «Мои объявления», «Открыть бот» | `own.status.review` | `own.reviewNote` | none, no bar on the panel |
| `review` without a code | the same with `own.reviewGot` for `own.reviewCode` | `own.status.review` | `own.reviewGot` | none, no bar on the panel |
| `refused` | `own.status.refused`, `own.refused`; «Мои объявления» | `own.status.refused` | `own.refused` | support; on the card also the requests when there are any |
| `held` (HOMI's own hold, default 26) | `own.review.title`, `own.review.text` | `own.review.title` | `own.review.text` | as in WP-82 |

A refused listing stays in «Актуальные», as a held one.

Since the intake of `index-DCrcEeq-.js` a listing in review can also ask for photos: a second line above its note, the action
«Добавить фото» and a bar for it ([WP-113](WP-113-catch-up-review-photos.md#rules-and-states)).

## Texts

From the release (`legacy` layer). None names the legacy brand.

| Key | ru | uz | en |
| --- | -- | -- | -- |
| `own.status.refused` | «Не опубликовано» | «Chop etilmadi» | «Not published» |
| `own.reviewGot` | «Кружок получили — проверяем.» | «Videoni oldik — tekshiryapmiz.» | «We got your video and are checking it.» |
| `own.feeInBot` | «Вопрос отправили в чат с ботом — ответьте там одной кнопкой» | «Bot chatiga savol yubordik — oʻsha yerda bitta tugma bilan javob bering» | «We sent a question to the bot chat — answer it there with one tap» |

`own.refused` is in the catalogue: the listing did not pass the check and will not be published; an error goes to the
support.

## Files

| File | Change |
| ---- | ------ |
| `backend/app/Services/Owner/Data/OwnerListing.php`, `backend/app/Services/Owner/OwnerListingView.php`, `backend/app/Http/Resources/Api/V1/{OwnerListingResource,OwnerListingItemResource}.php` | `refused`; `false` from HOMI's server; `locked()`. |
| `backend/app/Exceptions/Owner/OwnerAnswerInBot.php` (new), `backend/app/Http/Controllers/Api/V1/Owner/OwnerErrors.php`, `backend/app/Services/Sources/Stub/NativeOwnerStubs.php` | The error code and its scenario. |
| `backend/app/Services/Sources/Stub/StubOwner.php`, `backend/resources/fixtures/v1/owner/list.json` | The scenario `refused`; the field in the fixtures. |
| `frontend/app/features/owner/{normalize,status}.ts`, `lists/{parts,OwnerListingCard}.tsx`, `lists/useStatusAction.ts`, `panel/OwnerPanel.tsx` | `isRefused`, the chip, the note, the actions, the toast. |
| `frontend/app/features/owner/steps/{doneKind.ts,DoneStep.tsx,ModeStep.tsx}` | The kind `refused`, its screen and its haptic; the received video. |
| `frontend/app/features/owner/OwnerFrame.tsx` | The footer stretches a single button to its full width; «Поделиться номером» of the phone step gains by it too. |
| `frontend/packages/i18n/messages/legacy/*.json` | The import of r61. |
| `docs/api/{README.md,openapi.json}`, `frontend/packages/types` | The exported contract and the generated types. |

## Behaviour to reproduce

All legacy line numbers are at r61, under `$KVADRO_ROOT/demo/app/src/features/owner/` unless a path is given.

- BR-APP-140: `OwnerForm.jsx:1082-1101` (the refusal) and `:1052-1081` (the received video), `OwnerListings.jsx:45-82`,
  `OwnerPanel.jsx:295-307`.
- BR-API-202: `$KVADRO_ROOT/docs/api.md:1579-1585,1701-1705,1810-1811`; the error `OwnerPanel.jsx:120-122`.

## Tests

- Backend: `OwnerPublishContractTest` (the refusal after the publish, on its own and in the list; none without the
  scenario), `OwnerListingsContractTest` (`owner_answer_in_bot` for every new status).
- `tests/owner/{normalize,status}.test.ts`: the field and a wrong type; the order of the states in the status and in the
  note, a refusal without `held` and one with a review besides; the actions on the card and the panel.
- `tests/owner/steps.test.tsx`: the received video; the refusal after a publish with its haptic, and whatever was
  recorded before; an ended refusal.
- `tests/owner/{OwnerListingsPage,OwnerPanel}.test.tsx`: the chip, the note and the support alone; the toast of L7 in
  the list and on the panel, with the card as it was; a failed change on the panel.

End to end, in cookie and header modes, against the API on stubs:

| Legacy scenario | HOMI test |
| --------------- | --------- |
| `owner-form-refused`, `owner-form-refused-mine` | `e2e/owner-form.spec.ts`; `tests/owner/steps.test.tsx` |
| `owner-form-review-bot` (its text changes) | `e2e/owner-form.spec.ts`; `tests/owner/steps.test.tsx` |
| `owner-mine-refused` | `tests/owner/{OwnerListingsPage.test.tsx,status.test.ts}`, the status also in `e2e/owner-form.spec.ts` |
| `owner-listing-mine-refused`, `owner-listing-mine-review-got`, `owner-listing-mine-fee` | `tests/owner/OwnerPanel.test.tsx` |
| `owner-listing-mine-status-fail` | `tests/owner/OwnerPanel.test.tsx` |

## Acceptance checklist

- [ ] A refused publish shows «Не опубликовано» with «Мои объявления» alone, without the celebration and its haptic.
- [ ] A refused listing has its status and its text in the list and on the panel, and only the support to turn to.
- [ ] A listing in review without a code says that the video has come, on the three screens.
- [ ] `409 owner_answer_in_bot` shows the toast in the list and on the panel, and the listing keeps its status.
- [ ] HOMI's server answers `refused: false` for every owner listing.
- [ ] `make ci-frontend`, `composer ci:check` and the Playwright specs are green; rows 84–86 of the baseline are closed
      when this package merges.

## Open points

- Q-SYS-010: whether HOMI wants a check before a publication. The refusal and the received video belong to it.
- Q-API-097: when legacy's server answers `fee`, with which HTTP code, what the bot asks and whether the status changes
  after the answer; with which `status` and `held` a refusal comes and whether the listing can be sent again.
