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

/** A flight to a found position that has not arrived: `starting` inside the `flyTo` call, `late` past its limit. */
type Flight = { target: LocateTarget; starting: boolean; late: boolean };

/** What a rebuild of the map for its look alone (theme, basemap, lite graphics) carries over to the new map. */
type Kept = { start: PickStart; view: PickStart; user: UserPosition | null; located: boolean; flight: LocateTarget | null };

/** How long a flight to a found position lasts, on either engine. */
export const FLIGHT_MS = 800;
/**
 * A flight holds «Готово» at most this long. Leaflet ends a flight without a word when a finger touches the map, and a
 * page in the background draws no frames.
 */
export const FLIGHT_LIMIT_MS = FLIGHT_MS + 700;
/** A map that stopped this close to the target, in degrees (about 3 m), has arrived: the engines round the centre. */
const ARRIVED_DEG = 3e-5;

function samePoint(a: GeoPoint, b: GeoPoint, tolerance = 0): boolean {
  return Math.abs(a.lat - b.lat) <= tolerance && Math.abs(a.lon - b.lon) <= tolerance;
}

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
  /** The user takes the map over: a drag starts, or a tap moves the centre. */
  onUserMove(): void;
};

export type PickInstance = {
  center(): GeoPoint;
  /** The zoom on the app scale. */
  zoom(): number;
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
 *
 * `flying` while the map flies to a found position: the centre is an intermediate point then, so «Готово» waits. The
 * point counts as `located` once the map stops at the position; the user's drag or tap ends the flight without it, as
 * a failure of the engine does, and `FLIGHT_LIMIT_MS` ends the wait whatever the engine reports.
 *
 * A rebuild for the look alone (theme, basemap, lite graphics) keeps the camera, the dot, `located` and an unfinished
 * flight. A new start, or the picker hidden and shown again, opens at the start.
 */
export function usePickerMap(
  containerRef: RefObject<HTMLElement | null>,
  start: PickStart,
  options: { tiles: string | null | undefined; scheme: MapScheme; locale: Locale; lite: boolean },
) {
  const { tiles, scheme, locale, lite } = options;
  const [status, setStatus] = useState<PickerStatus>("loading");
  const [moving, setMoving] = useState(false);
  const [flying, setFlying] = useState(false);
  const [center, setCenter] = useState<GeoPoint>({ lat: start.lat, lon: start.lon });
  const { basemap, failVector } = useBasemap(tiles);
  const instanceRef = useRef<PickInstance | null>(null);
  const pendingLocation = useRef<LocateTarget | null>(null);
  const located = useRef(false);
  /** The position whose dot is on the map. */
  const shownUser = useRef<UserPosition | null>(null);
  const flight = useRef<Flight | null>(null);
  const flightTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const kept = useRef<Kept | null>(null);
  const vectorFailed = useEffectEvent(() => failVector());
  const { lat, lon, zoom } = start;

  const endFlight = useCallback((arrived: boolean) => {
    clearTimeout(flightTimer.current);
    flight.current = null;
    if (arrived) {
      located.current = true;
    }
    setFlying(false);
  }, []);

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
    shownUser.current = location.user;
    // Known before the call: under reduced motion the map arrives inside it.
    clearTimeout(flightTimer.current);
    const started: Flight = { target: location, starting: true, late: false };
    flight.current = started;
    located.current = false;
    setFlying(true);
    flightTimer.current = setTimeout(() => {
      started.late = true;
      const point = instance.center();
      setFlying(false);
      setMoving(false);
      setCenter((center) => (samePoint(center, point) ? center : point));
    }, FLIGHT_LIMIT_MS);
    instance.flyTo(location.user, location.zoom);
    started.starting = false;
    if (instanceRef.current === instance) {
      pendingLocation.current = null;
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
    const origin: PickStart = { lat, lon, zoom };
    if (kept.current !== null && (kept.current.start.zoom !== zoom || !samePoint(kept.current.start, origin))) {
      kept.current = null;
    }
    const view = kept.current?.view ?? origin;
    const input = {
      start: view,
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
          const current = flight.current;
          if (current !== null) {
            const arrived = samePoint(point, current.target.user, ARRIVED_DEG);
            // Inside the `flyTo` call the engine first ends the movement the flight replaces.
            if (arrived || !current.starting) {
              endFlight(arrived);
            }
          }
          setMoving(false);
          setCenter(point);
        }
      },
      onUserMove() {
        if (isCurrent() && flight.current !== null) {
          endFlight(false);
        }
      },
    } satisfies Omit<PickInput, "onVectorError">;
    const drop = () => {
      const instance = instanceRef.current;
      instanceRef.current = null;
      located.current = false;
      shownUser.current = null;
      endFlight(false);
      instance?.remove();
    };
    /** Puts back what a rebuild for the look kept; a failure of the engine meanwhile leaves it for the next one. */
    const restore = (instance: PickInstance) => {
      const before = kept.current;
      if (before === null) {
        return;
      }
      if (before.user !== null) {
        instance.showUser(before.user);
        if (instanceRef.current !== instance) {
          return;
        }
      }
      kept.current = null;
      shownUser.current = before.user;
      located.current = before.located;
      pendingLocation.current ??= before.flight;
    };
    const fallBack = (engine: Engine, reason: MapFailReason) => {
      if (!isCurrent()) {
        return;
      }
      if (engine === "gl") {
        input.onMoveEnd({ lat: view.lat, lon: view.lon });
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
          // The label reads the place the map opened at.
          setCenter((center) => (samePoint(center, view) ? center : { lat: view.lat, lon: view.lon }));
          restore(created);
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
      const instance = instanceRef.current;
      if (instance !== null) {
        const point = instance.center();
        const unfinished = flight.current;
        kept.current = {
          start: origin,
          view: { lat: point.lat, lon: point.lon, zoom: instance.zoom() },
          user: shownUser.current,
          located: located.current,
          flight: unfinished === null || unfinished.late ? null : unfinished.target,
        };
        setCenter((center) => (samePoint(center, point) ? center : point));
      }
      setMoving(false);
      drop();
      setStatus("loading");
    };
  }, [containerRef, lat, lon, zoom, basemap, scheme, locale, lite, applyPendingLocation, endFlight]);

  // After the map's effect, so its cleanup runs last: a picker that is hidden or closed keeps nothing; only a rebuild,
  // which cleans up the map's effect alone, does.
  useLayoutEffect(
    () => () => {
      kept.current = null;
    },
    [],
  );

  const setLocation = useCallback((location: LocateTarget | null) => {
    pendingLocation.current = location;
    applyPendingLocation();
  }, [applyPendingLocation]);
  const read = useCallback(() => {
    const instance = instanceRef.current;
    return instance === null ? null : { point: instance.center(), located: located.current };
  }, []);

  return { status, basemap, moving, flying, center, setLocation, read };
}
