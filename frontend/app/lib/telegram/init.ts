import { applyGraphicsMode } from "@/lib/graphics";

import { supportsFeature } from "./gates";
import { announceSdk, attempt, safeCallback, webApp } from "./sdk";
import { watchTheme } from "./theme";
import type { TgWebApp } from "./types";

/** TMA-016: fullscreen is requested on these platforms only. */
export const FULLSCREEN_PLATFORMS: readonly string[] = ["ios", "android", "android_x"];

const initialised = new WeakSet<TgWebApp>();

function syncFullscreen(app: TgWebApp | null): void {
  document.documentElement.classList.toggle("fullscreen", app?.isFullscreen === true);
}

/**
 * Everything the boot script and this layer keep on `<html>` — lite graphics, the fullscreen class, the theme and its
 * watch — from the values of this moment.
 */
function applyDocumentAttributes(): void {
  applyGraphicsMode();
  syncFullscreen(webApp());
  watchTheme();
}

/** Writes a CSS variable of the SDK where it is missing. */
function fillSdkVariable(name: string, value: string): void {
  const { style } = document.documentElement;
  if (style.getPropertyValue(name) === "") {
    style.setProperty(name, value);
  }
}

/**
 * After a locale switch, which renders `<html>` anew with the server's attributes only (KI-44; `LocaleGuard`). The
 * SDK writes its own variables there too, on its events only, so the ones the styles read — the safe areas and the
 * theme colours — are taken from its object until the next event; first, because the header colour of the theme is
 * read from them.
 */
export function restoreDocumentAttributes(): void {
  const app = webApp();
  for (const side of ["top", "bottom", "left", "right"] as const) {
    const safe = app?.safeAreaInset?.[side];
    const content = app?.contentSafeAreaInset?.[side];
    if (typeof safe === "number") {
      fillSdkVariable(`--tg-safe-area-inset-${side}`, `${safe}px`);
    }
    if (typeof content === "number") {
      fillSdkVariable(`--tg-content-safe-area-inset-${side}`, `${content}px`);
    }
  }
  for (const [name, colour] of Object.entries(app?.themeParams ?? {})) {
    if (typeof colour === "string") {
      fillSdkVariable(`--tg-theme-${name.replaceAll("_", "-")}`, colour);
    }
  }
  applyDocumentAttributes();
}

/**
 * Starts the SDK once per SDK object (TMA-014 … TMA-016, TMA-019): `ready()` and `expand()`, vertical swipes off
 * from 7.7, fullscreen on mobile from 8.0 with `html.fullscreen` following `isFullscreen`, then the theme. A late SDK is a new object, so it
 * is started again (TMA-004). Outside Telegram it does nothing.
 */
export function initTelegramApp(): void {
  const app = webApp();
  if (app === null || initialised.has(app)) {
    return;
  }
  initialised.add(app);
  attempt(() => app.ready?.());
  attempt(() => app.expand?.());
  if (supportsFeature(app.version, "verticalSwipes")) {
    attempt(() => app.disableVerticalSwipes?.());
  }
  if (supportsFeature(app.version, "fullscreen") && FULLSCREEN_PLATFORMS.includes(app.platform ?? "")) {
    attempt(() => app.requestFullscreen?.());
  }
  applyDocumentAttributes();
  attempt(() => app.onEvent?.("fullscreenChanged", safeCallback(() => syncFullscreen(app))));
  announceSdk();
}
