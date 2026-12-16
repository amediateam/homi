"use client";

import type { Locale } from "@homi/config";
import { type RefObject, useCallback, useEffectEvent, useLayoutEffect, useRef, useState } from "react";

import { currentEngine, type Engine, hasGlFailed, markGlFailed } from "@/features/map/engine";
import { createMapRun } from "@/features/map/mapRun";
import type { Basemap } from "@/features/map/tiles";
import type { MapFailReason, MapScheme } from "@/features/map/types";
import { useBasemap } from "@/features/map/useBasemap";

export type GeoPoint = { lat: number; lon: number };
export type UserPosition = GeoPoint & { accuracy: number | null };
type LocateTarget = { user: UserPosition; zoom: number };

/** Where the picker opens: a saved point at zoom 17, else a city's centre at its zoom + 1 (app zoom scale). */
export type PickStart = GeoPoint & { zoom: number };

export type PickInput = {
  start: PickStart;
  basemap: Basemap;
  scheme: MapScheme;
  locale: Locale;
  lite: boolean;
  onVectorError(): void;
  /** The map started moving (the pin lifts). */
  onMoveStart(): void;
  /** The map stopped at `center`. */
  onMoveEnd(center: GeoPoint): void;
};

export type PickInstance = {
  center(): GeoPoint;
  /** Flies to `point` at `zoom` at least (never zooming out). */
  flyTo(point: GeoPoint, zoom: number): void;
  showUser(user: UserPosition | null): void;
  remove(): void;
};

export type PickEngine = {
  create(element: HTMLElement, input: PickInput, onFail: (reason: MapFailReason) => void): PickInstance | null;
};

export type PickerStatus = "loading" | "ready" | "failed";

function loadEngine(engine: Engine): Promise<PickEngine> {
  return engine === "gl" ? import("./pickGL").then((module) => module.loadPickEngine()) : import("./pickLeaflet").then((module) => module.loadPickEngine());
}

/**
 * The picker's map (WP-81, SCR-051): the one owner of its container on the session's engine — the pattern of
 * `useSpotMap` — a GL failure marks the session and the same run goes on with Leaflet; both failing is `failed`.
 * `moving` while the map moves; `center` after each stop.
 */
export function usePickerMap(
  containerRef: RefObject<HTMLElement | null>,
  start: PickStart,
  options: { tiles: string | null | undefined; scheme: MapScheme; locale: Locale; lite: boolean },
) {
  const { tiles, scheme, locale, lite } = options;
  const [status, setStatus] = useState<PickerStatus>("loading");
  const [moving, setMoving] = useState(false);
  const [center, setCenter] = useState<GeoPoint>({ lat: start.lat, lon: start.lon });
  const { basemap, failVector } = useBasemap(tiles);
  const instanceRef = useRef<PickInstance | null>(null);
  const pendingLocation = useRef<LocateTarget | null>(null);
  const located = useRef(false);
  const vectorFailed = useEffectEvent(() => failVector());
  const { lat, lon, zoom } = start;

  const applyPendingLocation = useCallback(() => {
    const instance = instanceRef.current;
    const location = pendingLocation.current;
    if (instance === null || location === null) {
      return;
    }
    instance.showUser(location.user);
    // Applying a style can synchronously fail GL. In that case Leaflet takes the pending location.
    if (instanceRef.current !== instance) {
      return;
    }
    instance.flyTo(location.user, location.zoom);
    if (instanceRef.current === instance) {
      pendingLocation.current = null;
      located.current = true;
    }
  }, []);

  useLayoutEffect(() => {
    const found = containerRef.current;
    if (found === null) {
      return undefined;
    }
    const element: HTMLElement = found;
    const { isCurrent, end } = createMapRun(containerRef, element);
    let vectorReported = false;
    const input = {
      start: { lat, lon, zoom },
      basemap,
      scheme,
      locale,
      lite,
      onMoveStart() {
        if (isCurrent()) {
          setMoving(true);
        }
      },
      onMoveEnd(point) {
        if (isCurrent()) {
          setMoving(false);
          setCenter(point);
        }
      },
    } satisfies Omit<PickInput, "onVectorError">;
    const drop = () => {
      const instance = instanceRef.current;
      instanceRef.current = null;
      located.current = false;
      instance?.remove();
    };
    const fallBack = (engine: Engine, reason: MapFailReason) => {
      if (!isCurrent()) {
        return;
      }
      if (engine === "gl") {
        input.onMoveEnd({ lat, lon });
        markGlFailed(reason);
        begin("leaflet");
      } else {
        setStatus("failed");
      }
    };
    function begin(engine: Engine): void {
      if (!isCurrent()) {
        return;
      }
      loadEngine(engine).then(
        (loaded) => {
          if (!isCurrent()) {
            return;
          }
          if (engine === "gl" && hasGlFailed()) {
            begin("leaflet");
            return;
          }
          let failed = false;
          const onFail = (reason: MapFailReason) => {
            if (!isCurrent() || failed) {
              return;
            }
            failed = true;
            drop();
            setStatus("loading");
            fallBack(engine, reason);
          };
          const created = loaded.create(
            element,
            {
              ...input,
              onVectorError() {
                if (isCurrent() && !failed && !vectorReported) {
                  vectorReported = true;
                  vectorFailed();
                }
              },
            },
            onFail,
          );
          if (created === null || failed || !isCurrent()) {
            created?.remove();
            return;
          }
          instanceRef.current = created;
          applyPendingLocation();
          if (instanceRef.current === created) {
            setStatus("ready");
          }
        },
        () => fallBack(engine, "chunk"),
      );
    }
    begin(currentEngine());
    return () => {
      end();
      drop();
      setStatus("loading");
    };
  }, [containerRef, lat, lon, zoom, basemap, scheme, locale, lite, applyPendingLocation]);

  const setLocation = useCallback((location: LocateTarget | null) => {
    pendingLocation.current = location;
    applyPendingLocation();
  }, [applyPendingLocation]);
  const read = useCallback(() => {
    const instance = instanceRef.current;
    return instance === null ? null : { point: instance.center(), located: located.current };
  }, []);

  return { status, basemap, moving, center, setLocation, read };
}
