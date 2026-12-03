import { act, cleanup, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { MapViewBoundary } from "@/features/map/MapViewBoundary";
import { clearRecentErrors, recentErrors } from "@/lib/errors/report";
import { claimStaleReload, isChunkLoadError, reloadOnStaleChunk, resetStaleReload, STALE_RELOAD_GAP_MS, STALE_RELOAD_KEY } from "@/lib/errors/staleChunk";

const NOW = Date.parse("2026-12-04T09:00:00Z");

/** The error of Turbopack's browser runtime in Next 16.5 (`turbopack-*.js` of the build): a named `Error`. */
function turbopackChunkError(): Error {
  const error = new Error("Failed to load chunk /_next/static/chunks/0abc.js from module 12345: Error: 404", { cause: new Error("404") });
  error.name = "ChunkLoadError";
  return error;
}

function memoryStorage(): Pick<Storage, "getItem" | "setItem"> & { data: Map<string, string> } {
  const data = new Map<string, string>();
  return { data, getItem: (key) => data.get(key) ?? null, setItem: (key, value) => void data.set(key, value) };
}

beforeEach(() => {
  sessionStorage.clear();
  clearRecentErrors();
  resetStaleReload();
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("isChunkLoadError (WP-90, row 62)", () => {
  it("knows Turbopack's chunk failure by its name or its message", () => {
    expect(isChunkLoadError(turbopackChunkError())).toBe(true);
    expect(isChunkLoadError(Object.assign(new Error("x"), { name: "ChunkLoadError" }))).toBe(true);
    expect(isChunkLoadError(new Error("Failed to load chunk /_next/static/chunks/a.css from module 7"))).toBe(true);
    expect(isChunkLoadError({ name: "ChunkLoadError" })).toBe(true);
  });

  it("knows nothing else", () => {
    expect(isChunkLoadError(new Error("boom"))).toBe(false);
    expect(isChunkLoadError(new Error("We failed to load chunk 3"))).toBe(false);
    expect(isChunkLoadError(new TypeError("Failed to fetch"))).toBe(false);
    expect(isChunkLoadError("Failed to load chunk x")).toBe(false);
    expect(isChunkLoadError(null)).toBe(false);
    expect(isChunkLoadError(undefined)).toBe(false);
  });
});

describe("claimStaleReload", () => {
  it("allows the first reload and writes its time before answering", () => {
    const storage = memoryStorage();
    expect(claimStaleReload(NOW, storage)).toBe(true);
    expect(storage.data.get(STALE_RELOAD_KEY)).toBe(String(NOW));
  });

  it("refuses within a minute of the last one, allows from the minute on", () => {
    const storage = memoryStorage();
    claimStaleReload(NOW, storage);
    expect(STALE_RELOAD_GAP_MS).toBe(60_000);
    expect(claimStaleReload(NOW + 1, storage)).toBe(false);
    expect(claimStaleReload(NOW + 59_999, storage)).toBe(false);
    expect(storage.data.get(STALE_RELOAD_KEY)).toBe(String(NOW));
    expect(claimStaleReload(NOW + 60_000, storage)).toBe(true);
    expect(storage.data.get(STALE_RELOAD_KEY)).toBe(String(NOW + 60_000));
  });

  it("allows after a record it cannot read as a time, or one in the future", () => {
    const storage = memoryStorage();
    storage.data.set(STALE_RELOAD_KEY, "garbage");
    expect(claimStaleReload(NOW, storage)).toBe(true);
    storage.data.set(STALE_RELOAD_KEY, String(NOW + 3_600_000));
    expect(claimStaleReload(NOW, storage)).toBe(true);
  });

  it("refuses without storage, or when reading or writing throws: the page must never loop", () => {
    expect(claimStaleReload(NOW, null)).toBe(false);
    expect(claimStaleReload(NOW, undefined)).toBe(false);
    const throwing = (on: "getItem" | "setItem") => ({
      ...memoryStorage(),
      [on]: () => {
        throw new DOMException("denied", "SecurityError");
      },
    });
    expect(claimStaleReload(NOW, throwing("getItem"))).toBe(false);
    expect(claimStaleReload(NOW, throwing("setItem"))).toBe(false);
  });
});

describe("reloadOnStaleChunk", () => {
  it("reloads once for a chunk failure; a later one before the unload answers true without a second reload", () => {
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    const reload = vi.fn();

    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(true);
    expect(sessionStorage.getItem(STALE_RELOAD_KEY)).toBe(String(NOW));
    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(true);
    expect(reloadOnStaleChunk(new Error("boom"), reload)).toBe(false);
    expect(reload).toHaveBeenCalledOnce();
  });

  it("after the reload (a new page), a failure within the minute answers false and is left to the caller", () => {
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    const reload = vi.fn();
    reloadOnStaleChunk(turbopackChunkError(), reload);
    resetStaleReload();

    vi.setSystemTime(NOW + 30_000);
    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(false);
    vi.setSystemTime(NOW + 60_000);
    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(2);
  });

  it("offline it never reloads: the failure is the network's (review of WP-90)", () => {
    vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
    const reload = vi.fn();
    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(false);
    expect(reload).not.toHaveBeenCalled();
    expect(sessionStorage.getItem(STALE_RELOAD_KEY)).toBeNull();
  });

  it("leaves any other error alone and touches no storage", () => {
    const reload = vi.fn();
    expect(reloadOnStaleChunk(new Error("boom"), reload)).toBe(false);
    expect(reload).not.toHaveBeenCalled();
    expect(sessionStorage.getItem(STALE_RELOAD_KEY)).toBeNull();
  });

  it("reloads the document by default", () => {
    const reload = vi.fn();
    vi.stubGlobal("location", { reload });
    expect(reloadOnStaleChunk(turbopackChunkError())).toBe(true);
    expect(reload).toHaveBeenCalledOnce();
  });

  it("refuses when sessionStorage cannot be reached", () => {
    vi.spyOn(window, "sessionStorage", "get").mockImplementation(() => {
      throw new DOMException("denied", "SecurityError");
    });
    const reload = vi.fn();
    expect(reloadOnStaleChunk(turbopackChunkError(), reload)).toBe(false);
    expect(reload).not.toHaveBeenCalled();
  });
});

describe("the map's render-error boundary (WP-37) with a chunk failure", () => {
  function Throw({ error }: { error: Error }): never {
    throw error;
  }

  it("reloads instead of reporting; another render error is reported as built", () => {
    const reload = vi.fn();
    vi.stubGlobal("location", { reload });
    vi.spyOn(console, "error").mockImplementation(() => undefined);
    const onError = vi.fn();

    act(() => {
      render(
        <MapViewBoundary onError={onError}>
          <Throw error={turbopackChunkError()} />
        </MapViewBoundary>,
      );
    });
    expect(reload).toHaveBeenCalledOnce();
    expect(recentErrors()).toEqual([]);
    cleanup();

    act(() => {
      render(
        <MapViewBoundary onError={onError}>
          <Throw error={new Error("map broke")} />
        </MapViewBoundary>,
      );
    });
    expect(recentErrors().map((entry) => entry.context.where)).toEqual(["map"]);
    expect(onError).toHaveBeenCalledOnce();
  });
});
