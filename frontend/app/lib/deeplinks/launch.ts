import { filtersFromLaunch, fromSearchParams, toSearchParams } from "@homi/search";
import { useSyncExternalStore } from "react";

import { normaliseAddress } from "@/lib/navigation/history";
import { routes } from "@/lib/navigation/routes";
import type { ReferenceView } from "@/lib/reference/useReference";
import { looksSecret, storageGet, storageSet } from "@/lib/storage";
import { tg } from "@/lib/telegram";

import { type Launch, type MapOverride, parseLaunch } from "./parse";

/**
 * The gate in front of the launch redirect (WP-21): WP-23 registers its check with `setLaunchGate` (the first-launch
 * pickers come first) and calls `releaseLaunchGate` when it opens.
 */

let gate: () => boolean = () => true;
let version = 0;
const listeners = new Set<() => void>();

function changed(): void {
  version += 1;
  for (const listener of listeners) {
    listener();
  }
}

export function setLaunchGate(check: () => boolean): void {
  gate = check;
  changed();
}

export function releaseLaunchGate(): void {
  changed();
}

export function launchGate(): boolean {
  try {
    return gate();
  } catch {
    return false;
  }
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** Re-renders when the gate opens or the pending target changes without navigation. */
export function useLaunchGate(): number {
  return useSyncExternalStore(subscribe, () => version, () => 0);
}

/**
 * cyrb53 (a public-domain 53-bit string hash): synchronous and not reversible, so the launch mark keeps no launch data
 * in the clear. Not a security boundary: the mark only tells one launch from another.
 */
function digest(text: string): string {
  let h1 = 0xdeadbeef;
  let h2 = 0x41c6ce57;
  for (let index = 0; index < text.length; index += 1) {
    const code = text.charCodeAt(index);
    h1 = Math.imul(h1 ^ code, 2654435761);
    h2 = Math.imul(h2 ^ code, 1597334677);
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507);
  h1 ^= Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507);
  h2 ^= Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(36);
}

/**
 * The mark of this launch's target: the digest of the launch data's `hash` (empty when absent), followed by the
 * listing number, the owner address (WP-81), or the original `f_…` parameter (WP-62).
 */
function launchMark(key: number | string): string {
  return `${digest(new URLSearchParams(tg.initData()).get("hash") ?? "")}:${key}`;
}

let shownFilterMark: string | null = null;

function filterMark(param: string): string {
  // The decoder can keep the valid prefix of a parameter whose unused suffix triggers the storage guard.
  return launchMark(looksSecret(param) ? `f_:${digest(param)}` : param);
}

function filterOpened(param: string): boolean {
  const mark = filterMark(param);
  return shownFilterMark === mark || storageGet("homi-launch-done") === mark;
}

/**
 * `homi-launch-done` in `sessionStorage` survives reloads of the same launch (WP-36, BR-APP-106). A new hash opens
 * the target again (Q-APP-029).
 */
function targetOpened(key: number | string): boolean {
  return storageGet("homi-launch-done") === launchMark(key);
}

type LaunchCity = Parameters<typeof filtersFromLaunch>[1];
type LaunchReference = Pick<ReferenceView, "settled" | "loaded" | "cities">;

/**
 * What a launch opens (`LaunchRedirector`). Reference data for a filter is supplied by the caller, and a target
 * marked in this launch is already shown. The pets section for `?news=pets` has no mark.
 */
export function launchTarget(launch: Launch, city: LaunchCity = null): string | null {
  if (launch.filter !== null && launch.filterParam !== null) {
    const filters = filtersFromLaunch(launch.filter, city);
    return filters === null || filterOpened(launch.filterParam) ? null : routes.feed(toSearchParams(filters, "new"));
  }
  if (launch.listingNumber !== null) {
    return targetOpened(launch.listingNumber) ? null : routes.listing(launch.listingNumber);
  }
  if (launch.owner !== null) {
    // WP-81 (TMA-046, LB-APP-060): the form, or the phone step of the draft the bot's share keyboard came back from.
    const address = launch.owner.kind === "new" ? routes.ownerNew() : routes.ownerPhone(launch.owner.id);
    return targetOpened(address) ? null : address;
  }
  return launch.news === "pets" ? routes.filters({ focus: "pets" }) : null;
}

/** Whether a launch's target waits for the first-launch pickers (an owner launch, default (c)) rather than leads. */
function ownerLaunch(launch: Launch): boolean {
  return launch.listingNumber === null && launch.owner !== null;
}

let consumed = false;
/** The address the consumed launch opens; `null` when it opens nothing or once the address has shown it. */
let target: string | null = null;
/** The key of `target`, marked once the address has shown it; `null` for `?news=pets`. */
let targetKey: number | string | null = null;
/** `target` is an owner launch's: marked by its address, and never pending (it waits behind the pickers). */
let targetIsOwner = false;
/**
 * The listing the consumed launch opens, kept after `targetKey` is forgotten (`launchListing`); `null` when the launch
 * opens none, or its listing was already shown in this launch.
 */
let launchedNumber: number | null = null;
/** The query the Mini App was opened with, read when the module loads: on a gate route the address has none. */
const launchSearch = typeof window === "undefined" ? "" : window.location.search;

/**
 * The query the launch was opened with, joined with the address's own. The city pick replaces the address, so
 * `?owner=new` (WP-81) and `?radar=` (WP-57) need the launch query after the pickers.
 */
export function launchQuery(): string {
  if (typeof window === "undefined") {
    return launchSearch;
  }
  const now = new URLSearchParams(window.location.search);
  for (const [name, value] of new URLSearchParams(launchSearch)) {
    if (!now.has(name)) {
      now.append(name, value);
    }
  }
  const text = now.toString();
  return text === "" ? "" : `?${text}`;
}

/** Owner and radar links keep their query through the gates. Other links read the address at redirect time. */
export function launchForRedirect(): Launch {
  const initData = tg.initData();
  const opened = parseLaunch(initData, launchQuery());
  return ownerLaunch(opened) || opened.radarId !== null
    ? opened
    : parseLaunch(initData, typeof window === "undefined" ? "" : window.location.search);
}

export interface LaunchMapOptions {
  override: MapOverride | null;
  /** `?mapdebug`, never in a production build. */
  debug: boolean;
}

/**
 * The map's launch parameters (TMA-012, WP-27): `?map=` and `?mapdebug` of the query the Mini App was opened with.
 * The view toggle keeps only search keys, so the map route never sees them in its own address. The engine applies
 * the override once per session (`features/map/engine.ts`).
 */
export function launchMapOptions(): LaunchMapOptions {
  const launch = parseLaunch(tg.initData(), launchSearch);
  return { override: launch.mapOverride, debug: launch.mapDebug && process.env.NEXT_PUBLIC_APP_ENV !== "production" };
}

/**
 * How long a launch can hold the city gate. Listings and news start this wait at `consumeLaunch()`. A filter
 * starts it when first pending, including time spent waiting for reference data before the replace.
 */
export const LAUNCH_PENDING_MS = 12_000;

let pendingTimer: ReturnType<typeof setTimeout> | null = null;
let filterTimedOut = false;

function clearPendingTimer(): void {
  if (pendingTimer !== null) {
    clearTimeout(pendingTimer);
    pendingTimer = null;
  }
}

/** Node tests must not stay alive for a timer the browser is meant to keep. */
function unrefTimer(timer: ReturnType<typeof setTimeout>): void {
  if (typeof timer === "object" && timer !== null && "unref" in timer && typeof timer.unref === "function") {
    timer.unref();
  }
}

function clearTarget(): void {
  clearPendingTimer();
  target = null;
  targetKey = null;
  targetIsOwner = false;
}

function startPendingTimer(filter: boolean): void {
  if (pendingTimer === null) {
    pendingTimer = setTimeout(() => {
      filterTimedOut = filter;
      clearTarget();
      changed();
    }, LAUNCH_PENDING_MS);
    unrefTimer(pendingTimer);
  }
}

/** Registers the target of a consumed launch so the gates can track its navigation. */
export function trackLaunchTarget(launch: Launch, city: LaunchCity = null): void {
  const filter = launch.filter !== null;
  target = filter && filterTimedOut ? null : launchTarget(launch, city);
  targetIsOwner = target !== null && ownerLaunch(launch);
  targetKey = target === null ? null : (launch.filterParam ?? launch.listingNumber ?? (targetIsOwner ? target : null));
  launchedNumber = target === null ? null : launch.listingNumber;
  if (!filter || target === null) {
    clearPendingTimer();
  }
  if (target !== null) {
    startPendingTimer(filter);
    if (filter) changed();
  }
}

/** True once per launch. A radar lookup defers target tracking until it needs a fallback. */
export function consumeLaunch({ radar = false, city = null }: { radar?: boolean; city?: LaunchCity } = {}): boolean {
  if (consumed) {
    return false;
  }
  consumed = true;
  if (typeof window !== "undefined" && !radar) {
    trackLaunchTarget(launchForRedirect(), city);
  }
  return true;
}

/** A filter's feed has landed when it carries an explicit city and the target's canonical search. */
function targetLanded(href: string, key: number | string | null): boolean {
  const [path, search] = href.split("?");
  if (normaliseAddress(window.location.pathname) !== path) {
    return false;
  }
  if (typeof key !== "string" || !key.startsWith("f_")) {
    return true;
  }
  const params = new URLSearchParams(window.location.search);
  if (!params.has("city")) {
    return false;
  }
  const { filters, sort } = fromSearchParams(params);
  return toSearchParams(filters, sort).toString() === search;
}

/**
 * The city gate waits for a pending listing, news or filter target (WP-23, WP-62). After consumption the first
 * read that sees the target's address marks it as opened and ends the wait. A dropped navigation times out.
 */
export function launchPending(reference?: LaunchReference): boolean {
  if (typeof window === "undefined") {
    return false;
  }
  if (!consumed) {
    const launch = parseLaunch(tg.initData(), launchSearch);
    const { filter, filterParam } = launch;
    if (filter !== null && filterParam !== null) {
      if (filterTimedOut || filterOpened(filterParam)) {
        return false;
      }
      if (reference?.settled && (!reference.loaded || !reference.cities.some(({ code }) => code === filter.city))) {
        clearPendingTimer();
        return false;
      }
      startPendingTimer(true);
      return true;
    }
    // Radar links wait behind the city picker, even if the query also contains news.
    if (launch.radarId !== null && launch.listingNumber === null) {
      return false;
    }
    return !ownerLaunch(launch) && launchTarget(launch) !== null;
  }
  if (target !== null && targetLanded(target, targetKey)) {
    if (typeof targetKey === "string" && targetKey.startsWith("f_")) {
      shownFilterMark = filterMark(targetKey);
      storageSet("homi-launch-done", shownFilterMark);
    } else if (targetKey !== null) {
      storageSet("homi-launch-done", launchMark(targetKey));
    }
    clearTarget();
  }
  return target !== null && !targetIsOwner;
}

/** A filter bypasses the city gate while pending and after it has landed, including across a reload. */
export function hasLaunchCity(pending: boolean): boolean {
  const { filterParam } = parseLaunch(tg.initData(), launchSearch);
  return filterParam !== null && (pending || filterOpened(filterParam));
}

/**
 * The number of the listing the consumed launch opened (WP-38, BR-APP-108: the sale switch of
 * `features/listing/saleSwitch.ts`), else `null` — before `consumeLaunch()`, for a launch without a listing, and for one
 * whose listing this launch had already shown (a reload).
 */
export function launchListing(): number | null {
  return launchedNumber;
}
