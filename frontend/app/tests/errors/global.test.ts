import { ApiError } from "@homi/api-client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { clearTracked, recentTracked } from "@/lib/analytics/events";
import { resetJournal } from "@/lib/analytics/journal";
import { installGlobalErrorHandlers, reportsErrorEvent, reportsRejection, uninstallGlobalErrorHandlers } from "@/lib/errors/global";
import { clearRecentErrors } from "@/lib/errors/report";
import { resetStaleReload, STALE_RELOAD_KEY } from "@/lib/errors/staleChunk";

type Boot = { ok: boolean; watching: boolean; sdk: null; errors: unknown[] };

beforeEach(() => {
  clearRecentErrors();
  clearTracked();
  resetJournal();
  (window as unknown as { __homiBoot?: Boot }).__homiBoot = { ok: false, watching: false, sdk: null, errors: [{ name: "early" }] };
});

afterEach(() => {
  uninstallGlobalErrorHandlers();
  delete (window as unknown as { __homiBoot?: Boot }).__homiBoot;
});

const reported = () => recentTracked().filter((event) => event.name === "app_error").map((event) => (event.props as { error: Record<string, string> }).error);

describe("the global handlers (WP-32, 03 §1.6; TMA-003, TMA-044)", () => {
  it("ignore «Script error.», an error without text and Next's control-flow throws", () => {
    expect(reportsErrorEvent({ message: "Script error.", error: null })).toBe(false);
    expect(reportsErrorEvent({ message: "", error: null })).toBe(false);
    expect(reportsErrorEvent({ message: "NEXT_REDIRECT", error: Object.assign(new Error("NEXT_REDIRECT"), { digest: "NEXT_REDIRECT;replace;/ru;307;" }) })).toBe(false);
    expect(reportsErrorEvent({ message: "boom", error: new Error("boom") })).toBe(true);
  });

  it("ignore ApiError, a result already mapped to a UiError and an abort among rejections", () => {
    expect(reportsRejection(new ApiError("x", 500, "server"))).toBe(false);
    expect(reportsRejection({ ok: false, error: "offline", status: 0 })).toBe(false);
    expect(reportsRejection(new DOMException("aborted", "AbortError"))).toBe(false);
    expect(reportsRejection(new Error("real"))).toBe(true);
  });

  it("report errors and rejections from the moment they listen, also before React has mounted (the journal holds them)", () => {
    installGlobalErrorHandlers();
    window.dispatchEvent(new ErrorEvent("error", { message: "early", error: new Error("early") }));
    window.dispatchEvent(Object.assign(new Event("unhandledrejection"), { reason: new Error("early rejection"), promise: Promise.resolve() }));

    expect(reported().map((entry) => `${entry.kind}:${entry.message}`)).toEqual(["error:early", "rejection:early rejection"]);
    // The boot guard keeps its own report until the mount.
    expect((window as unknown as { __homiBoot: Boot }).__homiBoot.watching).toBe(false);
  });

  it("report an uncaught error with its file position and a rejection, once each, after the hand-over", () => {
    installGlobalErrorHandlers();
    installGlobalErrorHandlers();
    // BootGuard's hand-over, once React has mounted.
    (window as unknown as { __homiBoot: Boot }).__homiBoot.watching = true;

    const error = new Error("boom");
    window.dispatchEvent(new ErrorEvent("error", { message: "boom", error, filename: "https://app.homi.uz/a.js?x=1", lineno: 4, colno: 2 }));
    window.dispatchEvent(Object.assign(new Event("unhandledrejection"), { reason: new Error("lost"), promise: Promise.resolve() }));

    expect(reported()).toEqual([
      expect.objectContaining({ kind: "error", message: "boom", source: "https://app.homi.uz/a.js:4:2" }),
      expect.objectContaining({ kind: "rejection", message: "lost" }),
    ]);
    // The boot guard's own entries are not sent again.
    expect(reported().some((entry) => entry.name === "early")).toBe(false);
  });

  it("an error re-thrown asynchronously (safeCallback) is reported once", () => {
    installGlobalErrorHandlers();
    (window as unknown as { __homiBoot: Boot }).__homiBoot.watching = true;
    const error = new Error("in a Telegram callback");
    window.dispatchEvent(new ErrorEvent("error", { message: error.message, error }));
    window.dispatchEvent(new ErrorEvent("error", { message: error.message, error }));

    expect(reported()).toHaveLength(1);
  });
});

describe("a chunk of an older build (WP-90, row 62)", () => {
  const chunkError = () => Object.assign(new Error("Failed to load chunk /_next/static/chunks/0abc.js from module 7"), { name: "ChunkLoadError" });

  beforeEach(() => {
    resetStaleReload();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    sessionStorage.clear();
  });

  it("an uncaught one reloads the page once a minute at most and is not reported; after the reload the next one within the minute is", () => {
    const reload = vi.fn();
    vi.stubGlobal("location", { reload });
    sessionStorage.clear();
    installGlobalErrorHandlers();
    (window as unknown as { __homiBoot: Boot }).__homiBoot.watching = true;

    const first = chunkError();
    window.dispatchEvent(new ErrorEvent("error", { message: first.message, error: first }));
    expect(reload).toHaveBeenCalledOnce();
    expect(sessionStorage.getItem(STALE_RELOAD_KEY)).not.toBeNull();
    expect(reported()).toEqual([]);

    // Before the unload, a second failure is part of the same reload.
    const early = chunkError();
    window.dispatchEvent(new ErrorEvent("error", { message: early.message, error: early }));
    expect(reported()).toEqual([]);

    // The new page: within the minute the failure is reported as built.
    resetStaleReload();
    const second = chunkError();
    window.dispatchEvent(new ErrorEvent("error", { message: second.message, error: second }));
    expect(reload).toHaveBeenCalledOnce();
    expect(reported().map((entry) => entry.kind)).toEqual(["error"]);
  });

  it("an unhandled rejection of one reloads too and is not reported", () => {
    const reload = vi.fn();
    vi.stubGlobal("location", { reload });
    sessionStorage.clear();
    installGlobalErrorHandlers();
    (window as unknown as { __homiBoot: Boot }).__homiBoot.watching = true;

    window.dispatchEvent(Object.assign(new Event("unhandledrejection"), { reason: chunkError(), promise: Promise.resolve() }));
    expect(reload).toHaveBeenCalledOnce();
    expect(reported()).toEqual([]);
  });
});
