# WP-91 — Catch-up: live GL failure and the early Telegram callback

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#247 merged; the deploy and the pass inside Telegram on Android) |
| Depends on | intake `index-Bu4n8zm5` ([baseline.md](baseline.md#built-code-behind-the-pin), rows 70–73), WP-21, WP-28, WP-37, WP-81, WP-32 |
| Size | about 450–700 changed lines with tests, S/M |
| Behaviour reference | `03` SCR-001, SCR-002, SCR-011, SCR-018, SCR-021, SCR-051, BR-APP-132, LB-APP-019 and LB-APP-095 … LB-APP-098; `05` TMA-049; `08` API-034, RES-007, RES-008; WP-33's five r52 GL scenarios |
| Needs from the production track | The regular Mini App deploy only. No backend change, environment key or migration. Then the manual pass on Telegram Android and, if available, on a device where GL fails. |

## Goal

A running search map, listing preview or fullscreen spot, or owner point picker recovers onto Leaflet on the
same runtime signals as the pinned release. Later maps in the document start on Leaflet, including maps that
were waiting for GL code when the failure occurred. Android's native callback has a target before the Telegram
SDK loads.

## Scope

- Rows 70–72 cover the shared watcher, map-local classification, the checks before GL construction, and the
  existing search, spot and picker replacement paths.
- Row 73 covers the ES5 boot stub and the generated inline output. The boot and gate tests exercise delayed SDK
  loading with and without launch data.
- WP-37 continues to own the map render-error retry. WP-28 owns the raster basemap fallback. The WP-32 journal
  and error payload and the API contract stay as specified.

## Decisions that bind this package

- DEC-44 and `25` §3.8 specify the GL and Leaflet engines. The catch-up uses the existing Leaflet views, tile
  policy and renderer-specific camera behaviour.
- ADR-0020 and WP-21 specify the document nonce. The early stub travels in the existing first nonce-bearing script.
- `25` §4.2 keeps the existing contract and `25` §9 supplies the frontend test gates. WP-33 uses the results
  of this package in its acceptance pass.

### Decided by the lead

- **L1 — Window errors.** Each mounted GL map listens to `window` `error` events. Match
  `event.error?.message ?? event.message` against `/webgl|shader|could not compile/i` when the extracted value
  is a string. There is no `unhandledrejection` watcher. The five legacy journeys use this window path, and a
  false positive costs the Leaflet fallback for the rest of the document (LB-APP-095, a decision).
- **L2 — Map errors.** Keep typed `GPUInitializationError` as `webgl` and worker startup as `chunk`.
  Send basemap-source errors to `useBasemap` before the generic message match, using the basemap's `sourceId`
  to identify them. A remaining map error with a matching message is `webgl`. One helper supplies classification
  and the disposable watcher for all three GL implementations, so the new trigger is consistent and the existing
  typed, worker and raster paths keep their meanings.
- **L3 — Open maps.** The failing map switches itself, and an open search map follows the engine subscription.
  An already-open spot or picker switches on its own failure or through its own window watcher. Every later
  mount uses Leaflet. This keeps HOMI's existing propagation and leaves a healthy open spot or picker in use
  after another map's local failure (LB-APP-098 records the legacy local-only rule).
- **L4 — Late GL.** Recheck the document's failure flag after each pending GL import resolves and before creating
  the map. Use Leaflet if the document failed while waiting. Remove a GL handle returned after its own fallback
  started, as spot and picker already do. This prevents a stale engine choice from creating GL after a failure.
- **L5 — Memory.** Use the document-local state in `markGlFailed`. It beats `?map=gl` and the saved choice until
  reload. Keep storage for the user choice only, so a transient failure can be retried on a new document.
- **L6 — Telegram stub.** Install the absent-only ES5 callback in `boot/stubs.js`, then regenerate the inline
  file through `boot/build.mjs`. Supply only the namespace and `WebView.receiveEvent`; preserve an existing
  `Telegram` and `WebView`. The SDK remains responsible for `WebApp`, `initData` and native capabilities.
  The early callback needs a target even before platform detection, while launch identity must still come from
  the real SDK or launch fragment.
- **L7 — Picker readiness.** Keep «Готово» disabled until the Leaflet map is ready, and use the picker's original
  start view. This keeps the confirmation tied to a live map and avoids legacy's enabled no-op (LB-APP-096).
- **L8 — Reporting.** Keep the single `map_gl_failed` report per document through `reportError`, alongside
  the ordinary `app_error` for a qualifying window error. The map diagnostic identifies the engine change and
  the global report describes the original exception. Pin the count when both paths run.

## Design

### Shared GL watcher

Add `features/map/gl/glFailure.ts` under `frontend/app/` with these exports. Use a type-only import
for `GlMap` from `frontend/app/features/map/gl/useMapInstance.ts:39`.

```ts
isGlFailureMessage(message: unknown): boolean
classifyGlMapError(event: { error?: unknown; sourceId?: unknown }, isGpuError: (error: unknown) => boolean):
  "webgl" | "chunk" | "basemap" | null
watchGlFailure(
  map: Pick<GlMap, "on" | "off">,
  options: {
    isGpuError(error: unknown): boolean;
    onFail(reason: "webgl" | "chunk"): void;
    onVectorError(): void;
  },
): () => void
```

Use the loaded module's `GPUInitializationError` in each caller's predicate. For a map event, classify the
typed GPU error first, then the existing `Worker failed to load` message prefix, then an explicit
`sourceId === BASEMAP_SOURCE`, then the string pattern over `event.error?.message`. Use
`frontend/app/features/map/gl/style.ts:27` for `BASEMAP_SOURCE`. A map event lacking the basemap `sourceId`
must still reach the matcher even if the active style uses vector tiles. Raster errors with unrelated
messages leave the engine alone.

The watcher owns one map `error` listener and one window `error` listener per instance. Use a per-watcher
latch shared by both listeners. On failure, set the latch and detach both listeners before calling `onFail`.
Dispatch basemap events to `onVectorError` while active through the caller's existing `useBasemap` path.
Return the same idempotent disposer for ordinary teardown and to make any in-flight callback inert.
Leave document state and reporting in the existing `onFail` paths. The latch belongs to the instance so every mounted watcher can respond to the same window
event even after the first watcher sets the document flag. Leave the original window event available to
`lib/errors/global.ts:53`.

### Construction and replacement

- Expose a read-only `hasGlFailed(): boolean` in `engine.ts` over its existing module-local flag. Reuse
  `markGlFailed` and the existing engine subscription.
- Search: after `loadMapLibre()` resolves, check cancellation, then check `hasGlFailed()` before
  `new maplibre.Map`. On an already failed document take the existing `failOnce("webgl")` path so the
  search shell also closes a drawing if present. Preserve constructor and import rejection handling.
  Replace the runtime error listener with the helper. Dispose the watcher with the click listener before
  `map.remove()`, and retain camera and debug-handle cleanup. The search screen continues to render the
  renderer selected by `useEngine()`.
- Spot and picker: in `start` and `begin`, after `loadEngine("gl")` resolves and the cancellation guard
  passes, check `hasGlFailed()`. On an already failed document call the same function with `"leaflet"`
  and return before `loaded.create`; this needs no new report. Their GL `create` functions are synchronous
  after library loading. Wire the helper to their existing `onFail` and `input.onVectorError` and dispose
  it in the returned handle's `remove()`. Keep the same-run failed latch and remove a late handle instead of
  attaching it. A cancelled effect creates nothing.
- The spot carries the current user location and the spot input to Leaflet. The picker returns to loading
  until the replacement attaches with its original `start`. Reset the picker's label coordinates and pin movement
  to match that view if GL failed after a pan. The confirmation is disabled throughout the loading interval.
  Already-open spot and picker maps continue to read their engine at mount.

### First boot script

Append to `frontend/app/boot/stubs.js`:

```js
window.Telegram = window.Telegram || {};
window.Telegram.WebView = window.Telegram.WebView || { receiveEvent: function () {} };
```

Run `node boot/build.mjs` from `frontend/app/` to produce `boot/inline.generated.ts`. The locale layout
inlines `BOOT_STUBS` before the optional emulator and `BOOT_SCRIPT` (`frontend/app/app/[locale]/layout.tsx:70`).
The async SDK still gets the nonce (`frontend/app/boot/boot.js:278`). Keep readiness and launch checks in
`frontend/app/boot/boot.js:42`, `frontend/app/lib/telegram/sdk.ts:66` and
`frontend/app/features/gates/resolveGate.ts:80`, along with the dev emulator and test fake. The WebView-only
object supplies a callable target without supplying launch data.

## Files

| File | Change and current anchor |
| ---- | ------------------------- |
| `frontend/app/features/map/gl/glFailure.ts` (new) | Matcher, classifier and disposable watcher. Use the source id already read by `frontend/app/features/map/gl/useMapInstance.ts:181`. |
| `frontend/app/features/map/engine.ts:80` | Read the flag set by `markGlFailed` at `frontend/app/features/map/engine.ts:131`. |
| `frontend/app/features/map/gl/useMapInstance.ts:137` | Search construction, runtime watcher and cleanup. The existing response is in `frontend/app/features/map/MapScreen.tsx:278`. |
| `frontend/app/features/listing/spot/spotGL.ts:99` and `frontend/app/features/listing/spot/useSpotMap.ts:126` | Spot GL creation and disposal, pending import and fallback for preview and fullscreen. |
| `frontend/app/features/owner/place/pickGL.ts:34` and `frontend/app/features/owner/place/usePickerMap.ts:102` | Picker GL creation and disposal, pending import and fallback. The readiness guard is in `frontend/app/features/owner/place/PlacePicker.tsx:160`. |
| `frontend/app/boot/stubs.js:1` and `frontend/app/boot/inline.generated.ts:3` | Add and generate the stub with `frontend/app/boot/build.mjs:12`. The nonce-bearing entry is `frontend/app/app/[locale]/layout.tsx:70`. |
| `frontend/app/tests/map/glFailure.test.ts` and `frontend/app/tests/owner/usePickerMap.test.tsx` (new) | Watcher and picker lifecycle tests. |
| `frontend/app/tests/map/MapViewGL.test.tsx:438`, `frontend/app/tests/listing/spotEngines.test.ts:226`, `frontend/app/tests/listing/useSpotMap.test.ts:257`, `frontend/app/tests/owner/PlacePicker.test.tsx:51`, `frontend/app/tests/map/engine.test.ts:248`, `frontend/app/tests/boot/boot.test.ts:154` | Extend the existing renderer, readiness and boot regressions. |
| `frontend/app/e2e/map-leaflet.spec.ts:997`, `frontend/app/e2e/spot-map.spec.ts:253`, `frontend/app/e2e/owner-form.spec.ts:29`, `frontend/app/e2e/boot-failure.spec.ts:79` | Use the existing browser suites and their fixture guard. |
| `frontend/app/e2e/gl-recovery.ts` (new) | Share the browser error injection and the canvas observer across the renderer journeys. |
| `docs/migration/wave-1/baseline.md` and [WP-33](WP-33-frontend-acceptance.md) | Record the acceptance evidence in WP-33 and close baseline rows 70–73 at merge. |

## Steps

1. Add the shared classifier and watcher along with unit tests for message extraction, routing and disposal.
2. Wire search, spot and picker to the helper. Add the pre-construction rechecks and the late-handle and
   one-shot integration tests.
3. Add and regenerate the boot stub. Cover the absent-only assignments in the boot unit tests.
4. Add the browser journeys and delayed SDK checks. Run the frontend gates and record the results in WP-33.
5. Hand the deploy and device checks below to the production track.

## Behaviour to reproduce

- BR-APP-132 and LB-APP-019: a watched GL failure replaces the live renderer. The legacy watcher sets its
  flag before calling the fallback and tears down both listeners. Subsequent maps bypass GL even when it was
  forced. See `$KVADRO_ROOT/demo/app/src/features/map/engine.js:78`,
  `$KVADRO_ROOT/demo/app/src/features/map/engine.js:96` and
  `$KVADRO_ROOT/demo/app/src/features/map/engine.js:139`.
- SCR-011, SCR-018, SCR-021 and SCR-051: search, spot preview/fullscreen and the owner picker all recover.
  The search cancels an active lasso and keeps the search filters. The picker keeps HOMI's readiness guard
  per L7. The accepted false positive and propagation rules are L1 and L3. See
  `$KVADRO_ROOT/demo/app/src/features/map/gl/useMapInstance.js:103`,
  `$KVADRO_ROOT/demo/app/src/features/listing/spot/SpotMap.jsx:48`,
  `$KVADRO_ROOT/demo/app/src/features/owner/PlacePicker.jsx:110` and
  `$KVADRO_ROOT/demo/app/docs/RECOVERY.md:190`.
- TMA-049 and LB-APP-097: the Android callback has its early no-op target and normal outside gating still
  works. Legacy changed the first of its three static hashes. HOMI supplies the document nonce. See
  `$KVADRO_ROOT/demo/app/index.html:20` and `$KVADRO_ROOT/docs/api.md:1510`.

## Tests

### Unit and component

- In `glFailure.test.ts`, cover each message alternative independently with mixed case. Cover a
  non-matching string, missing message and a non-string value. For window events, cover an Error with a
  matching message, message-only fallback, precedence of a present non-matching Error message over a
  matching event message, and no matching through rejection events. For map events, only the error object's
  message is a text signal. Cover a typed GPU error with unrelated text, a worker-prefix error also
  containing matching text, a basemap-source error containing matching text, and a matching error without
  that source id. A map event followed by a window event calls `onFail` once. Disposing removes both
  listeners; no map or window signal after disposal calls either callback.
- Extend `MapViewGL.test.tsx` and `spotEngines.test.ts` at their existing emitter tests. Check that a
  live matching event uses the fallback callback, typed GPU remains `webgl`, worker remains `chunk`, and
  explicit vector-source failure takes the raster path with `map_tiles_failed` and GL stays selected.
  In search, resolve a deferred GL library after another map sets the flag and assert zero constructor calls.
  In spot and picker hold the pending load, set the flag through `markGlFailed`, then resolve and assert
  zero GL creates and one Leaflet create. Also cover a synchronous failure followed by a returned GL
  handle, repeated failure callbacks, and unmount while the import is pending. Assert one disposal and
  one Leaflet start when still mounted.
- For L3, mount two spot instances and invoke a map-local failure on one. Assert the other remains GL until
  its own watcher runs, with a later mount opening on Leaflet. In the picker hook, another map setting the
  flag leaves an attached GL handle in use. Assert the open search view follows its existing subscription.
- For picker, hold Leaflet while the GL instance fails. Assert loading and disabled «Готово» with no
  confirmation, then attach Leaflet and assert enabled with the original start view. Use the component's
  existing loading-state assertion and the lifecycle hook with controlled loaders.
- For reporting, exercise the real global listener and `markGlFailed` with a mocked `track` sink.
  Fire one matching window error with two watchers mounted and assert exactly two `app_error` reports
  for that event, one for the original message and one whose message is `map_gl_failed`. A later
  map-local failure or duplicate callback adds no second map diagnostic. Keep existing error-report
  caps and deduplication (`frontend/app/lib/errors/report.ts:49`). Use `resetEngineForTests` (`frontend/app/features/map/engine.ts:193`).
- In `boot.test.ts`, run the source and generated stubs with no Telegram namespace, an existing namespace
  without WebView, and a preinstalled WebView. Check callable no-op, object identity where it existed,
  absence of `WebApp`, and generation freshness.

### End to end

In the existing Mini App Playwright suites, use `launchApp`, `stubMedia` and the project's SDK and tile
route guard. Pick GL with `?map=gl`, wait for the real MapLibre renderer, then run
`window.dispatchEvent(new ErrorEvent("error", { message: "WebGL: CONTEXT_LOST_WEBGL" }))` in the page.
Assert renderer DOM and removal of the old GL instance. Keep navigation in the same document. Run the
journeys in cookie and header modes. For the new spot cases, use the existing helpers with the active
project's mode and the GL engine descriptor's query set to `?map=gl`.

| Scenario | HOMI test and assertions |
| -------- | ----------------------- |
| `gl-crash` | `map-leaflet.spec.ts`: `openMap` with `?map=gl&mapdebug`, wait for `glView` and its canvas, then enter the lasso and inject. Check that the GL canvas is gone and `window.homiMap` now points to Leaflet, which also publishes its handle in debug mode. Assert that `draw` is removed while the filters stay. |
| `gl-crash-return` | `map-leaflet.spec.ts`: after that live failure, use the visible `[data-view-toggle]` to return to the list, then `toMap` and `stacksDrawn`. Assert Leaflet on return and no second GL canvas creation. Count renderer canvases with an observer from before the first map so a transient second create also fails the test. |
| `gl-crash-spot` | `spot-map.spec.ts`: use `openOverFeed`, `miniReady` and `fullscreenReady` for the stub listing. Confirm both instances exist, then inject once with fullscreen open. Count both instances with `maps`, which includes the covered listing. Check two Leaflet instances, zero spot GL instances and that Back reveals the recovered preview. |
| `gl-crash-then-spot` | `spot-map.spec.ts`: use `open` for the search map with GL, inject and confirm search Leaflet. Switch to the list, take the same stub listing card and use `miniReady` and `fullscreenReady` for Leaflet. Observe the spot containers from before opening the listing to assert they never create a GL canvas. |
| `gl-crash-picker` | `owner-form.spec.ts`: launch `/owner/new?map=gl` with the existing new-draft route, wait for GL inside `[data-owner-picker]`, inject and check Leaflet, removal of GL and an enabled `[data-action="pick-done"]` once ready. The unit tests hold the loading interval for a deterministic disabled-state assertion. |
| Reverse journey | `spot-map.spec.ts`: fail an open GL spot, use the existing Back helper to reach the search list and open search map from the view toggle. Its first renderer is Leaflet, with zero search GL creates in that document. |

Extend `boot-failure.spec.ts` with a locally intercepted `TELEGRAM_SDK_URL` response held until the
stub is exercised. Navigate to `/ru` with neither a preinstalled fake nor a launch fragment. Wait for
the SDK request and invoke `window.Telegram.WebView.receiveEvent("viewport_changed", {})` before
releasing it. Assert the callback succeeds, `WebApp` is absent and the boot-failure screen stays hidden.
The app reaches `/ru/outside` with `data-session="outside"` and sends no session request (as in
`frontend/app/e2e/gates.spec.ts:86`). Under enforced
CSP check the stub's nonce via the `.nonce` of the inline script containing the WebView stub and assert no CSP violations using the
pattern in `frontend/app/e2e/csp.spec.ts:18`. Fulfil the held response with a local SDK fixture that
replaces WebView and supplies WebApp with synthetic launch data. Build the script body by invoking the
serialized `installFakeTelegram` with a JSON config from `resolveFakeTelegramConfig` and `syntheticInitData`
(`frontend/packages/testing/src/fakeTelegram.ts:209`, `frontend/packages/testing/src/fakeTelegram.ts:260`,
`frontend/packages/testing/src/initData.ts:39`). Use `access-control-allow-origin: *` as in the shared SDK guard
(`frontend/packages/testing/src/playwright.ts:84`). Then assert that the WebView changed and its callback
works, and the session becomes ready without a document reload. Extend the existing blocked-SDK case with the same callback and outside assertions. In the
`playwrightTelegram` case, exercise the preinstalled WebView's `prepared_message_failed` callback and assert
that it completes the fake's pending share.

## Acceptance checklist

- [x] The five r52 journeys and the reverse journey pass. The old GL renderer is removed and subsequent
      maps open on Leaflet until reload, including with a forced or saved GL choice.
- [x] Map-local and window error cases demonstrate L1–L4. No GL instance is created from a stale pending
      import. Every watcher and every late handle is disposed.
- [x] The worker, raster fallback, render retry, lasso and picker readiness regressions pass. The
      ordinary window report and one per-document GL report are both present.
- [x] Delayed SDK bootstrap passes with enforced nonce CSP. Outside stays outside with the stub alone,
      a late SDK can launch the session, and a preinstalled fake keeps its callback.
- [x] `make ci-frontend` and the targeted Playwright specs are green. WP-33 has the automated evidence
      and baseline rows 70–73 are closed when this package merges.
- [ ] After the regular Mini App deploy, launch inside Telegram Android. Check startup, viewport/theme
      callbacks and Back with a slow SDK, and confirm the update screen does not appear because of the
      early callback. On a device where GL fails, if available, check the live switch and reopen a map
      in the same document. Record the device, Telegram version and result in the WP-33 manual pass.

## Handoff

- The shared watcher classifies runtime map and window errors and detaches on failure or teardown. Pending GL
  imports consult the document flag. Search, listing spots and the picker use their existing Leaflet replacements.
  The ES5 stub is in the generated inline script.
- The picker keeps its existing confirmation guard and resets its label and pin to the original start during GL
  recovery. Leaflet also exposes `window.homiMap` under `?mapdebug`, so the search journey checks that the debug
  handle now identifies Leaflet and the GL renderer is gone. The browser journeys share a canvas observer.
- The unit freshness assertion compares both source scripts to their inline exports. The generator has no
  `--check` mode.
- Codex's sandbox checks (157 targeted tests; 4,654 app tests without two source scans) were replaced by the
  lead's local gates on the final code: `make ci-frontend` → exit 0 (app: 281 files, 4 669 tests passed);
  `scripts/dev/e2e-local.sh` with `app/e2e/map-leaflet.spec.ts`, `spot-map.spec.ts`, `owner-form.spec.ts` and
  `boot-failure.spec.ts` → 66 passed in both session modes. The first local run failed four cases on two test
  defects (a zero-size `.leaflet-map-pane` asserted visible; a toggle tap on collapsed chrome only expands it),
  fixed in round F1–F4 with the review's exact-listener assertion and the «Готово» click-through. Open: the pass
  inside Telegram on Android (the last checklist item).

### Found by the review, not fixed here

Both races are deferred because they predate WP-91 on the typed-failure path and occur in short windows.

- `frontend/app/features/map/gl/useMapInstance.ts:211`, `frontend/app/features/listing/spot/useSpotMap.ts:173`,
  and `frontend/app/features/owner/place/usePickerMap.ts:146` cancel pending imports in passive effect cleanup.
  An import that resolves after the commit detaches the container and before cleanup can construct a map on
  the detached container. The cleanup then removes it.
- `frontend/app/features/owner/place/PlacePicker.tsx:82` drops a location result that arrives while the Leaflet
  replacement is loading. «Готово» then confirms the start point.

Taken by WP-92.
