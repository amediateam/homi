import { afterEach, describe, expect, it, vi } from "vitest";

import { hasGlFailed, markGlFailed, resetEngineForTests } from "@/features/map/engine";
import { classifyGlMapError, isGlFailureMessage, watchGlFailure } from "@/features/map/gl/glFailure";
import { BASEMAP_SOURCE } from "@/features/map/gl/style";
import type { GlMap } from "@/features/map/gl/useMapInstance";
import { track } from "@/lib/analytics/events";
import { installGlobalErrorHandlers, uninstallGlobalErrorHandlers } from "@/lib/errors/global";
import { clearRecentErrors, recentErrors } from "@/lib/errors/report";

vi.mock("@/lib/analytics/events", () => ({ track: vi.fn() }));

class GpuError extends Error {}
const isGpuError = (error: unknown) => error instanceof GpuError;

const disposers: (() => void)[] = [];

function watch(onFail = vi.fn<(reason: "webgl" | "chunk") => void>()) {
  const on = vi.fn();
  const off = vi.fn();
  const onVectorError = vi.fn();
  const dispose = watchGlFailure({ on, off } as unknown as Pick<GlMap, "on" | "off">, { isGpuError, onFail, onVectorError });
  disposers.push(dispose);
  const emit = on.mock.calls[0][1] as (event: { error?: unknown; sourceId?: unknown }) => void;
  return { emit, onFail, onVectorError, off, dispose };
}

function windowError(init: ErrorEventInit) {
  window.dispatchEvent(new ErrorEvent("error", init));
}

afterEach(() => {
  disposers.splice(0).forEach((dispose) => dispose());
  uninstallGlobalErrorHandlers();
  clearRecentErrors();
  resetEngineForTests();
  vi.mocked(track).mockClear();
  vi.restoreAllMocks();
});

describe("GL failure classification", () => {
  it.each(["WeBgL setup failed", "SHaDeR link failed", "Could NOT Compile program"])("matches %s", (message) => {
    expect(isGlFailureMessage(message)).toBe(true);
  });

  it.each(["network unavailable", undefined, { toString: () => "WebGL" }])("ignores %s", (message) => {
    expect(isGlFailureMessage(message)).toBe(false);
  });

  it("routes typed GPU errors, workers and the explicit vector source before matching a generic map message", () => {
    expect(classifyGlMapError({ error: new GpuError("initialization"), sourceId: BASEMAP_SOURCE }, isGpuError)).toBe("webgl");
    expect(classifyGlMapError({ error: new Error("Worker failed to load a WebGL worker"), sourceId: BASEMAP_SOURCE }, isGpuError)).toBe("chunk");
    expect(classifyGlMapError({ error: new Error("shader tile"), sourceId: BASEMAP_SOURCE }, isGpuError)).toBe("basemap");
    expect(classifyGlMapError({ error: new Error("shader") }, isGpuError)).toBe("webgl");
    const event = { message: "shader", error: "shader" };
    expect(classifyGlMapError(event, isGpuError)).toBeNull();
  });
});

describe("live GL watcher", () => {
  it("prefers a present error message and listens only for window errors", () => {
    const { onFail } = watch();
    windowError({ message: "shader", error: new Error("unrelated") });
    windowError({ message: "shader", error: { message: 123 } });
    window.dispatchEvent(new PromiseRejectionEvent("unhandledrejection", { promise: Promise.resolve(), reason: new Error("WebGL") }));
    expect(onFail).not.toHaveBeenCalled();

    windowError({ error: new Error("WebGL") });
    expect(onFail).toHaveBeenCalledExactlyOnceWith("webgl");
  });

  it("matches a message-only window error", () => {
    const { onFail } = watch();
    windowError({ message: "could not compile" });
    expect(onFail).toHaveBeenCalledExactlyOnceWith("webgl");
  });

  it("routes vector errors while active and detaches both listeners even when onFail disposes again", () => {
    const addListener = vi.spyOn(window, "addEventListener");
    const removeListener = vi.spyOn(window, "removeEventListener");
    const { emit, off, dispose, onFail, onVectorError } = watch(vi.fn(() => dispose()));
    const [[, listener]] = addListener.mock.calls;
    emit({ sourceId: BASEMAP_SOURCE, error: new Error("shader") });
    expect(onVectorError).toHaveBeenCalledOnce();
    expect(onFail).not.toHaveBeenCalled();

    emit({ error: new Error("Worker failed to load a shader") });
    windowError({ message: "WebGL" });
    emit({ sourceId: BASEMAP_SOURCE });

    expect(onFail).toHaveBeenCalledExactlyOnceWith("chunk");
    expect(onVectorError).toHaveBeenCalledOnce();
    expect(off).toHaveBeenCalledExactlyOnceWith("error", emit);
    expect(removeListener).toHaveBeenCalledExactlyOnceWith("error", listener);
  });

  it("disposal before failure leaves even captured callbacks inert", () => {
    const addListener = vi.spyOn(window, "addEventListener");
    const removeListener = vi.spyOn(window, "removeEventListener");
    const { emit, off, dispose, onFail, onVectorError } = watch();
    const [[, listener]] = addListener.mock.calls;
    dispose();
    (listener as EventListener)(new ErrorEvent("error", { message: "WebGL" }));
    windowError({ message: "shader" });
    emit({ sourceId: BASEMAP_SOURCE });
    emit({ error: new GpuError() });
    expect(onFail).not.toHaveBeenCalled();
    expect(onVectorError).not.toHaveBeenCalled();
    expect(off).toHaveBeenCalledExactlyOnceWith("error", emit);
    expect(removeListener).toHaveBeenCalledExactlyOnceWith("error", listener);
  });

  it("two live maps fall back on one window error, with one original report and one document diagnostic", () => {
    installGlobalErrorHandlers();
    const first = watch(vi.fn(markGlFailed));
    const second = watch(vi.fn(markGlFailed));
    windowError({ message: "WebGL: context lost", error: new Error("WebGL: context lost") });

    expect(first.onFail).toHaveBeenCalledExactlyOnceWith("webgl");
    expect(second.onFail).toHaveBeenCalledExactlyOnceWith("webgl");
    expect(hasGlFailed()).toBe(true);
    watch(vi.fn(markGlFailed)).emit({ error: new GpuError() });
    markGlFailed("chunk");
    expect(vi.mocked(track).mock.calls.map(([name, data]) => [name, (data as { error: { message: string } }).error.message])).toEqual([
      ["app_error", "WebGL: context lost"],
      ["app_error", "map_gl_failed"],
    ]);
    expect(recentErrors().map(({ error }) => error.message)).toEqual(["WebGL: context lost", "map_gl_failed"]);
  });
});
