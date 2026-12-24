import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { markGlFailed, resetEngineForTests } from "@/features/map/engine";
import { resetBasemapForTests } from "@/features/map/useBasemap";
import { type PickEngine, type PickInstance, usePickerMap } from "@/features/owner/place/usePickerMap";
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
