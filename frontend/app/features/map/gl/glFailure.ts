import { BASEMAP_SOURCE } from "./style";
import type { GlMap } from "./useMapInstance";

type GlFailure = "webgl" | "chunk";
type MapError = { error?: unknown; sourceId?: unknown };

const WORKER_FAILED = "Worker failed to load";

function messageOf(error: unknown): unknown {
  return (error as { message?: unknown } | null | undefined)?.message;
}

export function isGlFailureMessage(message: unknown): boolean {
  return typeof message === "string" && /webgl|shader|could not compile/i.test(message);
}

export function classifyGlMapError(event: MapError, isGpuError: (error: unknown) => boolean): GlFailure | "basemap" | null {
  if (isGpuError(event.error)) {
    return "webgl";
  }
  const message = messageOf(event.error);
  if (typeof message === "string" && message.startsWith(WORKER_FAILED)) {
    return "chunk";
  }
  if (event.sourceId === BASEMAP_SOURCE) {
    return "basemap";
  }
  return isGlFailureMessage(message) ? "webgl" : null;
}

/** Each live map can respond to the same window error, even after another map switches the document to Leaflet. */
export function watchGlFailure(
  map: Pick<GlMap, "on" | "off">,
  options: {
    isGpuError(error: unknown): boolean;
    onFail(reason: GlFailure): void;
    onVectorError(): void;
  },
): () => void {
  let active = true;

  function dispose(): void {
    if (active) {
      active = false;
      map.off("error", onMapError);
      window.removeEventListener("error", onWindowError);
    }
  }

  function fail(reason: GlFailure): void {
    dispose();
    options.onFail(reason);
  }

  function onMapError(event: MapError): void {
    if (!active) {
      return;
    }
    const kind = classifyGlMapError(event, options.isGpuError);
    if (kind === "basemap") {
      options.onVectorError();
    } else if (kind !== null) {
      fail(kind);
    }
  }

  function onWindowError(event: ErrorEvent): void {
    if (active && isGlFailureMessage(messageOf(event.error) ?? event.message)) {
      fail("webgl");
    }
  }

  map.on("error", onMapError);
  window.addEventListener("error", onWindowError);
  return dispose;
}
