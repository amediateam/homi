# WP-93 — Catch-up: the share strip, `share_bot` and the greeting launch

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#267; production track: the deploy, then the pass inside Telegram) |
| Depends on | intake `index-iUBzVnPW` ([baseline.md](baseline.md#built-code-behind-the-pin), rows 74–77), WP-26, WP-32, WP-47, WP-52, WP-81 |
| Size | about 700–1000 changed lines with tests, M |
| Behaviour reference | `03` SCR-003, SCR-018, SCR-042, SCR-050, SCR-064, BR-APP-133 … BR-APP-136, LB-APP-099 and LB-APP-100; `05` TMA-011, TMA-012, TMA-030, TMA-037, TMA-046; `08` API-017, API-034, API-056; `02` BR-API-015, BR-API-119, BR-API-120, BR-API-123, BR-API-198, Q-API-094; `04` BOT-031; WP-33's thirteen r53 scenarios |
| Needs from the production track | The regular deploy of the backend and the Mini App. No environment key and no migration. The strip needs the bot's name in the Mini App's build (`NEXT_PUBLIC_TELEGRAM_BOT_USERNAME`), as the share button of the title row does today. Then the pass inside Telegram (the last item of the checklist). |

## Goal

After the user turns on the heart of a listing or contacts its author, the listing screen offers to send the listing
to somebody, rarely and for a few seconds. The journal tells the three share buttons apart. A user without access who
came by a bot link keeps the source `share_bot` up to the bot's attribution, and a form opened from the bot's greeting
is counted.

## Scope

- Row 74: the strip (SCR-064), its rules and its state `homi-share`.
- Row 75: one share action for the title row and the strip, `src` on `listing_shared`, and the three `share_prompt_*`
  events in the Mini App and in the backend catalogue.
- Row 76: the source `share_bot` and the post of `l_<n>-bot-<channel>-<post>` in the launch parser, and `s_share_bot` in
  the bot's start payload.
- Row 77: the greeting launch, in the Mini App and on the bot's button.
- Not here: links `l_<n>-bot-…` themselves (L13, Q-API-094); the API contract, which stays as it is; the texts, which
  the intake imported (`share.saved`, `share.together`, `share.cta`).

## Decisions that bind this package

- DEC-81 and DEC-89: nothing of the owner cabinet shows or is counted while it is off (L11).
- DEC-118: the no-access report carries the launch source as it came (L10).
- WP-26 D-5: a share picker that was shown and answers "not sent" ends quietly. The strip changes nothing in this.
- WP-32 and WP-47: an event name outside the catalogue stores nothing, so the Mini App and `config/analytics.php` get
  the names in one package (L12).
- `25` §4.2 keeps the existing contract and `25` §9 supplies the frontend test gates.

### Decided by the lead

Technical decisions, without DEC ids. "Legacy" is release `index-iUBzVnPW.js`.

- **L1 — State.** `homi-share` = `{ shown, ignored, closed, quietUntil }` (ms, counters), one for all listings, a
  `synced` key of `frontend/app/lib/storage.ts`. Every field is validated on read as `features/nudges/storage.ts`
  does (finite numbers, whole counters >= 0, a broken value reads as empty), and a store that refuses writes keeps
  the state in memory for the launch, by the same pattern.
- **L2 — Rules.** Show only when `closed < 2`, `now >= quietUntil` and `now - shown >= 3 days`. Shown: `shown =
  now`, `ignored + 1`; the second show in a row without an answer resets `ignored` to 0 and sets `quietUntil = now +
  30 days`. Shared from the strip: `ignored`, `closed`, `quietUntil` = 0. Closed with ×: `ignored = 0`, `closed +
  1`, quiet for 30 days. Shared from the title row: quiet for 30 days. Pure functions with `now` as an argument.
- **L3 — Occasions.** `fav`: the title row's heart turned on (`FavButton.onChange(true)`), «В избранном». `contact`:
  right after `contact_call` or `contact_write` was tracked, so only when something opened, from every place that
  calls (`useListingContact`: CTA, author row, original text), «Выбираете вместе?». `FavButton.onChange(false)` —
  the heart turned off or a failed save flipped it back — hides a `fav` strip without an event; a `contact` strip
  stays.
- **L4 — When it may show.** Not when one is shown already; not without a share link (`shareable`); not on the
  user's own listing (`details.owner.mine`); not while the app's toast shows (`currentToast("app")`); not while a
  sheet or another child route covers the listing (the address is not the listing's own: `matchRoute`). All of it is
  checked before the state is written and before `share_prompt_shown`, so a strip that cannot be seen is never
  counted. (Legacy counts one on the user's own listing.) Do not use `querySelector` for this: sheets are routes
  here, and hidden routes and leave copies stay in the document.
- **L5 — End.** Hides itself after 6 s (`fav`) or 10 s (`contact`) of time on screen: the timer stops while the
  document is hidden and starts anew from the full time on the return (`visibilitychange`); then
  `share_prompt_expired`. × gives the light haptic and `share_prompt_closed`. The strip's share hides it. The title
  row's share hides it too. Next keeps a hidden route alive, so the strip is cleared when the listing's route is
  hidden or unmounted (a layout effect's cleanup, as `FavButton` does with its tap) with no event; it never comes
  back by itself.
- **L6 — One share.** `useShareListing` stays the one owner of the share: `share(src)` with `header | fav |
  contact`, one lock for both buttons, `listing_shared { listing_id, src }` before trying, as today.
- **L7 — Layout.** Fixed above the CTA bar: 12 px from the column's edges, `bottom: 84px + --bottom-inset`, under
  the CTA level or equal to it and inside the layer, 18 px corners, `bg-sheet`, `rise-in`, no motion under reduced
  motion; column width as the CTA's (608 px). One wide button (share icon 20 px, a small hint line and the bold 15
  px `share.cta`, at least 48 px high) and the round × (`common.close`, X 18 px). Use the tokens and patterns of
  `NudgeFrame.tsx`, `ListingCtaBar.tsx` and `ListingTitleRow.tsx`. While it shows, the listing's bottom padding is
  `164px + --bottom-inset` (else 88), and the app's toast sits at `--bottom-inset + 156px`: a new `BottomMark`
  `share` in `lib/ui/shellState.ts` that wins over `cta`. No `body:has()` rule.
- **L8 — Leave.** `leaveRef("toast", { selector: "[data-share-strip]" })`, as the toast. The copy must not answer to the
  strip's selector (`packages/ui/src/lib/leave.ts`: attributes no stylesheet reads are dropped, `IDENTITY` always); a
  test pins it.
- **L9 — Accessibility.** As `NudgeFrame`: `role="status"` with `aria-live="off"` on the card, and a live line that
  is always in the document announces its title once.
- **L10 — Launch links.** `l_<n>-bot` and `l_<n>-bot-…` have the source `share_bot`; the channel and post are also
  read after `bot-` (`l_<n>-bot-<channel>-<post>`), so the no-access screen offers the post. `POST /no-access` takes
  `share_bot` already (its pattern allows `_`); pin it with a test case. The bot's `StartPayloadParser` refuses
  `s_share_bot` today (its source pattern has no `_`), so the attribution would be lost: accept exactly
  `s_share_bot` as kind `Source`, source `share_bot`, with the usual `--l<n>` and `--v…` suffixes. Do not widen the
  general pattern.
- **L11 — Greeting.** `?from=greeting` counts only on an owner launch of kind `new` (`owner_new`, `owner-new`,
  `?owner=new`). `LaunchRedirector` sends `owner_entry { src: "greeting" }` once, when it consumes that launch and
  opens the form (not when the cabinet is off and the target is dropped), and removes `from=greeting` from the
  address together with `owner`. Other values of `from` stay (`from=radar` is a radar's feed). The bot's «Сдать
  квартиру» button (`MiniAppUrl::ownerNew()`, the reply to `/start owner_new` sent with the welcome) gets
  `from=greeting`; no other caller's address changes.
- **L12 — Events.** The backend catalogue (`backend/config/analytics.php`) gains `share_prompt_shown`,
  `share_prompt_expired`, `share_prompt_closed` with `listing_id` int and `src` enum `fav | contact`;
  `listing_shared` gains `src` enum `header | fav | contact` (optional, as every property). The client vocabulary is
  then 26 names. `owner_entry` stays outside the catalogue, as today. The Mini App's `lib/analytics/events.ts`
  follows.
- **L13 — Open.** Nothing in HOMI issues `l_<n>-bot-…` links yet: `ShareService` sends `l_<n>`. Who issues them in
  legacy is legacy's own open question 23 (`$KVADRO_ROOT/docs/api.md` §14). Recorded as an open question, not built.
- **L14 — Only on the screen that stays.** Nothing is offered while only the preview is there, nor in the screen's
  fallback instance, which may already hold the details of a listing opened again: the resolved instance replaces the
  fallback and would drop a strip that was already counted. An own listing is known only from the details, too. A heart
  tapped in that moment brings no strip.
- **L15 — An ignored tap.** A share tap that the lock ignored is not a share: it changes neither the state nor the
  strip (LB-APP-100).

## Design

### Rules and state

`frontend/app/features/listing/share/sharePrompt.ts` (new) holds the type `SharePromptSrc = "fav" | "contact"`, the
times of L2 and L5 as named constants, the read and write of `homi-share` with the memory fallback of
`frontend/app/features/nudges/storage.ts:81`, and pure functions that take the state and `now`:

| Function | Result |
| -------- | ------ |
| may show | `closed < 2`, `now >= quietUntil`, `now - shown >= 3 days` |
| shown | `shown = now`, `ignored + 1`; at 2 → `ignored = 0`, `quietUntil = now + 30 days` |
| shared from the strip | `ignored`, `closed` and `quietUntil` = 0; `shown` stays, so the next strip is at least 3 days away |
| closed | `ignored = 0`, `closed + 1`, `quietUntil = now + 30 days` |
| shared from the title row | `quietUntil = now + 30 days`; the counters stay |

`homi-share` joins `SyncedKey` and `STORAGE_POLICY` (`frontend/app/lib/storage.ts:15`, `:25`), and with them the restore
before the first data request (WP-21). No listing number is stored.

### The strip on the listing screen

`useSharePrompt(number, …)` (new, same folder) owns the shown strip, its timer and its events; `SharePromptStrip` (new)
draws it. `ListingBody` (`frontend/app/features/listing/ListingScreen.tsx:207`) connects them:

- **Offer.** One function takes the occasion and runs the checks of L4 and then L2, in this order: writes the state,
  shows the strip, sends `share_prompt_shown`. A contact opens some time after its tap, so the checks read the screen
  as it is when the contact opened. A listing hidden meanwhile gets no strip and no count.
- **`fav`.** `ListingTitleRow` passes the heart's `onChange` through
  (`frontend/app/features/listing/ListingTitleRow.tsx:49`). `FavButton` also calls `onChange(true)` when the
  **removal** of a favourite failed and the heart came back (`frontend/app/features/feed/FavButton.tsx:103`). That is
  no occasion: the caller must be able to tell a restored heart from a tap.
- **`contact`.** `useListingContact` (`frontend/app/features/listing/cta/useContact.ts:138`) reports an opened contact
  right after the event in its `dial` and `write` (`:153`, `:183`), which covers the CTA, the author row and the
  original text.
- **Share.** `share(src)` of `useShareListing` (`frontend/app/features/listing/share/useShareListing.ts:55`) answers
  whether the tap started a share. Only then does the title row's tap start the quiet period and hide the strip, and
  the strip's tap reset the counters and hide it. A tap that the lock ignored changes nothing (LB-APP-100). L2 and L6
  speak of a share, not of a tap; legacy sets the quiet period in both cases.
- **End.** The timer of L5 runs only while the document is visible. The clearing on a hidden route is a layout effect's
  cleanup, so a listing opened again from the router's cache has no strip.

The strip renders after the bar at the bottom of the screen, inside the layer. Its texts are `share.saved` or
`share.together` over `share.cta`, and `common.close` for the ×. The list's hearts (`ListingCard`) are no occasion.

### Toast and padding

`BottomMark` gains `share` (`frontend/app/lib/ui/shellState.ts:194`), which `toastPlacement()` (`:230`) checks before
`cta`; the strip marks it while it is mounted, and `APP_BOTTOM` (`frontend/app/features/shell/ToastHost.tsx:20`) gets
156 px. A toast that comes while the strip shows stands above it; a strip never comes over a toast (L4). The listing's
bottom padding follows the strip's state in `ListingBody`.

### Launch links

- `sourceOf` (`frontend/app/lib/deeplinks/parse.ts:51`): `-bot` followed by the end or by `-` gives `share_bot`;
  `l_<n>-botanik` stays `share`. `postUrlOf` (`:67`) takes `bot-` where it takes `seo-`.
- `noAccessStartUrl` (`frontend/app/lib/deeplinks/build.ts:47`) needs no change: it passes the source on and gives
  `s_share_bot--l<n>`.
- `StoreNoAccessRequest` (`backend/app/Http/Requests/Api/V1/StoreNoAccessRequest.php:48`) needs no change; a test pins
  it.
- `StartPayloadParser` (`backend/app/Telegram/DeepLinks/StartPayloadParser.php:69`) gets one exact case before the
  general source pattern.

### Greeting

- `parseLaunch` marks an owner launch of kind `new` when the page query has `from=greeting`; a listing link still wins
  over an owner launch, and the mark goes with it.
- `LaunchRedirector` (`frontend/app/features/shell/LaunchRedirector.tsx:100`) sends the event where it opens the
  target. After the first-launch pickers the query comes from `launchQuery()`
  (`frontend/app/lib/deeplinks/launch.ts:147`), as `owner=new` does.
- `LAUNCH_PARAMS` (`:20`) gains `from`, which `isLaunchParam` (`:26`) takes only with the value `greeting`, as it takes
  `owner` only with `new`.
- `MiniAppUrl::ownerNew()` (`backend/app/Telegram/DeepLinks/MiniAppUrl.php:36`) has one caller, the greeting's handler
  (`backend/app/Telegram/Handlers/Owner/OwnerNewStart.php:16`), so the mark goes into the method.

## Files

| File | Change and current anchor |
| ---- | ------------------------- |
| `frontend/app/features/listing/share/sharePrompt.ts`, `useSharePrompt.ts`, `SharePromptStrip.tsx` (new) | Rules and state, the strip's life, the strip. |
| `frontend/app/features/listing/share/useShareListing.ts:38` | `share(src)` with the answer whether a share started; `src` on `listing_shared`. |
| `frontend/app/features/listing/ListingScreen.tsx:207`, `ListingTitleRow.tsx:49`, `cta/useContact.ts:138` | Occasions, the title row's share, padding, the strip. |
| `frontend/app/features/feed/FavButton.tsx:103` | A restored heart is told apart from a tap. |
| `frontend/app/lib/storage.ts:15` | `homi-share`, synced. |
| `frontend/app/lib/ui/shellState.ts:194`, `frontend/app/features/shell/ToastHost.tsx:20` | The bottom mark `share` and the toast's place. |
| `frontend/app/lib/analytics/events.ts:45` | Three events, `src` of `listing_shared` and `greeting` of `owner_entry` (`:64`), the list of names (`:94`). |
| `frontend/app/lib/deeplinks/parse.ts:51`, `frontend/app/features/shell/LaunchRedirector.tsx:20` | `share_bot`, the post, the greeting mark, its event and the cleaned address. |
| `backend/config/analytics.php:151` | Three names, `src` of `listing_shared`; the comment's count at `:24`. |
| `backend/app/Telegram/DeepLinks/StartPayloadParser.php:69`, `backend/app/Telegram/DeepLinks/MiniAppUrl.php:36` | `s_share_bot`; `from=greeting`. |
| Tests | New `frontend/app/tests/listing/{sharePrompt.test.ts,useSharePrompt.test.tsx}` and `frontend/app/e2e/share-prompt.spec.ts`; the suites named in "Tests". |
| `docs/migration/wave-1/baseline.md` and [WP-33](WP-33-frontend-acceptance.md) | Rows 74–77 closed at merge, the thirteen scenarios with their evidence. |

## Steps

1. Backend: the catalogue, `s_share_bot`, `from=greeting`, with their tests.
2. `sharePrompt.ts` with the storage key and the unit tests of the rules.
3. `share(src)` and the events, then the occasions, `useSharePrompt`, the strip, the toast's place and the padding.
4. The launch parser, the greeting's event and the cleaned address.
5. The browser journeys, the gates, the evidence in WP-33 and in the baseline.

## Behaviour to reproduce

- BR-APP-133: the occasions and the rules of showing, with the two deviations L3 (a call counts only when something
  opened; legacy counts a started call) and L4 (the own listing is never counted, LB-APP-099). See
  `$KVADRO_ROOT/demo/app/src/features/listing/sharePrompt.js:5-19`,
  `$KVADRO_ROOT/demo/app/src/features/listing/hooks/useSharePrompt.js:35-50` and
  `$KVADRO_ROOT/demo/app/src/features/listing/hooks/useListingContact.js:90,97`.
- BR-APP-134: how the strip ends, and one share with one lock. LB-APP-100 is not reproduced ("Share" above). See
  `$KVADRO_ROOT/demo/app/src/features/listing/ListingScreen.jsx:238-287,336-340`.
- BR-APP-135: `$KVADRO_ROOT/demo/app/src/lib/telegram/startParam.js:67-94` and `$KVADRO_ROOT/docs/api.md:1422-1425`.
- BR-APP-136: `$KVADRO_ROOT/demo/app/src/lib/telegram/share.js:73-78`, `$KVADRO_ROOT/demo/app/src/app/App.jsx:204-211`
  and `$KVADRO_ROOT/docs/api.md:1391-1393`. Legacy sends the event when the App mounts, once per load and without a
  cabinet switch; L11 ties it to the opened form.

All legacy line numbers are at r53.

## Tests

### Unit and component

- `sharePrompt.test.ts`: the table of "Rules and state" with a fixed `now`, both sides of every limit (3 days, 30
  days, the second ignored show, the second close); a missing, broken and partly wrong value; a store that refuses
  writes keeps the state for the launch.
- `useSharePrompt.test.tsx`: no strip, no state change and no event for each condition of L4 alone — a strip already
  shown, no share link, the own listing, an app toast, a child route over the listing. The timers of 6 s and 10 s with
  one `share_prompt_expired`; a hidden document stops the timer and the return starts it from the full time; ×; the
  strip's share; the title row's share; a tap ignored by the lock changes nothing; the heart turned off hides `fav`
  and leaves `contact`; a hidden and reshown route has no strip and sent no event.
- `useShareListing.test.tsx`: `src` in the event, one lock for two sources, the answer of an ignored tap.
- `useListingContact.test.tsx`: the contact is reported from the CTA, the author row and the original text; not when
  nothing opened, not for «Открыть пост».
- `FavButton.test.tsx`, `ListingTitleRow.test.tsx`: the heart's changes, a failed save and a failed removal.
- `ListingScreen.wiring.test.tsx`: the heart, a call and the title row's share; no strip on the preview, on the
  fallback of a listing opened again and without a bot's name; the padding with and without the strip.
- `toast-host.test.tsx`, `shellState.test.tsx`: `share` wins over `cta`, and `cta` is back after it.
- `useSharePrompt.test.tsx`: the strip's leave copy does not answer to `[data-share-strip]` (L8).
- `tests/storage.test.ts`: `homi-share` is mirrored and restored. `tests/analytics/callsites.test.ts`: the names and
  their call sites.
- `tests/deeplinks/parse.test.ts`: `l_3-bot`, `l_3-bot-`, `l_3-bot-kvadro_uz-123`, `l_3-botanik`, a post without a
  source and after `seo-` as before. `tests/deeplinks/owner.test.tsx`: the greeting for `owner_new`, `owner-new` and
  `?owner=new`; none for `o_<id>`, for a listing link and with the cabinet off; one event per launch, also after the
  city pick; `from=greeting` leaves the address and `from=radar` stays.

### Backend

- `ActionLoggerCatalogueTest.php:35`: 26 client names. `EventsTest.php` and `EventsContractTest.php`: the three events
  and `listing_shared.src` are stored, a foreign `src` is dropped, `owner_entry` answers `204` and stores nothing.
- `NoAccessTest.php`: `source: share_bot`. `StartPayloadParserTest.php`: `s_share_bot`, with `--l<n>` and with `--v…`;
  a source with another `_` stays unknown.
- `MiniAppUrlTest.php:76` and `OwnerNewStartTest.php:25`: `owner=new&from=greeting` with and without a query in the base
  address; `listing()` and `radar()` unchanged.

### End to end

`e2e/share-prompt.spec.ts` in cookie and header modes, against the API on stubs, with `launchApp` and `stubMedia`.
Without a bot's name a listing has no share link and no strip, so the spec needs a build that has one: the Mini App's
Playwright build sets none today, only the landing's does (`frontend/playwright.config.ts:197`).

| Legacy scenario | HOMI test |
| --------------- | --------- |
| `share-prompt-fav`, `-expired`, `-close` | `share-prompt.spec.ts`: the strip above the CTA bar with its hint, gone after its time; × and the state |
| `share-prompt-call`, `-share` | `share-prompt.spec.ts`: the other hint, one call of the share picker, the events with `src` |
| `share-prompt-write` | `useListingContact.test.tsx`: «Написать» reports the opened contact |
| `share-prompt-fav-undo`, `-recent`, `-closed-twice`, `-ignored`, `-header` | `sharePrompt.test.ts`, `useSharePrompt.test.tsx` |
| `no-access-bot-link` | `e2e/gates.spec.ts`: the post under the main button, the reported source; `tests/deeplinks/build.test.ts`: the bot link `s_share_bot--l<n>`, which this build has no bot name for |
| `owner-form-new-greeting` | `tests/deeplinks/owner.test.tsx`; the launch in `e2e/owner-form.spec.ts` |

A sheet opened over a strip leaves it as it is, with its time running (`useSharePrompt.test.tsx`). In the browser, the
last section can be scrolled clear of the strip. Legacy's own report names what its parity run does not check: the end after 10 s, the
restart of the timer, the refusal over a toast or a sheet, an empty bot name, `l_<id>-bot` alone and the DeviceStorage
mirror. The unit tests above cover them.

## Acceptance checklist

- [ ] The strip shows, ends and stays away as L2–L5 say, and every show that was counted could be seen.
- [ ] One share runs at a time for both buttons, `listing_shared` carries `src`, and an ignored tap changes no state.
- [ ] The strip stands above the CTA bar in 320 px and in 608 px, in ru, uz and en, in light and dark; it covers no
      text at the end of the page; the toast stands above it.
- [ ] A screen reader announces the strip once; both buttons have names; no motion under
      reduced motion.
- [ ] `l_<n>-bot-<channel>-<post>` shows the post on the no-access screen, and `s_share_bot--l<n>` reaches the bot's
      attribution as `share_bot`.
- [ ] The greeting's button opens the form with one `owner_entry {src: greeting}`; with the cabinet off neither.
- [ ] The backend stores the three events and `src`.
- [ ] `make ci-frontend`, `composer ci:check` and the Playwright specs are green. WP-33 has the evidence and rows 74–77
      of the baseline are closed when this package merges.
- [ ] After the regular deploy, inside Telegram on iOS and Android: the strip after the heart; after «Позвонить», with
      the return from the call; its share with the prepared message. Record the devices and versions in the WP-33
      manual pass.

## Open points

- Who issues the links `l_<n>-bot-…` (L13, `02` Q-API-094). Until HOMI has such a link, `share_bot` comes only from
  links made elsewhere.

## Handoff

- Built as designed. `useSharePrompt` keeps one ref with the checks of L4 of the latest render, because a contact opens
  seconds after its tap; `mine` is `null` until the lasting screen has the details (L14).
- `FavButton`'s `onChange` has a second argument, `restored`, for a heart that a failed save put back.
- The strip's spec needs a build with a bot's name, so it runs with the tag `@analytics` in the run of
  `E2E_ANALYTICS=1`, the one special build; every other run still has no bot's name, as the older specs expect.
- Independent review (a Claude `executor`; Codex and Gemini were out of quota): two medium defects and two medium test
  gaps, fixed; a second round found one more path of the first defect, fixed with its test. All of them were a strip
  counted on a screen that did not stay (L14).
- Checks of the lead, local: the app's unit suite 4 786 passed; `pnpm -r lint`, `pnpm -r typecheck`, `types:check` and the
  app's build exit 0; Pint and PHPStan clean; `composer openapi:check` exit 0, the contract is unchanged;
  `share-prompt.spec.ts` and `analytics.spec.ts` 12 passed; the two launch scenarios and the contact specs 15 passed.
  Pest: 10 219 passed, one failure of the worktree only (`ExampleTest`: the frozen UI was not built there).
- The pull request carries the intake of `index-iUBzVnPW` as well: the coverage check needs a new screen and its
  end-to-end test in one merge.
- Open: Q-API-094 (who issues `l_<n>-bot-…` links) and the pass inside Telegram.
