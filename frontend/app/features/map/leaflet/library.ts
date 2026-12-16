import type * as Leaflet from "leaflet";
import type { Map as LMap } from "leaflet";
import type { MarkerClusterGroup } from "leaflet.markercluster";
import type * as ProtomapsLeaflet from "protomaps-leaflet";

export type LeafletModule = typeof Leaflet;

export type ProtomapsModule = typeof ProtomapsLeaflet;

export type LeafletLibrary = { L: LeafletModule; MarkerClusterGroup: typeof MarkerClusterGroup; protomaps: ProtomapsModule };

let loading: Promise<LeafletLibrary> | null = null;

/**
 * Load Leaflet 1.9 first so it sets `window.L` for protomaps-leaflet's tile layer. Markercluster 2.0 exports
 * `MarkerClusterGroup` as an ES module and imports the same bare `leaflet` entry as the app. The imports are shared
 * for the session. A failed load clears the promise for the next attempt.
 */
export function loadLeaflet(): Promise<LeafletLibrary> {
  loading ??= import("leaflet")
    .then(async (leaflet) => {
      const L = (leaflet as { default?: LeafletModule }).default ?? leaflet;
      const { MarkerClusterGroup } = await import("leaflet.markercluster");
      const protomaps = await import("protomaps-leaflet");
      return { L, MarkerClusterGroup, protomaps };
    })
    .catch((error: unknown) => {
      loading = null;
      throw error;
    });
  return loading;
}

type ZoomInternals = {
  _animatingZoom?: boolean;
  touchZoom?: { _animRequest?: number; _zooming?: boolean; _onTouchMove(event: TouchEvent): void; _onTouchEnd(): void };
  scrollWheelZoom?: { _timer?: ReturnType<typeof setTimeout> };
};

/**
 * Removes a map with its listeners. Leaflet 1.9.4's `remove()` leaves three callbacks of a zoom in flight: the 250 ms
 * timer that ends a zoom animation (`_onZoomTransitionEnd`), a pinch's animation frame (`touchZoom._animRequest`) and
 * the wheel's debounce timer (`scrollWheelZoom._timer`, kept pending by a trackpad's momentum); on a removed map each
 * reads the deleted map pane and throws. They are cleared first, so none runs or each returns at once (private fields
 * of the pinned version, re-checked on an upgrade, KI-61). Release the pinch's document listeners directly, since
 * Leaflet's touch-end handler can start another zoom.
 */
export function removeLeafletMap(map: LMap, { DomEvent }: LeafletModule): void {
  const internals = map as unknown as ZoomInternals;
  internals._animatingZoom = false;
  const pinch = internals.touchZoom;
  if (pinch !== undefined) {
    if (pinch._animRequest !== undefined) {
      cancelAnimationFrame(pinch._animRequest);
    }
    pinch._zooming = false;
    // Leaflet registers these on document even though its type declarations only accept HTMLElement.
    const documentEvents = DomEvent as { off(target: EventTarget, types: string, listener: (event: TouchEvent) => void, context: object): void };
    documentEvents.off(document, "touchmove", pinch._onTouchMove, pinch);
    documentEvents.off(document, "touchend touchcancel", pinch._onTouchEnd, pinch);
  }
  clearTimeout(internals.scrollWheelZoom?._timer);
  map.off();
  map.remove();
}
