import type { Map as LMap } from "leaflet";
import { afterEach, beforeAll, describe, expect, it, vi } from "vitest";

import { type LeafletLibrary, loadLeaflet, removeLeafletMap } from "@/features/map/leaflet/library";

type Internals = { _animatingZoom: boolean; _onZoomTransitionEnd(): void; touchZoom: { _zooming: boolean; _animRequest?: number } };

let library: LeafletLibrary;
let container: HTMLElement;

beforeAll(async () => {
  library = await loadLeaflet();
});

function mount(): LMap {
  container = document.createElement("div");
  document.body.append(container);
  return library.L.map(container, { center: [41.31, 69.28], zoom: 12, zoomControl: false, attributionControl: false, touchZoom: true });
}

describe("loadLeaflet", () => {
  it("loads markercluster against the app's Leaflet instance", () => {
    expect(library.MarkerClusterGroup.prototype).toBeInstanceOf(library.L.FeatureGroup);
  });
});

describe("removeLeafletMap (WP-28)", () => {
  afterEach(() => {
    container.remove();
    vi.useRealTimers();
  });

  it("a zoom animation's end timer after the removal does nothing (Leaflet 1.9.4 would read the deleted pane)", () => {
    const map = mount();
    const internals = map as unknown as Internals;
    internals._animatingZoom = true;

    removeLeafletMap(map, library.L);

    expect(() => internals._onZoomTransitionEnd()).not.toThrow();
  });

  it("a pinch under way stops: its next move does nothing on the removed map", () => {
    const map = mount();
    const internals = map as unknown as Internals;
    internals.touchZoom._zooming = true;

    removeLeafletMap(map, library.L);

    expect(internals.touchZoom._zooming).toBe(false);
  });

  it("removes a pinch's document listeners when leaving before the gesture ends", () => {
    const map = mount();
    const add = vi.spyOn(document, "addEventListener");
    const remove = vi.spyOn(document, "removeEventListener");
    const touches = [{ clientX: 100, clientY: 150 }, { clientX: 200, clientY: 150 }];
    container.dispatchEvent(new TouchEvent("touchstart", { touches: touches as Touch[], bubbles: true, cancelable: true }));
    const types = ["touchmove", "touchend", "touchcancel"];
    const listeners = add.mock.calls.filter(([type]) => types.includes(type));
    expect(listeners.map(([type]) => type)).toEqual(types);

    removeLeafletMap(map, library.L);

    for (const [type, listener] of listeners) {
      expect(remove).toHaveBeenCalledWith(type, listener, false);
    }
  });

  it("a wheel zoom still waiting for its debounce does nothing after the removal (WP-28 review, round 2)", () => {
    vi.useFakeTimers();
    const map = mount();
    container.dispatchEvent(new WheelEvent("wheel", { deltaY: -120, clientX: 200, clientY: 300, bubbles: true, cancelable: true }));

    removeLeafletMap(map, library.L);

    expect(() => vi.advanceTimersByTime(400)).not.toThrow();
  });

  it("removes the map and its listeners, so the container takes a new map", () => {
    const map = mount();
    map.on("click", () => undefined);

    removeLeafletMap(map, library.L);

    expect(map.listens("click")).toBe(false);
    expect(() => library.L.map(container, { center: [41.31, 69.28], zoom: 12 }).remove()).not.toThrow();
  });
});
