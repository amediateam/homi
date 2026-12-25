/**
 * A document load that puts a layer address under another locale. A sheet or the listing layer is an intercepted
 * route: a soft navigation to it keeps the page below, and with it the page's `[locale]` segment, so the address
 * changes and the language does not. Only a document load renders the address in its own locale. What it costs is the
 * memory of the document: the history below, the header-mode token and the launch data. So it is for the address the
 * document was opened at, before any page was opened from it (`LocaleGuard` sees to that): right after a sign-in that the
 * new document can repeat, with no draft to lose. And only when the Telegram SDK has the launch data: it keeps them in
 * `sessionStorage`, while the ones HOMI read from the fragment itself (TMA-006) are gone with the document.
 */

import type { Locale } from "@homi/config";

import { LOCALE_COOKIE } from "@/i18n/routing";
import { delivered } from "@/lib/analytics/journal";
import { launchMark } from "@/lib/deeplinks/launch";
import { webApp } from "@/lib/telegram/sdk";

/** Where the last load is kept for the tab's session: its time and its address. */
export const LOCALE_LOAD_KEY = "homi-locale-load";
/** The least time between two loads of the same address: an address that comes back wrong never loops. */
export const LOCALE_LOAD_GAP_MS = 10_000;
/** The most the load waits for the journal, whose events of this launch the next document does not send again. */
export const JOURNAL_WAIT_MS = 500;
/** Says to the new document that the launch goes on in it: the mark of that launch, read once. */
export const LAUNCH_GOES_ON_KEY = "homi-launch-goes-on";

function sessionStore(): Storage | null {
  try {
    return typeof window === "undefined" ? null : window.sessionStorage;
  } catch {
    return null;
  }
}

/**
 * Whether `href` may be loaded at `now`: not when it was loaded less than `LOCALE_LOAD_GAP_MS` ago. The load is written
 * down before the answer. No storage, or one that throws, refuses.
 */
export function claimLocaleLoad(href: string, now: number, storage: Pick<Storage, "getItem" | "setItem"> | null): boolean {
  if (storage === null) {
    return false;
  }
  try {
    const [time, ...address] = (storage.getItem(LOCALE_LOAD_KEY) ?? "").split(" ");
    const last = Number(time);
    if (address.join(" ") === href && last > 0 && now >= last && now - last < LOCALE_LOAD_GAP_MS) {
      return false;
    }
    storage.setItem(LOCALE_LOAD_KEY, `${now} ${href}`);
    return true;
  } catch {
    return false;
  }
}

/** A load was asked for: the page runs on until the journal is done and it unloads. */
let loading = false;

/** Stores the locale as next-intl's router does on a switch; a load, and an address put right, do not pass through it. */
export function storeLocale(locale: Locale): void {
  document.cookie = `${LOCALE_COOKIE}=${locale}; path=/; SameSite=Lax`;
}

/**
 * Replaces the document with the one of `path` (no locale segment) under `locale`, when that is allowed now, and
 * answers whether it is on its way out: the journal goes first, and an address left meanwhile is not loaded. Offline
 * there is no load: the WebView would show its own error page.
 */
export function loadInLocale(locale: Locale, path: string, load: (href: string) => void = (to) => window.location.replace(to)): boolean {
  if (loading) {
    return true;
  }
  const storage = sessionStore();
  const href = `/${locale}${path}`;
  if (navigator.onLine === false || !webApp()?.initData || !claimLocaleLoad(href, Date.now(), storage)) {
    return false;
  }
  loading = true;
  const from = window.location.href;
  void delivered(JOURNAL_WAIT_MS).then(() => {
    if (window.location.href !== from) {
      loading = false;
      return;
    }
    try {
      storage?.setItem(LAUNCH_GOES_ON_KEY, launchMark("locale"));
    } catch {
      // The journal then has the launch twice.
    }
    storeLocale(locale);
    load(href);
  });
  return true;
}

/**
 * Whether this document continues the launch of the one before it, which has told the journal of it. True once, and
 * never for another launch: a document that never came leaves its mark in the tab.
 */
export function takeLaunchGoesOn(): boolean {
  try {
    const storage = sessionStore();
    const goesOn = storage?.getItem(LAUNCH_GOES_ON_KEY) === launchMark("locale");
    storage?.removeItem(LAUNCH_GOES_ON_KEY);
    return goesOn;
  } catch {
    return false;
  }
}

/** Tests only. */
export function resetLocaleLoad(): void {
  loading = false;
}
