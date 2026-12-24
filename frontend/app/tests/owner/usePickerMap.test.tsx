import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { markGlFailed, resetEngineForTests } from "@/features/map/engine";
import { resetBasemapForTests } from "@/features/map/useBasemap";
import { FLIGHT_LIMIT_MS, type PickEngine, type PickInstance, type PickStart, usePickerMap } from "@/features/owner/place/usePickerMap";
import { reportError } from "@/lib/errors/report";

const loaders = vi.hoisted(() => ({
  gl: vi.fn<() => Promise<PickEngine>>(),
  leaflet: vi.fn<() => Promise<PickEngine>>(),
}));
vi.mock("@/features/owner/place/pickGL", () => ({ loadPickEngine: loaders.gl }));
vi.mock("@/features/owner/place/pickLeaflet", () => ({ loadPickEngine: loaders.leaflet }));
vi.mock("@/lib/deeplinks/launch", () => ({ launchMapOptions: () => ({ override: "gl", debug: false }) }));
vi.mock("@/lib/errors/report", () => ({ reportError: vi.fn() }));

const START = { lat: 41.3111, lon: 69.2797, zoom: 13 };
const MOVED = { lat: 41.35, lon: 69.31 };
let container: HTMLDivElement;

function mount(tiles: string | null = null) {
  const ref = { current: container };
  return renderHook(() => usePickerMap(ref, START, { tiles, scheme: "light", locale: "ru", lite: false }));
}

function engine(center = START) {
  const instance = { center: vi.fn(() => center), zoom: vi.fn(() => START.zoom), flyTo: vi.fn(), showUser: vi.fn(), remove: vi.fn() } satisfies PickInstance;
  const create = vi.fn<PickEngine["create"]>().mockReturnValue(instance);
  return { instance, create };
}

function hold(name: keyof typeof loaders) {
  const pending = Promise.withResolvers<PickEngine>();
  loaders[name].mockReturnValue(pending.promise);
  return (loaded: PickEngine) => act(async () => pending.resolve(loaded));
}

const imported = () => act(() => vi.dynamicImportSettled());

beforeEach(() => {
  resetEngineForTests();
  resetBasemapForTests();
  localStorage.clear();
  vi.resetAllMocks();
  container = document.createElement("div");
  document.body.append(container);
  const context = { getExtension: () => null };
  vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context as unknown as WebGL2RenderingContext);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  container.remove();
  vi.restoreAllMocks();
  localStorage.clear();
});

describe("usePickerMap live fallback", () => {
  it.each(["gl", "leaflet"] as const)("skips initial %s construction after detachment and before effect cleanup", async (name) => {
    if (name === "leaflet") {
      markGlFailed("webgl");
    }
    const resolveEngine = hold(name);
    const loaded = engine();
    mount();
    await imported();
    expect(loaders[name]).toHaveBeenCalledOnce();

    container.remove();
    await resolveEngine(loaded);
    await imported();

    expect(loaded.create).not.toHaveBeenCalled();
    expect(loaders.leaflet).toHaveBeenCalledTimes(name === "leaflet" ? 1 : 0);
  });

  it("skips the Leaflet replacement if the container detaches while it loads", async () => {
    const gl = engine();
    const leaflet = engine();
    loaders.gl.mockResolvedValue(gl);
    const resolveLeaflet = hold("leaflet");
    mount();
    await imported();
    act(() => gl.create.mock.calls[0][2]("webgl"));
    await imported();
    expect(loaders.leaflet).toHaveBeenCalledOnce();

    container.remove();
    await resolveLeaflet(leaflet);

    expect(leaflet.create).not.toHaveBeenCalled();
    expect(reportError).toHaveBeenCalledOnce();
  });

  it("ignores a GL failure after detachment and before effect cleanup", async () => {
    const gl = engine();
    loaders.gl.mockResolvedValue(gl);
    loaders.leaflet.mockResolvedValue(engine());
    mount();
    await imported();
    container.remove();

    act(() => gl.create.mock.calls[0][2]("webgl"));
    await imported();

    expect(loaders.leaflet).not.toHaveBeenCalled();
    expect(reportError).not.toHaveBeenCalled();
  });

  it("ignores a retired GL map's vector error during the Leaflet replacement", async () => {
    const tiles = "https://tiles.homi.test/basemap.pmtiles";
    const gl = engine();
    const leaflet = engine();
    loaders.gl.mockResolvedValue(gl);
    const resolveLeaflet = hold("leaflet");
    const { result } = mount(tiles);
    await imported();
    const [, input, onFail] = gl.create.mock.calls[0];
    act(() => onFail("webgl"));
    await imported();
    expect(gl.instance.remove).toHaveBeenCalledOnce();
    vi.mocked(reportError).mockClear();

    act(() => input.onVectorError());
    await resolveLeaflet(leaflet);

    expect(reportError).not.toHaveBeenCalled();
    expect(result.current.basemap).toEqual({ kind: "pmtiles", url: tiles });
    expect(result.current.status).toBe("ready");
  });

  it("skips a pending GL create after another map failed", async () => {
    const resolveGl = hold("gl");
    const gl = engine();
    const leaflet = engine();
    loaders.leaflet.mockResolvedValue(leaflet);
    const { result } = mount();
    await imported();
    expect(loaders.gl).toHaveBeenCalledOnce();

    markGlFailed("webgl");
    await resolveGl(gl);
    await imported();

    expect(gl.create).not.toHaveBeenCalled();
    expect(leaflet.create).toHaveBeenCalledOnce();
    expect(result.current.status).toBe("ready");
  });

  it("keeps an attached GL map after another map failed and returns to loading on its own failure", async () => {
    const gl = engine({ ...START, ...MOVED });
    const leaflet = engine();
    loaders.gl.mockResolvedValue(gl);
    const resolveLeaflet = hold("leaflet");
    const { result } = mount();
    await imported();
    const [, input, onFail] = gl.create.mock.calls[0];
    act(() => {
      input.onMoveEnd(MOVED);
      input.onMoveStart();
    });

    act(() => markGlFailed("webgl"));
    expect(gl.instance.remove).not.toHaveBeenCalled();
    expect(result.current.read()).toEqual({ point: { ...START, ...MOVED }, located: false });
    expect(result.current.center).toEqual(MOVED);
    expect(result.current.moving).toBe(true);
    expect(loaders.leaflet).not.toHaveBeenCalled();

    act(() => {
      onFail("webgl");
      onFail("chunk");
    });
    await imported();
    expect(result.current.status).toBe("loading");
    expect(result.current.read()).toBeNull();
    expect(result.current.center).toEqual({ lat: START.lat, lon: START.lon });
    expect(result.current.moving).toBe(false);
    expect(gl.instance.remove).toHaveBeenCalledOnce();
    expect(loaders.leaflet).toHaveBeenCalledOnce();

    await resolveLeaflet(leaflet);
    expect(leaflet.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ start: START }), expect.any(Function));
    expect(result.current.status).toBe("ready");
    expect(result.current.read()).toEqual({ point: START, located: false });
  });

  it("disposes a handle returned after a synchronous failure and starts Leaflet once", async () => {
    const gl = engine();
    const leaflet = engine();
    gl.create.mockImplementation((_element, _input, onFail) => {
      onFail("webgl");
      onFail("chunk");
      return gl.instance;
    });
    loaders.gl.mockResolvedValue(gl);
    loaders.leaflet.mockResolvedValue(leaflet);
    const { result, unmount } = mount();
    await imported();

    expect(gl.instance.remove).toHaveBeenCalledOnce();
    expect(leaflet.create).toHaveBeenCalledOnce();
    expect(result.current.status).toBe("ready");
    unmount();
    expect(gl.instance.remove).toHaveBeenCalledOnce();
    expect(leaflet.instance.remove).toHaveBeenCalledOnce();
  });

  it("unmounting during an import creates neither a GL map nor a fallback", async () => {
    const resolveGl = hold("gl");
    const gl = engine();
    const { unmount } = mount();
    await imported();
    unmount();
    markGlFailed("chunk");
    await resolveGl(gl);
    await imported();

    expect(gl.create).not.toHaveBeenCalled();
    expect(loaders.leaflet).not.toHaveBeenCalled();
  });
});

const USER = { lat: 41.34, lon: 69.32, accuracy: 20 };
const TARGET = { user: USER, zoom: 17 };
const at = ({ lat, lon }: { lat: number; lon: number }) => ({ lat, lon });

type Look = { start?: PickStart; scheme?: "light" | "dark"; tiles?: string | null };

/** The hook with a ready GL map; `update` changes what the map is built from. */
async function ready(look: Look = {}) {
  const gl = engine();
  loaders.gl.mockResolvedValue(gl);
  const ref = { current: container };
  const view = renderHook(
    ({ start = START, scheme = "light", tiles = null }: Look) => usePickerMap(ref, start, { tiles, scheme, locale: "ru", lite: false }),
    { initialProps: look },
  );
  await imported();
  expect(view.result.current.status).toBe("ready");
  return {
    gl,
    input: gl.create.mock.calls[0][1],
    result: view.result,
    update: async (next: Look) => {
      view.rerender(next);
      await imported();
    },
  };
}

const located = (result: { current: ReturnType<typeof usePickerMap> }) => result.current.read()?.located;

describe("usePickerMap: the flight to a found position (WP-92 review)", () => {
  it.each([
    ["the map stops away from it", "stop"],
    ["the user drags or taps the map", "user"],
  ] as const)("ends without «located» when %s, also if the map comes to rest there later", async (_cause, cause) => {
    const { input, result } = await ready();
    act(() => result.current.setLocation(TARGET));
    expect(result.current.flying).toBe(true);

    act(() => (cause === "stop" ? input.onMoveEnd(MOVED) : input.onUserMove()));
    expect(result.current.flying).toBe(false);
    act(() => input.onMoveEnd(at(USER)));

    expect(located(result)).toBe(false);
  });

  it("an engine that never reports the end holds «Готово» for the limit only; a late arrival still counts", async () => {
    const { gl, input, result } = await ready();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    act(() => {
      input.onMoveStart();
      result.current.setLocation(TARGET);
    });
    gl.instance.center.mockReturnValue({ ...START, ...MOVED });

    act(() => void vi.advanceTimersByTime(FLIGHT_LIMIT_MS - 1));
    expect(result.current.flying).toBe(true);
    act(() => void vi.advanceTimersByTime(1));
    expect(result.current).toMatchObject({ flying: false, moving: false, center: MOVED });
    expect(located(result)).toBe(false);

    act(() => input.onMoveEnd(at(USER)));
    expect(located(result)).toBe(true);
  });

  it("a second «Найти меня» during a flight starts over: neither the end of the first movement nor its limit ends it", async () => {
    const { gl, input, result } = await ready();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    const second = { user: { ...USER, lat: 41.36 }, zoom: 17 };
    act(() => result.current.setLocation(TARGET));
    act(() => void vi.advanceTimersByTime(FLIGHT_LIMIT_MS - 100));

    // The engine ends the movement the new flight replaces inside its `flyTo` call.
    gl.instance.flyTo.mockImplementation(() => input.onMoveEnd(MOVED));
    act(() => result.current.setLocation(second));
    act(() => void vi.advanceTimersByTime(200));
    expect(result.current.flying).toBe(true);

    act(() => input.onMoveEnd(at(second.user)));
    expect(result.current.flying).toBe(false);
    expect(located(result)).toBe(true);
  });
});

describe("usePickerMap: a rebuild of the map for its look (WP-92 review)", () => {
  const TILES = "https://tiles.homi.test/basemap.pmtiles";
  const VIEW = { ...MOVED, zoom: 16.25 };

  /** The map the user moved after «Найти меня» had arrived. */
  async function movedAfterLocate() {
    const view = await ready({ tiles: TILES });
    act(() => view.result.current.setLocation(TARGET));
    act(() => view.input.onMoveEnd(at(USER)));
    view.gl.instance.center.mockReturnValue(VIEW);
    view.gl.instance.zoom.mockReturnValue(VIEW.zoom);
    return view;
  }

  it.each(["the theme changes", "the vector tiles fail"] as const)("%s: the camera, the dot and «located» stay", async (cause) => {
    const { gl, input, result, update } = await movedAfterLocate();
    const next = engine(VIEW);
    loaders.gl.mockResolvedValue(next);

    if (cause === "the theme changes") {
      await update({ tiles: TILES, scheme: "dark" });
    } else {
      act(() => input.onVectorError());
      await imported();
    }

    expect(gl.instance.remove).toHaveBeenCalledOnce();
    expect(next.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ start: VIEW }), expect.any(Function));
    expect(next.instance.showUser).toHaveBeenCalledExactlyOnceWith(USER);
    expect(next.instance.flyTo).not.toHaveBeenCalled();
    expect(result.current).toMatchObject({ status: "ready", flying: false, center: MOVED });
    expect(located(result)).toBe(true);
  });

  it("GL failing during the rebuild: Leaflet opens at the same camera with the dot and «located»", async () => {
    const { result, update } = await movedAfterLocate();
    const next = engine(VIEW);
    next.create.mockImplementation((_element, _input, onFail) => {
      onFail("webgl");
      return null;
    });
    const leaflet = engine(VIEW);
    loaders.gl.mockResolvedValue(next);
    loaders.leaflet.mockResolvedValue(leaflet);

    await update({ tiles: TILES, scheme: "dark" });
    await imported();

    expect(leaflet.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ start: VIEW }), expect.any(Function));
    expect(leaflet.instance.showUser).toHaveBeenCalledExactlyOnceWith(USER);
    expect(result.current.status).toBe("ready");
    expect(located(result)).toBe(true);
  });

  it("in the middle of a flight: the new map flies on to the position and «Готово» still waits for it", async () => {
    const { result, update } = await ready();
    act(() => result.current.setLocation(TARGET));
    const next = engine();
    loaders.gl.mockResolvedValue(next);

    await update({ scheme: "dark" });
    expect(next.instance.flyTo).toHaveBeenCalledExactlyOnceWith(USER, TARGET.zoom);
    expect(result.current.flying).toBe(true);
    expect(located(result)).toBe(false);

    act(() => next.create.mock.calls[0][1].onMoveEnd(at(USER)));
    expect(result.current.flying).toBe(false);
    expect(located(result)).toBe(true);
  });

  it("another start keeps nothing: the map opens there, without the dot and «located»", async () => {
    const { result, update } = await movedAfterLocate();
    const next = engine();
    loaders.gl.mockResolvedValue(next);
    const start = { lat: 39.65, lon: 66.96, zoom: 13 };

    await update({ tiles: TILES, start });

    expect(next.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ start }), expect.any(Function));
    expect(next.instance.showUser).not.toHaveBeenCalled();
    expect(result.current.center).toEqual(at(start));
    expect(located(result)).toBe(false);
  });
});
