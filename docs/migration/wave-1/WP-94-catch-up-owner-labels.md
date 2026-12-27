# WP-94 — Catch-up: owner labels, the deposit note, the review of a new listing and the news launch

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#269; production track: the deploy, then the pass inside Telegram; product owner: the Uzbek words of `owner.selfSource`, the Russian ones are accepted, DEC-149) |
| Depends on | intake `index-BQ21TiYL` ([baseline.md](baseline.md#built-code-behind-the-pin), rows 78–83), WP-26, WP-80, WP-81, WP-82, WP-83, WP-93 |
| Size | about 1000 changed lines with tests, M |
| Behaviour reference | `03` SCR-007, SCR-013, SCR-018, SCR-042, SCR-050, SCR-056, SCR-057, SCR-059, SCR-062, SCR-064, BR-APP-026, BR-APP-100 … BR-APP-103, BR-APP-137 … BR-APP-139, LB-APP-101 and LB-APP-102; `05` TMA-012, TMA-028, TMA-046; `08` API-003, API-004, API-008, API-034, API-037, API-039, API-045; `02` BR-API-108, BR-API-111, BR-API-189, BR-API-201, Q-API-095, Q-API-096; `24` Q-SYS-010; WP-33's eighteen r54 scenarios |
| Needs from the production track | The regular deploy of the backend and the Mini App. No environment key and no migration. |

## Goal

A listing says who placed it, and no longer calls its owner "verified": placed on HOMI, placed by the owner on the
service HOMI reads, or an owner who confirmed the number of a listing from a channel. A rental warns about a deposit
before the flat was seen. The owner's screens can show a check that comes before the publication, although HOMI's own
server never asks for one. A form opened from a news link is counted.

## Scope

- Row 78: the three owner marks on the badge, the map card's shield, the chip and the info sheet; `owner_self` on the
  listing preview; the one-paragraph sheet.
- Row 79: the author labels the backend drops.
- Row 80: the deposit note of the CTA bar, with the padding, the share strip and the toast above a taller bar.
- Row 81: `review` and `review_code` on the owner listing answers, and the review state of the done step.
- Row 82: the status, the note and the missing actions of a listing in review, in «Мои объявления» and on the panel.
- Row 83: `?from=news` of an owner launch.
- Not here: a check of HOMI's own before the publication (DEC-73, Q-SYS-010); a link with `from=news` (Q-API-096); the
  section «Хозяин — со слов объявления», the chip's tip and its event, which the release does not change; the badge
  «Хозяин» (`is_owner`).

## Decisions that bind this package

- **DEC-73 stays in force** (L8): HOMI publishes a listing at once and checks it afterwards; the operators' hold and
  its text «На проверке» (default 26) stay as WP-81 and WP-82 built them.
- **DEC-77 stays in force** (L3): on a listing placed on HOMI the sheet says what HOMI itself checked
  (`owner.info.checked`). The decision was written when the label was «Проверенный хозяин»; only that label changes.
- DEC-52: nothing here shows a digit of the author's number; the code of the review is not one.
- DEC-81 and DEC-89: with the owner cabinet off a news launch opens nothing and reports nothing, as the greeting (L11).
- Default 21: HOMI's realtor mark takes every owner label away (L1, L2).
- `25` §4.2: the contract grows by fields only; no method is added and none changes its address.

### Decided by the lead

Technical decisions, without DEC ids. "Legacy" is release `index-BQ21TiYL.js`.

Owner labels:

- **L1 — The flag.** New contract field `owner_self: boolean` on the listing preview (so on the feed, saved, history,
  `preview=1` and the card). Native listings: `owner_self: true` and `owner_verified: true` as before. Legacy: the flag
  as sent. HOMI's realtor mark clears it together with `owner_verified` and `is_owner`.
- **L2 — The words.** The badge, the map card's shield, the chip and the sheet's title say who placed it: self-placed on
  HOMI (native) `card.ownerSelf` / `owner.self` = «Опубликовано на HOMI»; self-placed on the source HOMI reads (origin
  legacy) `card.ownerSelfSource` = «Разместил хозяин», because "published on HOMI" would be false there and the legacy
  brand is never shown; confirmed number `card.ownerVerified` / `owner.verified` = «Хозяин подтвердил номер». Self wins
  over verified. The order against the other badges is unchanged. The realtor mark still hides all of them.
- **L3 — The info sheet.** It is one paragraph (release), not the list of points: native `owner.info.selfText` (HOMI's
  name), legacy self-placed `owner.info.selfSourceText` (the service we got it from), verified `owner.info.verifiedText`.
  All three say that documents and identity are not checked and not to send a prepayment before seeing the flat and the
  contract. On a native listing the sentence of HOMI's own check (`owner.info.checked`, DEC-77) stays as a second
  paragraph: it is true and DEC-77 is not revoked. The foot stays as it is. `response_minutes` leaves the sheet and
  stays in «Кто публикует». The points `self`, `selfHomi`, `verified`, `phone`, `notAgent`, `gate` are not shown any more.
- **L4 — The form's preview.** The preview of the owner form says `own.verified` = «Опубликовано на HOMI».
- **L5 — Author labels.** The backend drops an author label that starts with any of the new texts, in three languages,
  and still the old ones (a server that is not updated yet may send them): BR-API-189. It compares without what stands
  before the first letter or digit («✅ Хозяин подтвердил номер»), as legacy's client does, and drops every label that
  names the legacy brand.

Deposit note:

- **L6 — When it shows.** `listing.depositNote` over the price and the button of the CTA bar when `item.deal` is
  `rent_long` or `rent_daily`: while the details load (`pending`) and with a contact action (`call`, `write`,
  `writePaid`, `openPost`, `request` — also after `expired` —, `given`). Not for `requestSent`, `closed`, `hidden`,
  `none`, a sale, an unknown deal, the own listing. A preview without `deal` gets it with the details.
- **L7 — Layout.** The bar grows by 24 px (12/16 px text, 8 px gap, one line with an ellipsis). With the note: the
  page's bottom padding 120 px (188 px with the share strip), the share strip's bottom 108 px, the toast 112 px (180 px
  with the strip); all over the bottom inset. Without it the values stay 88/164/84/88/156.

Review before publication:

- **L8 — The contract.** New contract fields `review: boolean` and `review_code: string | null` on both owner listing
  answers. HOMI's own server always answers `false` and `null`: HOMI publishes at once and checks afterwards (DEC-73);
  its own hold («На проверке», default 26) stays as it is. Whether HOMI ever asks for a video from the flat is a product
  question; the Mini App is ready for it. Stub scenarios: `review` (with the code `4821`) and `review_no_code` on
  publish, on the show answer of the complete draft and in the list; the state is `paused` + `held` + `review` without
  `published_at`, as in legacy's own mock (legacy's open question 24).
- **L9 — The done step.** `/owner/<id>/done` gets a kind `review`, before `held`: title `own.reviewTitle`,
  `own.reviewText`, with a code also `own.reviewCode`; the success haptic, no confetti; footer «Мои объявления» and the
  primary «Открыть бот», which opens `botUrl()` or closes the Mini App when the build has no bot name (legacy asks
  `GET /api/bot`; HOMI knows its bot). An edit of a listing that is still in review shows the same screen.
- **L10 — Status and actions.** The status «На проверке» comes after `withdrawn` and before the others; a listing in
  review has no actions on its card or panel, whatever its `status` (legacy keeps the actions for `active` without
  `held`: not taken over, LB-APP-102), and counts as locked. The panel's note is `own.reviewNote` with the code;
  without a code `own.reviewText` (legacy leaves a gap in the sentence: not taken over, LB-APP-101). *Since the intake
  of `index-cC-e-lty.js` it is `own.reviewGot`, on the done step too: L6 of [WP-95](WP-95-catch-up-owner-refusal.md).
  Since the intake of `index-DCrcEeq-.js` a listing in review takes photos, and has «Добавить фото» when its check asks for
  them: L2, L3 and L6 of [WP-113](WP-113-catch-up-review-photos.md).*

News launch:

- **L11 — The mark.** `?from=news` with the owner launch reports `owner_entry {src: "news"}`, like `greeting` (L11 of
  WP-93); the mark leaves the address with the launch. Any other value reports nothing. No link of HOMI's bot carries it
  yet.
- **L12 — The owner cabinet's events are stored.** The catalogue of the action log (`backend/config/analytics.php`) did
  not hold the nine events of WP-81 … WP-83 (`owner_place_set`, `owner_place_autofill`, `owner_mascot_tap`,
  `owner_attention`, `owner_limit_sheet`, `owner_hint_opened`, `owner_entry`, `landlord_share`, `owner_info_opened`), so
  `POST /events` answered `204` and kept nothing: neither `greeting` (WP-93, L12) nor `news` would have been seen. The
  nine join it with the properties the Mini App sends; the client vocabulary is then 35 names, the Mini App's own list.
- **L13 — Digits of one width.** Legacy r55 repaired its recovered build: the CSS minifier wrote `font` after
  `font-variant-numeric` and so reset it. HOMI's production build did the same to the rule of `html`, so `tabular-nums`
  never applied to inherited text. It moves to `body` (`frontend/packages/ui/src/styles/layout.css`), a rule without the
  shorthand; the landing imports the same stylesheet and gets the same digits. r56 (a lost space in the market sheet)
  does not concern HOMI; r57 and r58 are legacy's parity tools. None of r55 … r58 is a release, so the pin stays.

## Contract changes

| Answer | Field | HOMI's server | Read from legacy |
| ------ | ----- | ------------- | ---------------- |
| Every listing preview (`GET /listings`, saved, history, the map's `preview=1`) and the card | `owner_self: boolean` | `true` on a native listing, `false` after HOMI's realtor mark | the flag as sent, `false` when it is absent |
| `GET /owner/listings` (its items), `GET /owner/listings/{id}` and every answer that returns an owner listing | `review: boolean` | `false` | — |
| the same | `review_code: string \| null` | `null` | — |

A preview cached before this package has no `owner_self` and reads as `false` until it expires. `src: news` of
`owner_entry` is a value, not a field; the action log keeps it since L12.

## Rules and states

### Who placed the listing

One rule for the badge, the shield, the chip and the sheet, first match wins:

| Condition | Mark | Badge and shield | Chip and title | Paragraph |
| --------- | ---- | ---------------- | -------------- | --------- |
| HOMI's realtor mark (`is_owner: false`) | none | — | — | — |
| `owner_self`, `origin: native` | `self` | `card.ownerSelf` | `owner.self` | `owner.info.selfText`, then `owner.info.checked` |
| `owner_self`, any other origin | `selfSource` | `card.ownerSelfSource` | `owner.selfSource` | `owner.info.selfSourceText` |
| `owner_verified` | `verified` | `card.ownerVerified` | `owner.verified` | `owner.info.verifiedText` |

- The mark keeps the badge's third place (BR-APP-026), its kind `verified` and its shield. An origin the client does not
  know never claims HOMI.
- The chip reads the preview's flags until the card is there and the card's `owner.tier` after it, through the same rule,
  so its words do not change under the user. It stays inert until the card has loaded (LB-APP-072).
- The foot of the sheet keeps its rule of WP-83: `owner.info.footGate` for a legacy listing in request mode, else
  `owner.info.foot`. LB-APP-078 (the gate point after `given`) has no point left to show.
- Legacy shows the shield for `owner_self` but its chip in the preview still needs `owner_verified`
  (`$KVADRO_ROOT/demo/app/src/features/listing/ListingTitleRow.jsx:21-22,36,45`). HOMI uses one rule for both.

### The deposit note

| CTA state | Rental | Sale or unknown deal |
| --------- | ------ | -------------------- |
| `pending` | note | — |
| `call`, `write`, `writePaid`, `openPost` | note | — |
| `request`, also after `expired`; `given` | note | — |
| `requestSent`, `closed`, `hidden`, `none` | — | — |
| the user's own listing (the panel's footer) | — | — |

| Over the bottom inset | Without the note | With the note |
| --------------------- | ---------------- | ------------- |
| Page padding, with the CTA bar | 88 px | 120 px |
| Page padding, with the share strip too | 164 px | 188 px |
| Bottom of the share strip | 84 px | 108 px |
| Toast over the CTA bar | 88 px | 112 px |
| Toast over the share strip | 156 px | 180 px |

After `expired` legacy closes the request and has no action, so no note. In HOMI the seeker may ask once more (DEV-060),
so the bar has an action and the note.

### The review

`review` is read before `held`, because a listing in review is also `held` in legacy's mock and on HOMI's stubs, and
after `withdrawn`. Two groups of texts say «На проверке» and must not be mixed:

| State | Done step | Status chip | Note on the card and the panel | Actions |
| ----- | --------- | ----------- | ------------------------------ | ------- |
| `withdrawn`, with or without `review` | — | «Снято с публикации» | `own.withdrawnNote` | as in WP-82 |
| `review` with a code | `own.reviewTitle`, `own.reviewText`, `own.reviewCode`; «Мои объявления», «Открыть бот» | `own.status.review` | `own.reviewNote` | none, no bar on the panel |
| `review` without a code | the same without `own.reviewCode` | `own.status.review` | `own.reviewText` | none, no bar on the panel |
| `held` without `review` (HOMI's own hold, default 26) | `own.review.title`, `own.review.text` | `own.review.title` | `own.review.text` | as in WP-82 |

- The review plays the success haptic and nothing else: no confetti, no mascot, no demand line.
- It is shown for a publish, for a saved edit of a listing that is still in review, and when the done step is loaded
  directly.
- A listing in review stays in «Актуальные» and counts as locked: the form does not open for a change (since WP-113 it opens for photos) and the panel
  shows no fill hints.
- L10 names the panel's note. The card of «Мои объявления» shows the same one, through the same component.

### The news launch

`?owner=new&from=news` opens the form as `greeting` does and sends one `owner_entry {src: "news"}` with the opened
form. A listing link in the same launch wins and takes the mark with it; `from=radar`, the mark of a radar's feed, stays
in the address.

## Texts

The first group comes from the release (`legacy` layer), «kvadro²» replaced in the `homi` layer. The second group is
HOMI's own.

| Key | ru | uz | en |
| --- | -- | -- | -- |
| `card.ownerSelf`, `owner.self`, `own.verified` (`homi`) | «Опубликовано на HOMI» | «HOMIda eʼlon qilingan» | «Published on HOMI» |
| `card.ownerVerified`, `owner.verified` | «Хозяин подтвердил номер» | «Uy egasi raqamini tasdiqlagan» | «Owner confirmed the number» |
| `owner.info.selfText` (`homi`) | «Автор сам разместил это объявление на HOMI, мы не взяли его с других сайтов. Мы не проверяем документы и личность автора. Не переводите предоплату, пока не увидите квартиру и договор.» | «Muallif bu eʼlonni HOMIga oʻzi joylagan, biz uni boshqa saytlardan olmaganmiz. Biz muallifning hujjatlari va shaxsini tekshirmaymiz. Kvartira va shartnomani koʻrmaguningizcha oldindan toʻlov oʻtkazmang.» | «The author posted this listing on HOMI themselves; we didn’t take it from other sites. We don’t check the author’s documents or identity. Don’t send a prepayment until you’ve seen the apartment and the contract.» |
| `owner.info.verifiedText` | «Объявление из Telegram-канала. Хозяин подтвердил в боте, что номер в объявлении — его. Документы и личность мы не проверяем. Не переводите предоплату, пока не увидите квартиру и договор.» | «Eʼlon Telegram-kanaldan olingan. Uy egasi botda eʼlondagi raqam uniki ekanini tasdiqlagan. Hujjatlar va shaxsni tekshirmaymiz. Kvartira va shartnomani koʻrmaguningizcha oldindan toʻlov oʻtkazmang.» | «This listing comes from a Telegram channel. The owner confirmed in the bot that the number in it is theirs. We don’t check documents or identity. Don’t send a prepayment until you’ve seen the apartment and the contract.» |
| `listing.depositNote` | «Задаток — только после просмотра квартиры» | «Oldindan pul — faqat kvartirani koʻrgandan keyin» | «Pay a deposit only after viewing the flat» |
| `own.reviewTitle`, `own.status.review` | «На проверке» | «Tekshiruvda» | «On review» |
| `own.reviewText` | «Перед публикацией объявление проходит обычную проверку.» | «Eʼlon chop etilishidan oldin odatiy tekshiruvdan oʻtadi.» | «Before it goes live, your listing goes through a routine check.» |
| `own.reviewCode` | «Для неё нужен кружок (видеосообщение) из этой квартиры с кодом {code}. Что показать — написали в боте, туда же его и пришлите.» | «Buning uchun ushbu kvartiradan {code} kodi bilan dumaloq video (video xabar) kerak. Nimani koʻrsatish botda yozilgan — oʻsha yerga yuboring.» | «It needs a round video message from this flat with the code {code}. The bot has told you what to show — send it there.» |
| `own.reviewNote` | «На обычной проверке перед публикацией. Нужен кружок из квартиры с кодом {code} — в бот.» | «Chop etilishidan oldin odatiy tekshiruvda. Kvartiradan {code} kodi bilan dumaloq video kerak — botga yuboring.» | «In a routine check before it goes live. It needs a round video from the flat with the code {code} — send it to the bot.» |
| `own.reviewBot` | «Открыть бот» | «Botni ochish» | «Open the bot» |

| HOMI's own key | ru | uz | en |
| -------------- | -- | -- | -- |
| `card.ownerSelfSource`, `owner.selfSource` | «Разместил хозяин» | «Uy egasi joylagan» | «Posted by the owner» |
| `owner.info.selfSourceText` | «Автор сам разместил это объявление в сервисе, из которого мы его получили. Мы не проверяем документы и личность автора. Не переводите предоплату, пока не увидите квартиру и договор.» | «Muallif bu eʼlonni biz uni olgan xizmatga oʻzi joylagan. Biz muallifning hujjatlari va shaxsini tekshirmaymiz. Kvartira va shartnomani koʻrmaguningizcha oldindan toʻlov oʻtkazmang.» | «The author posted this listing themselves on the service we got it from. We don’t check the author’s documents or identity. Don’t send a prepayment until you’ve seen the apartment and the contract.» |

`owner.info.checked` keeps its text of WP-83. The release removed `owner.info.{self,verified,phone,notAgent,gate}`; the
`homi` overrides `self` and `verified` and HOMI's `selfHomi` go with them.

## Files

Anchors are those of the code before this package, at `8da3ec00`.

| File | Change and anchor |
| ---- | ----------------- |
| `backend/app/Services/Sources/Data/ListingSummary.php:46`, `backend/app/Http/Resources/Api/V1/ListingPreviewResource.php:68` | `owner_self`, also in the realtor form of the preview; an old cached preview reads `false`. |
| `backend/app/Services/Sources/Legacy/Translators/ListingSummaryTranslator.php:209`, `backend/app/Services/Listings/Native/NativeListingPresenter.php` | The flag as sent; `true` on a native listing. |
| `backend/app/Services/Sources/Legacy/Translators/ListingDetailsTranslator.php:65` | The new author labels beside the old ones (L5). |
| `backend/app/Services/Owner/Data/OwnerListing.php:25`, `backend/app/Services/Owner/OwnerListingView.php`, `backend/app/Http/Resources/Api/V1/{OwnerListingResource.php:30,OwnerListingItemResource.php:27}` | `review`, `review_code`; `false` and `null` from HOMI's server; `locked()`. |
| `backend/app/Services/Sources/Stub/StubOwner.php:193`, `backend/resources/fixtures/v1/{listings/catalog,owner/list}.json` | The scenarios `review` and `review_no_code`; the fields in the fixtures. `10000001` … `10000008` are self-placed on HOMI, `100024` on the source. |
| `frontend/app/features/feed/ownerMark.ts` (new), `badges.ts:34`, `ListingCard.tsx:193` | The one rule of the mark, the badge, the shield. |
| `frontend/app/features/listing/owner/{ownerTier.ts:12,OwnerChip.tsx:68,OwnerInfoSheet.tsx:30}` | The chip's words, the paragraphs in place of the points. |
| `frontend/app/features/listing/cta/ListingCtaBar.tsx:51`, `ListingScreen.tsx:247`, `share/SharePromptStrip.tsx:47` | The note, the padding, the strip's place. |
| `frontend/app/lib/ui/shellState.ts:194`, `frontend/app/features/shell/ToastHost.tsx:20` | The toast over a taller bar. |
| `frontend/app/features/owner/{normalize.ts:143,status.ts:51}`, `steps/{doneKind.ts:6,DoneStep.tsx:43,ModeStep.tsx}` | The review: fields, status, actions, the done step and its haptic. |
| `frontend/app/features/owner/lists/{OwnerListingCard,parts}.tsx`, `panel/{OwnerPanel,OwnerPanelFooter}.tsx` | The chip, the note, no actions and no bar. |
| `frontend/app/lib/deeplinks/parse.ts:120`, `frontend/app/features/shell/LaunchRedirector.tsx:29`, `frontend/app/lib/analytics/events.ts:69` | `from=news`. |
| `frontend/packages/i18n/messages/{legacy,homi}/{ru,uz,en}.json` | The import of r54 and HOMI's texts. |
| `docs/api/{README.md,openapi.json}`, `frontend/packages/types` | The exported contract and the generated types. |

## Steps

1. The import of the catalogue (the intake).
2. Backend: the preview's flag, the owner answers, the labels, the stub scenarios; `composer openapi:export`, then
   `pnpm types:generate`.
3. The mark's rule with the badge, the shield, the chip and the sheet; `own.verified`.
4. The deposit note with the padding, the strip and the toast.
5. The review: `inReview`, the done step, the lists and the panel.
6. The news launch.
7. The browser journeys, the gates, the evidence in WP-33 and in the baseline.

## Behaviour to reproduce

- BR-APP-026, BR-APP-100, BR-APP-101: `$KVADRO_ROOT/demo/app/src/features/listing/format.js:318-320`,
  `$KVADRO_ROOT/demo/app/src/components/ListingCard.jsx:90-97`,
  `$KVADRO_ROOT/demo/app/src/features/listing/OwnerChip.jsx:30-33,69` and `OwnerInfoSheet.jsx:12,22,49`. HOMI adds the
  third text (L2) and the paragraph of its own check (L3).
- BR-API-189: `$KVADRO_ROOT/demo/app/src/features/listing/sections/AuthorSection.jsx:8-10,17-18`.
- BR-APP-137: `$KVADRO_ROOT/demo/app/src/features/listing/ListingCtaBar.jsx:11-75,87-91`,
  `ListingScreen.jsx:316-331,356,441-442`, `$KVADRO_ROOT/demo/app/src/styles/listing.css:554-577` and
  `feedback.css:120-125`.
- BR-APP-138: `$KVADRO_ROOT/demo/app/src/features/owner/OwnerForm.jsx:872-882,1026-1037,1052-1081`,
  `OwnerListings.jsx:49-51` and `OwnerPanel.jsx:128-129,204-205,287-297`. LB-APP-101 and LB-APP-102 are not reproduced.
- BR-API-201: `$KVADRO_ROOT/docs/api.md:1574-1580,1685-1688,1791-1792`.
- BR-APP-139: `$KVADRO_ROOT/demo/app/src/lib/telegram/share.js:73-84`, `$KVADRO_ROOT/demo/app/src/app/App.jsx:204-211`
  and `$KVADRO_ROOT/docs/api.md:1409-1410,1475-1476`.

All legacy line numbers are at r54.

## Tests

### Unit and component

- `tests/feed/badges.test.ts`, `tests/feed/ListingCard.test.tsx`: the table "Who placed the listing", with the realtor
  mark and an unknown origin; the order against the other badges; the shield's label for each mark.
- `tests/listing/ownerTier.test.ts`: the chip from the preview and from the card; the paragraphs and the foot per mark,
  origin and request mode; no legacy brand.
- `tests/listing/ListingCtaBar.test.tsx`: the note for every CTA state and deal, a request closed to this seeker, the own
  listing, the three languages. `tests/listing/ListingScreen.wiring.test.tsx`: the four paddings and the
  strip's place. `tests/ui/toast-host.test.tsx`: the five places.
- `tests/owner/{normalize,status}.test.ts`: a missing, empty or wrong code; `review` before `held` and after
  `withdrawn`; no actions for every status; locked.
- `tests/owner/steps.test.tsx`: the review with and without a code, after a publish, after an edit and loaded directly;
  the haptic and no confetti; «Открыть бот» with and without a bot's name; HOMI's hold as before.
- `tests/owner/{OwnerListingsPage,OwnerPanel}.test.tsx`: the note, no actions, no bar.
- `tests/deeplinks/owner.test.tsx`: `news` as `greeting`; another value reports nothing; the mark leaves the address.

### Backend

- `ListingSummaryTranslatorTest`, `ListingDataTest`, `NativeCardTest`, `ListingOverlayTest`: `owner_self` from legacy,
  from an old cache, on a native listing and after the realtor mark.
- `ListingDetailsTranslatorTest`: the new and the old labels in three languages, with an emoji before them, and the
  legacy brand.
- `OwnerPublishContractTest`: `review` with the code and without it; no review without the scenario, the realtor hold
  included.

### End to end

In cookie and header modes, against the API on stubs, with `launchApp` and `stubMedia`.

| Legacy scenario | HOMI test |
| --------------- | --------- |
| `owner-self-feed` | `tests/feed/{badges.test.ts,ListingCard.test.tsx}` |
| `owner-self-map-card` | `tests/feed/ListingCard.test.tsx`; the shield of a confirmed number in `e2e/map.spec.ts` |
| `owner-self-listing`, `owner-verified-listing`, `owner-verified-info`, `owner-listing-info-uz` | `e2e/listing-owner.spec.ts`; `tests/listing/ownerTier.test.ts` |
| `deposit-note-preview`, `-preview-sale`, `-sale`, `-pending`, `-post-deleted` | `e2e/listing-contact.spec.ts` (a rental and a sale); `tests/listing/ListingCtaBar.test.tsx` |
| `owner-form-publish`, `owner-form-review`, `owner-form-review-bot` | `e2e/owner-form.spec.ts`; `tests/owner/steps.test.tsx` |
| `owner-mine-review`, `owner-listing-mine-review` | `tests/owner/{OwnerListingsPage,OwnerPanel}.test.tsx` |
| `owner-form-new-news`, `owner-form-new-other` | `e2e/owner-form.spec.ts`; `tests/deeplinks/owner.test.tsx` |

## Acceptance checklist

- [ ] The badge, the shield, the chip and the sheet's title use the same words for one listing; a listing read from
      legacy never says «Опубликовано на HOMI», and the legacy brand shows nowhere.
- [ ] The info sheet has one paragraph, on a HOMI listing also the sentence of HOMI's check; no response time.
- [ ] No author label repeats the chip, in ru, uz and en.
- [ ] The deposit note shows as L6 says; in 320 px it is one line in the three languages; the last section, the share
      strip and the toast stand clear of the taller bar.
- [ ] A publish that goes to review shows the code and «Открыть бот», without confetti; without a code the sentence
      about the video is absent.
- [ ] A listing in review has the status «На проверке», its note and no actions (since WP-113 «Добавить фото» when asked), in the list and on the panel; HOMI's
      own hold looks as before.
- [ ] HOMI's server answers `review: false` and `review_code: null` for every owner listing.
- [ ] `?owner=new&from=news` opens the form with one `owner_entry {src: news}`; with the cabinet off neither.
- [ ] `make ci-frontend`, `composer ci:check` and the Playwright specs are green. WP-33 has the evidence and rows 78–83
      of the baseline are closed when this package merges.

## Open points

- Q-SYS-010: whether HOMI wants a check with a video from the flat before a publication. DEC-73 says no today.
- Q-API-095: what legacy sends as `status` and `held` during the review, and whether its lists carry `owner_self` and
  `deal_type` (its own open question 24).
- Q-API-096: who sends the link with `from=news`; no link of HOMI's bot carries it.
- `card.ownerSelfSource`, `owner.selfSource` and `owner.info.selfSourceText` are HOMI's own words, not the release's.

## As built

- **Labels.** `features/feed/ownerMark.ts` (`ownerMarkOf`) is the one rule of the badge, the map card's shield, the chip
  and the sheet; `chipMarkOf` (`features/listing/owner/ownerTier.ts`) reads the preview's flags until the card is there,
  then `owner.tier`, through the same rule. An origin the client does not know reads «Разместил хозяин».
- **Deposit note.** `depositNoteShown` / `useDepositNote` (`features/listing/cta/ListingCtaBar.tsx`) serve the bar and the
  page's padding; the toast has the placements `cta-deposit` and `share-deposit`.
- **Review.** `inReview` (`features/owner/status.ts`) is asked before `held` everywhere, and `withdrawn` wins over it.
  The own listing's page leaves the bar out (`useOwnerBar`) and keeps 16 px below. The card of «Мои объявления» shows
  the panel's note too, and a card without actions has no empty row. The success haptic belongs to the publish answer, so
  a done step loaded directly has none. A listing in review is locked, so an edit reaches its done screen only by address.
- **Review findings.** An author label with an emoji before it passed the filter of BR-API-189 and could show the legacy
  brand: fixed in `ListingDetailsTranslator::ownerLabel()`. `waitingRequests` (`features/owner/status.ts`) counts no
  requests on a listing in review, and a done step whose review has ended shows the celebration only for a published
  listing (HOMI's server never sends a review). Open, for the bot's owner: `ListingCardKeyboard::agentShown` reads
  `owner_verified` only, so a listing read from legacy with `owner_self` alone would keep the button «Это риелтор». It has
  no effect while `bot.dev010` is off (today): the button then stands on every card.
- **News launch.** `Launch.owner.from` (`greeting` | `news`) replaces WP-93's boolean.
- **Backend.** `owner_self` through `ListingSummary`, the two listing drivers and the realtor overlay; `review` and
  `review_code` on both owner answers, `false` and `null` from HOMI's own service; the scenarios `review` and
  `review_no_code`; the nine owner events of L12.
- **Checks before the pull request.** `php artisan test` 10 230 passed, 163 skipped (before L12; the analytics and
  contract tests after it, 479 passed); `vitest` of the app and `@homi/i18n` 5 018 passed; end to end, cookie mode, the owner,
  contact, form and map specs: 55 passed. One map scenario, "2.5 s on the list warms the map up",
  failed there because the worktree had no `backend/.env` (KI-82, fixed since) and passes in CI.
- **Left to people.** The uz and en words of `owner.selfSource` and `owner.info.selfSourceText`, and the ru ones, are the
  package's own: the Russian ones are accepted, the Uzbek ones are read before the launch, the English after it (DEC-149).
  The privacy page speaks of the mark of a verified owner («отметки проверенного хозяина»): the mark still exists for a
  confirmed number, and the text is approved (DEC-141).
