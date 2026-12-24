# WP-92 — Map lifecycle races

| Field | Value |
| ----- | ----- |
| Stage | B (the Mini App) |
| Status | WAITING (#248 merged; the regular Mini App deploy) |
| Depends on | [WP-91](WP-91-catch-up-gl-failure.md), [WP-28](WP-28-map-leaflet-lasso.md), [WP-81](WP-81-owner-form.md) |
| Size | About 350–450 changed lines with tests, S |
| Behaviour reference | WP-91 Handoff; SCR-011 (search), SCR-018 and SCR-021 (listing spots), SCR-051 (owner picker) |
| Needs from the production track | The regular Mini App deploy only. |

## Goal

Map initialization and fallback run only while their container is attached and their effect still owns it.
The owner picker applies a location received during renderer replacement before it enables confirmation.

## Scope

- Guard asynchronous GL and Leaflet construction in search, the listing preview and fullscreen spot maps, and the owner picker.
- Preserve the picker's latest eligible location while it is waiting for a renderer.
- WP-91 owns failure classification, session recovery, diagnostics and the early Telegram callback. WP-28 and WP-81 own the map interactions and picker flow.

## Decisions that bind this package

- DEC-44 and `25` §3.8 supply the existing map engines. Use the same renderers and camera behaviour.
- `25` §9 supplies the frontend test gates. WP-91's automated browser journeys cover normal recovery.

### Decided by the lead

- **N1.** After each async load and before constructing GL or Leaflet, for first start and fallback, verify that the run is current and `container.isConnected`. A stale run creates nothing and starts no fallback. Use layout-effect cleanup to end the run in the commit, including when React Activity hides a route whose DOM stays connected.
- **N2.** A stale WP-91 watcher callback or constructor failure starts no fallback and sends no map diagnostic. `markGlFailed` still records real failures of live maps.
- **N3.** Keep the latest position received while the picker has no attached map. Apply its dot and flight once when the renderer attaches, then record `located` and enable «Готово» per L7. A newer result supersedes the pending one. Outside-Uzbekistan results follow the existing warning path.
- **N4.** Preserve the normal map experience, report behaviour and WP-91 rules L1–L8.

#### Independent review fix round

- **R1.** `located` belongs to the attached picker renderer. Dropping it clears the flag. A replacement enables «Готово» with `located=false` until it applies a position.
- **R2.** Remember the last Locate result object handed to the picker map across Activity reconnects. Queue each new result once, including an outside result that clears a pending flight.
- **R3.** A search Leaflet tile failure checks both the layer's lifetime and the map's construction run before reporting or switching to raster. Search GL already checks its run. Spot and picker also retire the old renderer's vector callback when they fall back within one run.
- **R4.** Keep the picker container mounted beneath the failure alert so a theme change can retry a terminal Leaflet failure.
- **R5.** Remove the pinch handler's `touchmove`, `touchend` and `touchcancel` document listeners during Leaflet teardown.
- **R6.** Spy on the real `L.map` factory in the detached-load test and require zero calls.

#### Second review fix round

- **S1.** If map setup throws after the factory returns an instance, attempt to remove that instance before reporting
  the failure. A teardown error must leave the original failure handler reachable. Apply this to Leaflet and GL in
  the picker, the listing spot and search. Initialize the search Leaflet camera after obtaining the instance so a
  failed first `setView` can release its host.
- **S2.** In the failed picker, hide the pin and its centre dot. Keep the host mounted and isolated in its own stacking
  context below the opaque `bg-bg` alert. Preserve the alert's text and `role="alert"`.

## Design

Each map-owning layout effect captures its element and creates a run guard. The guard checks the effect's active flag, ref identity and DOM connectivity. Cleanup retires the run before disposing its handle. Imports still load asynchronously. Their resolve and reject paths consult the guard before construction or failure handling. The same guard covers search Leaflet, whether it is selected initially or mounted as a GL replacement.

The picker hook holds one pending location and applies it through the attached instance's `showUser` and `flyTo`. After both calls, it clears the pending value and records `located`. This happens before the hook publishes `ready` for a newly attached renderer. A newer outside result clears any queued flight, warns, and preserves the attached renderer's `located` value. Confirmation reads the live centre and the applied-location flag together.

## Files

| File | Change |
| ---- | ------ |
| `frontend/app/features/map/mapRun.ts` | Shared guard for an effect and its container. |
| `frontend/app/features/map/gl/useMapInstance.ts`, `frontend/app/features/map/leaflet/useLeafletMap.ts` | Guard search map initialization and failure handling. |
| `frontend/app/features/listing/spot/useSpotMap.ts` | Guard preview and fullscreen initialization and fallback. |
| `frontend/app/features/owner/place/usePickerMap.ts`, `frontend/app/features/owner/place/PlacePicker.tsx` | Guard picker initialization and fallback, and apply queued locations before readiness. |
| `frontend/app/tests/map/{MapViewGL,leafletView}.test.tsx`, `frontend/app/tests/listing/useSpotMap.test.ts`, `frontend/app/tests/owner/{usePickerMap,PlacePicker}.test.tsx` | Exercise detached loads, stale failures, and picker location during the renderer swap. |

## Steps

1. Reproduce the detached-container window with controlled renderer loads and invoke live GL callbacks while their container is detached.
2. Apply the shared guard to every search, spot and picker construction path.
3. Queue picker locations and verify confirmation after a replacement renderer attaches.
4. Run the targeted Vitest suites and frontend gates.

## Behaviour to reproduce

- SCR-011, SCR-018, SCR-021 and SCR-051 continue to construct a single renderer on an ordinary load and to recover from a live GL failure per WP-91.
- A container detached during a pending load receives no renderer. A stale GL error does not invoke fallback or change the document's engine selection.
- SCR-051 keeps the start view during the swap. If a valid location arrived while waiting, the replacement draws the dot and starts the flight before it enables «Готово».

## Tests

- Vitest holds renderer loads open, detaches the container while the owning component remains mounted, then resolves the import. Cover search GL and Leaflet, initial spot and picker loads for both engines, and the spot and picker Leaflet replacements.
- Trigger the GL watcher or engine callback after detachment and check that it neither starts fallback nor reports a GL failure. Exercise the existing successful loads and live fallback journeys in the same test files.
- Fire a previous spot map's failure callback during a theme commit while the container is still connected. The new theme still opens on GL.
- In `PlacePicker`, hold Leaflet after GL fails, deliver a location, and verify that confirmation stays disabled. Verify one dot and flight and confirmation with `located` after attachment. Deliver a second position during the wait and verify only the latest is applied.
- Existing Playwright assertions still apply. The picker browser journey confirms at the start point when no location arrived during the swap.

## Acceptance checklist

- [x] Detached or retired runs create no map. A stale failure starts no replacement and sends no map diagnostic.
- [x] Normal initialization and WP-91 live recovery still pass for every map.
- [x] The picker applies the latest pending position once before confirmation becomes available.
- [x] Frontend checks pass.

## Handoff

- R1–R6 are implemented. Before the fixes, the new regressions reproduced the stale `located=true`, the replayed flight, the stuck picker after a theme change, the stray `map_tiles_failed` reports and the lingering pinch listeners.
- Removing search GL's existing vector run guard caused a tile failure report after detachment. Removing the pre-constructor Leaflet guard produced one real `L.map` call even though later cleanup removed the map. Both guards were restored.
- The targeted Vitest run passed 174 tests across 10 files. The mutation run failed all 10 affected cases as expected. ESLint on the changed TypeScript files and `tsc --noEmit --incremental false` both exited 0 after restoration.
- `make ci-frontend` was not run because it invokes `pnpm` (KI-81). The local API-backed Playwright journeys were not run in the sandbox. Both gates remain with the lead.
- S1–S2 passed 190 targeted Vitest tests across 10 files. ESLint on the changed TypeScript files and
  `tsc --noEmit --incremental false` exited 0. The picker tests caught skipped teardown, an escaping removal error,
  a missing opaque background and a pin rendered on failure.
- Lead gates on the final code (#248): `make ci-frontend` → exit 0 (app: 281 files, 4 697 tests);
  `HOMI_E2E_API_PORT=8091 scripts/dev/e2e-local.sh app/e2e/map.spec.ts app/e2e/map-leaflet.spec.ts
  app/e2e/map-lasso.spec.ts app/e2e/spot-map.spec.ts app/e2e/owner-form.spec.ts` → 83 passed. A third Codex review
  found no defect in S1–S2. The Codex mutation counts above are reported, not re-run by the lead.

### Found by the review, not fixed here

Both issues predate WP-92. Both are fixed on the branch `fix/app-focus-and-state` (2026-12-24, `usePickerMap.ts`,
`pickGL.ts`, `pickLeaflet.ts`, `PlacePicker.tsx`); the code was written without a test run, and the cases listed below
are still owed.

- **The Locate flight.** «Готово» could save an intermediate point with `located=true` during the 800 ms flight.
  Decision: `located` becomes true when the map stops at the found position, and «Готово» is disabled while the flight
  runs (`flying`), on both engines. A drag or a tap on the map ends the flight and leaves `located` false, and so does a
  stop anywhere else. The button cannot stay disabled: a flight that arrives inside the `flyTo` call (reduced motion) is
  recognised, an engine failure drops the flight, and `FLIGHT_LIMIT_MS` (1.5 s) ends the wait when the engine reports
  nothing, as Leaflet does after a touch that cancels its flight without a drag.
- **The rebuild for the look.** A theme, basemap or lite-graphics change rebuilt the picker at its original start and
  cleared the dot and `located` under the old address label. The camera, the dot, `located` and an unfinished flight are
  now carried over to the new map, on Leaflet too when GL fails during that rebuild. A new start, and the picker hidden
  and shown again, still open at the start. A live GL failure without a look change still opens Leaflet at the view the
  GL map was created with.

Tests owed: the button disabled during a flight and enabled at its end; a move end away from the target, a drag and a
tap during the flight (`located` false); a flight that never ends (the limit); a rebuild on a scheme change and on
`onVectorError` with the camera, the dot and `located` kept, also in the middle of a flight and with a failing GL.
