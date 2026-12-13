import { useSyncExternalStore } from "react";

import { normaliseAddress } from "@/lib/navigation/history";
import { routes } from "@/lib/navigation/routes";
import { storageGet, storageSet } from "@/lib/storage";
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

/** Re-renders when the gate changed; the redirect checks `launchGate()` again then. */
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
 * The mark of this launch's target: the digest of the launch data's `hash` (empty when absent) and the listing's
 * number, or the target's address for an owner launch (WP-81).
 */
function launchMark(key: number | string): string {
  return `${digest(new URLSearchParams(tg.initData()).get("hash") ?? "")}:${key}`;
}

/**
 * Whether this launch has already opened its listing (WP-36, BR-APP-106, legacy `kv-start-done` since
 * `index-CIa0Ldj2.js`): `homi-launch-done` in `sessionStorage` holds the mark of the listing the address showed, so a
 * reload inside the same launch does not open it again, while a new launch — a new `hash` (Q-APP-029) — does. Legacy
 * keeps `<hash>:<id>` in the clear; this keeps a digest (SEC-REQ-007). A store that cannot be read reads as "not
 * opened yet".
 */
function listingOpened(number: number): boolean {
  return storageGet("homi-launch-done") === launchMark(number);
}

/**
 * What a launch opens (`LaunchRedirector`): its listing unless this launch has already shown it, or the filters on the
 * pets section for `?news=pets`, which is not marked.
 */
export function launchTarget(launch: Launch): string | null {
  if (launch.listingNumber !== null) {
    return listingOpened(launch.listingNumber) ? null : routes.listing(launch.listingNumber);
  }
  if (launch.owner !== null) {
    // WP-81 (TMA-046, LB-APP-060): the form, or the phone step of the draft the bot's share keyboard came back from.
    const address = launch.owner.kind === "new" ? routes.ownerNew() : routes.ownerPhone(launch.owner.id);
    return storageGet("homi-launch-done") === launchMark(address) ? null : address;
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
/** The listing of `target`, marked once the address has shown it; `null` for `?news=pets`. */
let targetNumber: number | null = null;
/** `target` is an owner launch's: marked by its address, and never pending (it waits behind the pickers). */
let targetIsOwner = false;
/**
 * The listing the consumed launch opens, kept after `targetNumber` is forgotten (`launchListing`); `null` when the launch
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
 * How long a consumed launch may wait for its push. An address that is not the target does not end the wait: the
 * replace that drops `?listing=` / `?news=` is part of the normal path, and so is any other page the redirect has not
 * finished with. A dropped push changes nothing, so only this bound can release row 6 of `resolveGate`. It starts at
 * `consumeLaunch()`, after the language gate, not for the whole time the launch is merely pending.
 */
export const LAUNCH_PENDING_MS = 12_000;

let pendingTimer: ReturnType<typeof setTimeout> | null = null;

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

function dropTarget(): void {
  clearPendingTimer();
  if (target === null) {
    return;
  }
  target = null;
  targetNumber = null;
  targetIsOwner = false;
  changed();
}

/** Registers the target of a consumed launch so the gates can track its push. */
export function trackLaunchTarget(launch: Launch): void {
  target = launchTarget(launch);
  targetNumber = target !== null ? launch.listingNumber : null;
  targetIsOwner = target !== null && ownerLaunch(launch);
  launchedNumber = targetNumber;
  if (target !== null) {
    clearPendingTimer();
    pendingTimer = setTimeout(dropTarget, LAUNCH_PENDING_MS);
    unrefTimer(pendingTimer);
  }
}

/** True once per launch. A radar lookup defers target tracking until it needs a fallback. */
export function consumeLaunch({ radar = false }: { radar?: boolean } = {}): boolean {
  if (consumed) {
    return false;
  }
  consumed = true;
  if (typeof window !== "undefined" && !radar) {
    trackLaunchTarget(launchForRedirect());
  }
  return true;
}

/**
 * Read-only for the navigation (WP-23, D-S-8, BR-APP-055): true while the launch redirect has yet to open its
 * target — before `consumeLaunch()` while the launch names a listing or `?news=pets` (in `start_param` or the query it
 * was opened with), and after it until the address has shown the target's path, i.e. the router committed the push.
 * The first read that sees it forgets the target, so Back from the listing does not make the launch pending again,
 * and marks a listing target as opened in this launch (`listingOpened`); `GateRedirector` reads it on every address. The city gate waits for it, so a launch by a listing link shows the
 * listing first. A consumed launch whose push never lands is forgotten `LAUNCH_PENDING_MS` later (`dropTarget` tells
 * `useLaunchGate`), so row 6 is not blocked for the rest of the launch. Not `history.length`: Chromium caps it at 50,
 * and in Telegram Web the Mini App is an iframe that shares the tab's history.
 */
export function launchPending(): boolean {
  if (typeof window === "undefined") {
    return false;
  }
  if (!consumed) {
    const launch = parseLaunch(tg.initData(), launchSearch);
    // Radar links wait behind the city picker, even if the query also contains news.
    if (launch.radarId !== null && launch.listingNumber === null) {
      return false;
    }
    return !ownerLaunch(launch) && launchTarget(launch) !== null;
  }
  if (target !== null && normaliseAddress(window.location.pathname) === target.split("?")[0]) {
    if (targetNumber !== null) {
      storageSet("homi-launch-done", launchMark(targetNumber));
    } else if (targetIsOwner) {
      storageSet("homi-launch-done", launchMark(target));
    }
    target = null;
    targetNumber = null;
    targetIsOwner = false;
    clearPendingTimer();
  }
  return target !== null && !targetIsOwner;
}

/**
 * The number of the listing the consumed launch opened (WP-38, BR-APP-108: the sale switch of
 * `features/listing/saleSwitch.ts`), else `null` — before `consumeLaunch()`, for a launch without a listing, and for one
 * whose listing this launch had already shown (a reload).
 */
export function launchListing(): number | null {
  return launchedNumber;
}
