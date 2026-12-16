import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { markGlFailed, resetEngineForTests } from "@/features/map/engine";
import { resetBasemapForTests } from "@/features/map/useBasemap";
import { type PickEngine, type PickInstance, usePickerMap } from "@/features/owner/place/usePickerMap";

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

function mount() {
  const ref = { current: document.createElement("div") };
  return renderHook(() => usePickerMap(ref, START, { tiles: null, scheme: "light", locale: "ru", lite: false }));
}

function engine(center = START) {
  const instance = { center: vi.fn(() => center), flyTo: vi.fn(), showUser: vi.fn(), remove: vi.fn() } satisfies PickInstance;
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
  const context = { getExtension: () => null };
  vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context as unknown as WebGL2RenderingContext);
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  localStorage.clear();
});

describe("usePickerMap live fallback", () => {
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
    expect(result.current.read()).toMatchObject(MOVED);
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
    expect(result.current.read()).toEqual(START);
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
