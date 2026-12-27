import type { CaptureResult, PostHogConfig } from "posthog-js/dist/module.slim.no-external.js";

import { sitePaths } from "../links/site";
import { isSourceTag } from "../links/telegram";
import { postHogOrigin } from "./posthog-config";

const AFTER_LOAD_MS = 1_500;
const publicPaths = new Set<string>(Object.values(sitePaths).flatMap((paths) => Object.values(paths)));
let started = false;

// PostHog 1.467.13 derives these from the referrer and entry URL even with save_campaign_params off.
const privateProperties = new Set([
  "ph_keyword", "search_keyword", "utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term",
  "gad_source", "mc_cid", "gclid", "gclsrc", "dclid", "gbraid", "wbraid", "fbclid", "msclkid", "twclid",
  "li_fat_id", "igshid", "ttclid", "rdt_cid", "epik", "qclid", "sccid", "oppref", "bfcid", "irclid", "_kx",
]);

function isPrivateProperty(name: string): boolean {
  // The rate limiter embeds the raw pathname in prose.
  if (name === "$$client_ingestion_warning_message") return true;
  return privateProperties.has(name.replace(/^\$(?:initial_|session_entry_)?/u, ""));
}

function publicPath(path: string): string {
  return publicPaths.has(path) ? path : "/404";
}

function cleanUrl(value: string, key = "", keepSource = false): string {
  if (key.endsWith("pathname")) return publicPath(value);
  const referrer = key.endsWith("referrer");
  const relative = value.startsWith("/");
  if (!relative && !/^https?:\/\//iu.test(value)) {
    if (referrer) return "$direct";
    return key.endsWith("url") ? "/404" : value;
  }
  try {
    // A pathname beginning with // is still a path, never a new host.
    const url = new URL(relative ? window.location.origin + value : value);
    if (referrer) return relative ? "$direct" : url.origin;
    const source = keepSource ? url.searchParams.get("s") : null;
    const query = source && isSourceTag(source) ? `?${new URLSearchParams({ s: source })}` : "";
    return `${relative ? "" : url.origin}${publicPath(url.pathname)}${query}`;
  } catch {
    return referrer ? "$direct" : "/404";
  }
}

function cleanValue(value: unknown, key = ""): unknown {
  if (typeof value === "string") return cleanUrl(value, key);
  if (Array.isArray(value)) return value.map((item) => cleanValue(item, key));
  if (value !== null && typeof value === "object") {
    return Object.fromEntries(Object.entries(value)
      .filter(([name]) => !isPrivateProperty(name))
      .map(([name, item]) => [cleanUrl(name), cleanValue(item, name)]));
  }
  return value;
}

function beforeSend(event: CaptureResult | null): CaptureResult | null {
  if (!event) return null;
  const properties = cleanValue(event.properties) as CaptureResult["properties"];
  // WP-61 keeps the owners' source tag in the address for the pageview.
  if (event.event === "$pageview" && typeof event.properties.$current_url === "string") {
    properties.$current_url = cleanUrl(event.properties.$current_url, "$current_url", true);
  }
  return {
    ...event,
    properties,
    ...(event.$set && { $set: cleanValue(event.$set) as CaptureResult["$set"] }),
    ...(event.$set_once && { $set_once: cleanValue(event.$set_once) as CaptureResult["$set_once"] }),
  };
}

function canLoadPostHog(): boolean {
  const { connection } = navigator as Navigator & {
    connection?: { saveData?: boolean; effectiveType?: string };
  };
  return !connection?.saveData && connection?.effectiveType !== "2g" && connection?.effectiveType !== "slow-2g";
}

/**
 * PostHog 1.467.13 checks localStorage by writing a key, even in cookieless mode: when its module runs on a page that has
 * loaded, and for its debug preference in `init`. The guard therefore spans the load of the code too.
 */
async function withoutStorageProbe(start: () => Promise<void>): Promise<void> {
  const storage = Storage.prototype;
  const { setItem, removeItem } = storage;
  try {
    storage.setItem = function (key: string, value: string) {
      if (key !== "__mplssupport__") setItem.call(this, key, value);
    };
    storage.removeItem = function (key: string) {
      if (key !== "__mplssupport__") removeItem.call(this, key);
    };
    await start();
  } finally {
    storage.setItem = setItem;
    storage.removeItem = removeItem;
  }
}

async function startPostHog(key: string, host: string, visit: string): Promise<void> {
  const [{ default: posthog }, { AnalyticsExtensions }] = await Promise.all([
    import("posthog-js/dist/module.slim.no-external.js"),
    import("posthog-js/dist/extension-bundles.js"),
  ]);
  if (!canLoadPostHog()) return;

  const options: Partial<PostHogConfig> = {
    api_host: host,
    persistence: "memory",
    cookieless_mode: "always",
    debug: false,
    person_profiles: "identified_only",
    advanced_disable_flags: true,
    disable_external_dependency_loading: true,
    disable_session_recording: true,
    disable_surveys: true,
    __extensionClasses: { autocapture: AnalyticsExtensions.autocapture },
    autocapture: {
      dom_event_allowlist: ["click"],
      element_attribute_ignorelist: ["href", "src", "srcset", "action", "formaction"],
      capture_copied_text: false,
    },
    rageclick: false,
    capture_pageview: true,
    capture_pageleave: false,
    save_campaign_params: false,
    before_send: beforeSend,
    loaded: (instance) => instance.register({
      site: window.location.host,
      visit,
      env: process.env.NEXT_PUBLIC_APP_ENV ?? "",
    }),
  };

  posthog.init(key, options);
}

/** Schedules one SDK start per document and cancels pending work on unmount. */
export function schedulePostHog(visit: string): (() => void) | undefined {
  const key = process.env.NEXT_PUBLIC_POSTHOG_KEY?.trim();
  const host = postHogOrigin(key, process.env.NEXT_PUBLIC_POSTHOG_HOST);
  if (started || !key || !host || !canLoadPostHog()) return;

  let timer: number | undefined;
  const schedule = () => {
    const navigation = performance.getEntriesByType?.("navigation")[0] as PerformanceNavigationTiming | undefined;
    const elapsed = navigation?.loadEventEnd ? performance.now() - navigation.loadEventEnd : 0;
    timer = window.setTimeout(() => {
      if (started || !canLoadPostHog()) return;
      started = true;
      void withoutStorageProbe(() => startPostHog(key, host, visit)).catch(() => {
        // Analytics failures must not affect the landing.
      });
    }, Math.max(0, AFTER_LOAD_MS - elapsed));
  };

  if (document.readyState === "complete") schedule();
  else window.addEventListener("load", schedule, { once: true });

  return () => {
    window.removeEventListener("load", schedule);
    window.clearTimeout(timer);
  };
}
