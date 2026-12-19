import { cleanup, render } from "@testing-library/react";
import type { PostHogConfig } from "posthog-js/dist/module.slim.no-external.js";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const register = vi.fn();
const init = vi.fn((_key: string, options: Partial<PostHogConfig>) => {
  options.loaded?.({ register } as unknown as Parameters<PostHogConfig["loaded"]>[0]);
});
const loadSdk = vi.fn(() => ({ default: { init } }));
const autocapture = vi.fn();

beforeEach(() => {
  vi.resetModules();
  vi.clearAllMocks();
  vi.doMock("posthog-js/dist/module.slim.no-external.js", loadSdk);
  vi.doMock("posthog-js/dist/extension-bundles.js", () => ({ AnalyticsExtensions: { autocapture } }));
  vi.useFakeTimers();
  vi.stubEnv("NEXT_PUBLIC_POSTHOG_KEY", "phc_test");
  vi.stubEnv("NEXT_PUBLIC_POSTHOG_HOST", "https://analytics.example/");
  vi.stubEnv("NEXT_PUBLIC_APP_ENV", "staging");
  vi.spyOn(document, "readyState", "get").mockReturnValue("loading");
  vi.stubGlobal("navigator", { connection: { effectiveType: "4g" } });
});

afterEach(() => {
  cleanup();
  vi.doUnmock("posthog-js/dist/module.slim.no-external.js");
  vi.doUnmock("posthog-js/dist/extension-bundles.js");
  vi.useRealTimers();
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  sessionStorage.clear();
});

async function mountAnalytics() {
  const { SiteAnalytics } = await import("../components/SiteAnalytics");
  return render(<SiteAnalytics />, { reactStrictMode: true });
}

async function advance(ms: number) {
  await vi.advanceTimersByTimeAsync(ms);
  await vi.dynamicImportSettled();
}

describe("landing analytics", () => {
  it("creates the visit on mount and loads the SDK once 1.5 seconds after load", async () => {
    await mountAnalytics();
    const visit = sessionStorage.getItem("homi-visit");
    expect(visit).toMatch(/^[a-z0-9]{10}$/);
    await advance(3_000);
    expect(loadSdk).not.toHaveBeenCalled();

    window.dispatchEvent(new Event("load"));
    await advance(1_499);
    expect(loadSdk).not.toHaveBeenCalled();
    await advance(1);
    expect(loadSdk).toHaveBeenCalledOnce();
    expect(init).toHaveBeenCalledExactlyOnceWith("phc_test", expect.objectContaining({
      api_host: "https://analytics.example",
      persistence: "memory",
      cookieless_mode: "always",
      debug: false,
      person_profiles: "identified_only",
      advanced_disable_flags: true,
      disable_external_dependency_loading: true,
      disable_session_recording: true,
      disable_surveys: true,
      __extensionClasses: { autocapture },
      autocapture: {
        dom_event_allowlist: ["click"],
        element_attribute_ignorelist: ["href", "src", "srcset", "action", "formaction"],
        capture_copied_text: false,
      },
      rageclick: false,
      capture_pageview: true,
      capture_pageleave: false,
      save_campaign_params: false,
      loaded: expect.any(Function),
      before_send: expect.any(Function),
    }));
    expect(register).toHaveBeenCalledExactlyOnceWith({ site: window.location.host, visit, env: "staging" });

    await mountAnalytics();
    window.dispatchEvent(new Event("load"));
    await advance(1_500);
    expect(init).toHaveBeenCalledOnce();
  });

  it("schedules the remaining delay when hydration runs after load", async () => {
    vi.spyOn(document, "readyState", "get").mockReturnValue("complete");
    vi.spyOn(window, "performance", "get").mockReturnValue({
      now: () => 500,
      getEntriesByType: () => [{ loadEventEnd: 100 }],
    } as unknown as Performance);
    await mountAnalytics();
    await advance(1_099);
    expect(loadSdk).not.toHaveBeenCalled();
    await advance(1);
    expect(init).toHaveBeenCalledOnce();
  });

  it.each(["", "  "])("keeps the visit but skips the SDK with key %j", async (key) => {
    vi.stubEnv("NEXT_PUBLIC_POSTHOG_KEY", key);
    await mountAnalytics();
    window.dispatchEvent(new Event("load"));
    await advance(3_000);
    expect(sessionStorage.getItem("homi-visit")).toMatch(/^[a-z0-9]{10}$/);
    expect(loadSdk).not.toHaveBeenCalled();
  });

  it.each([{ saveData: true }, { effectiveType: "2g" }, { effectiveType: "slow-2g" }])(
    "skips the SDK for %o",
    async (connection) => {
      vi.stubGlobal("navigator", { connection });
      await mountAnalytics();
      window.dispatchEvent(new Event("load"));
      await advance(3_000);
      expect(loadSdk).not.toHaveBeenCalled();
    },
  );

  it("checks Save-Data again before requesting the SDK", async () => {
    await mountAnalytics();
    window.dispatchEvent(new Event("load"));
    vi.stubGlobal("navigator", { connection: { saveData: true } });
    await advance(1_500);
    expect(loadSdk).not.toHaveBeenCalled();
  });

  it.each([false, true])("cancels on unmount (loaded: %s)", async (loaded) => {
    const view = await mountAnalytics();
    if (loaded) window.dispatchEvent(new Event("load"));
    view.unmount();
    window.dispatchEvent(new Event("load"));
    await advance(1_500);
    expect(loadSdk).not.toHaveBeenCalled();
  });

  it("keeps s on pageviews and strips other URL queries and fragments", async () => {
    await mountAnalytics();
    window.dispatchEvent(new Event("load"));
    await advance(1_500);
    const clean = init.mock.calls[0][1].before_send;
    if (typeof clean !== "function") throw new Error("Expected a before_send function");

    const event = {
      uuid: "test-event",
      event: "$pageview",
      properties: {
        $current_url: "https://homi.uz/en/owners/?s=Insta_1&utm_source=private&s=another#main",
        $search_keyword: "private",
        nested: { links: ["https://other.example/page?token=private#main", "/privacy/?s=private"] },
      },
      $set_once: { $initial_referrer: "https://other.example/?s=private" },
    };
    expect(clean(event)).toEqual({
      ...event,
      properties: {
        $current_url: "https://homi.uz/en/owners/?s=Insta_1",
        nested: { links: ["https://other.example/page", "/privacy/"] },
      },
      $set_once: { $initial_referrer: "https://other.example/" },
    });
    expect(clean({ ...event, event: "$autocapture" })?.properties.$current_url).toBe("https://homi.uz/en/owners/");
  });

  it("drops sensitive and invalid s values without substituting utm_source on pageviews", async () => {
    await mountAnalytics();
    window.dispatchEvent(new Event("load"));
    await advance(1_500);
    const clean = init.mock.calls[0][1].before_send;
    if (typeof clean !== "function") throw new Error("Expected a before_send function");

    for (const s of ["+998 90 123 45 67", "998-90_1234567", "person@example.test", "x".repeat(41), "a--b", ""]) {
      const query = new URLSearchParams({ s, utm_source: "private" });
      const event = {
        uuid: "test-event", event: "$pageview",
        properties: { $current_url: `https://homi.uz/?${query}#main`, visit: "abcd0123xy" },
      };
      expect(clean(event)?.properties, s).toEqual({ $current_url: "https://homi.uz/", visit: "abcd0123xy" });
    }
  });

  it("captures the pageview and clicks with the installed SDK without browser storage writes", async () => {
    vi.doUnmock("posthog-js/dist/module.slim.no-external.js");
    vi.doUnmock("posthog-js/dist/extension-bundles.js");
    vi.unstubAllGlobals();
    const setItem = vi.spyOn(Storage.prototype, "setItem");
    const cookie = vi.spyOn(Document.prototype, "cookie", "set");
    const { default: posthog } = await import("posthog-js/dist/module.slim.no-external.js");
    const captured = vi.fn();
    const unsubscribe = posthog.on("eventCaptured", captured);
    const button = document.createElement("button");
    document.body.append(button);

    try {
      await mountAnalytics();
      window.dispatchEvent(new Event("load"));
      await advance(1_500);
      await advance(1);
      button.click();

      expect(captured.mock.calls.map(([event]) => event.event)).toEqual(["$pageview", "$autocapture"]);
      expect(captured.mock.calls[0][0].properties).toMatchObject({
        site: window.location.host,
        visit: sessionStorage.getItem("homi-visit"),
        env: "staging",
      });
      expect(setItem.mock.calls.map(([key]) => key)).toEqual(["homi-visit"]);
      expect(cookie).not.toHaveBeenCalled();
    } finally {
      unsubscribe();
      button.remove();
    }
  });
});
