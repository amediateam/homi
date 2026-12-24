import "maplibre-gl/dist/maplibre-gl.css";

import { fromGlZoom, GL_MAX_ZOOM, toGlZoom } from "@/features/map/camera";
import { watchGlFailure } from "@/features/map/gl/glFailure";
import { loadMapLibre, type MapLibreModule } from "@/features/map/gl/library";
import { buildStyle } from "@/features/map/gl/style";
import { pixelRatioOf } from "@/features/map/gl/useMapInstance";
import { removePartialMap } from "@/features/map/mapRun";
import { osmTransformRequest } from "@/features/map/tiles";
import type { MapFailReason } from "@/features/map/types";

import { FLIGHT_MS, type PickEngine, type PickInput, type PickInstance, type UserPosition } from "./usePickerMap";

/** A tap eases the centre to the tapped point (SCR-051). */
const TAP_EASE_MS = 300;

function styleOf(input: PickInput, user: UserPosition | null) {
  return buildStyle({
    basemap: input.basemap,
    scheme: input.scheme,
    lite: input.lite,
    locale: input.locale,
    mask: null,
    me: user === null ? null : { lat: user.lat, lon: user.lon, accuracy: user.accuracy },
  });
}

/**
 * The picker on MapLibre GL (WP-81, SCR-051): the search map's style without the mask, no rotation, pitch, keyboard or
 * world copies, the pixel ratio of lite graphics; a tap eases the centre to the tapped point in 300 ms.
 */
function create(maplibre: MapLibreModule, element: HTMLElement, input: PickInput, onFail: (reason: MapFailReason) => void): PickInstance | null {
  let remove: (() => void) | undefined;
  try {
    const map = new maplibre.Map({
      container: element,
      style: styleOf(input, null),
      validateStyle: false,
      center: [input.start.lon, input.start.lat],
      zoom: toGlZoom(input.start.zoom),
      maxZoom: GL_MAX_ZOOM,
      dragRotate: false,
      pitchWithRotate: false,
      touchPitch: false,
      keyboard: false,
      renderWorldCopies: false,
      pixelRatio: pixelRatioOf(input.lite),
      attributionControl: false,
      transformRequest: osmTransformRequest,
    });
    remove = () => map.remove();
    map.touchZoomRotate.disableRotation();
    const center = () => {
      const point = map.getCenter();
      return { lat: point.lat, lon: point.lng };
    };
    const onMoveStart = () => input.onMoveStart();
    const onMoveEnd = () => input.onMoveEnd(center());
    const onDragStart = () => input.onUserMove();
    const onClick = (event: { lngLat: { lng: number; lat: number } }) => {
      input.onUserMove();
      map.easeTo({ center: [event.lngLat.lng, event.lngLat.lat], duration: TAP_EASE_MS });
    };
    map.on("movestart", onMoveStart);
    map.on("moveend", onMoveEnd);
    map.on("dragstart", onDragStart);
    map.on("click", onClick);
    const disposeFailure = watchGlFailure(map, {
      isGpuError: (error) => error instanceof maplibre.GPUInitializationError,
      onFail,
      onVectorError: input.onVectorError,
    });
    return {
      center,
      zoom: () => fromGlZoom(map.getZoom()),
      flyTo(point, zoom) {
        map.flyTo({ center: [point.lon, point.lat], zoom: Math.max(map.getZoom(), toGlZoom(zoom)), duration: FLIGHT_MS });
      },
      showUser(user) {
        map.setStyle(styleOf(input, user), { diff: true });
      },
      remove() {
        disposeFailure();
        map.off("movestart", onMoveStart);
        map.off("moveend", onMoveEnd);
        map.off("dragstart", onDragStart);
        map.off("click", onClick);
        map.remove();
      },
    };
  } catch (error) {
    removePartialMap(remove);
    onFail(error instanceof maplibre.GPUInitializationError ? "webgl" : "style");
    return null;
  }
}

export async function loadPickEngine(): Promise<PickEngine> {
  const maplibre = await loadMapLibre();
  return { create: (element, input, onFail) => create(maplibre, element, input, onFail) };
}
