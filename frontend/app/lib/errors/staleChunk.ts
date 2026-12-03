/**
 * A Mini App left open over a deploy asks for a lazy chunk of its old build, which the new one no longer serves
 * (WP-90, row 62 of `baseline.md`): the page reloads once instead of showing the crash screen, and not again within a
 * minute, so a chunk that is really missing never loops. A navigation of the old build already becomes a full reload
 * through `NEXT_DEPLOYMENT_ID`, set per deploy at the build (Next reads it from the environment; nothing in
 * `next.config.ts`); this covers a lazy part loaded without a navigation. Imports nothing: `global.ts` stays light.
 */

/** Where the time of the last reload is kept for the tab's session. */
export const STALE_RELOAD_KEY = "homi-stale-reload";
/** The least time between two reloads. */
export const STALE_RELOAD_GAP_MS = 60_000;

/** Turbopack's browser runtime (Next 16.5): `Error("Failed to load chunk <path> from module …")`, named `ChunkLoadError`. */
const TURBOPACK_MESSAGE = /^Failed to load chunk /;

/** Whether `value` is the failure of a chunk that did not load (the shape of Next 16.5 with Turbopack). */
export function isChunkLoadError(value: unknown): boolean {
  if (typeof value !== "object" || value === null) {
    return false;
  }
  const { name, message } = value as { name?: unknown; message?: unknown };
  return name === "ChunkLoadError" || (typeof message === "string" && TURBOPACK_MESSAGE.test(message));
}

/**
 * Whether a reload is allowed at `now`: none in `storage` yet, or the last one `STALE_RELOAD_GAP_MS` or more ago (or
 * in the future: the clock moved). The time is written before the answer. No storage, or one that throws on read or
 * write, refuses: without the record a reload could repeat forever.
 */
export function claimStaleReload(now: number, storage: Pick<Storage, "getItem" | "setItem"> | null | undefined): boolean {
  if (storage === null || storage === undefined) {
    return false;
  }
  try {
    const last = Number(storage.getItem(STALE_RELOAD_KEY));
    if (Number.isFinite(last) && last > 0 && now >= last && now - last < STALE_RELOAD_GAP_MS) {
      return false;
    }
    storage.setItem(STALE_RELOAD_KEY, String(now));
    return true;
  } catch {
    return false;
  }
}

function sessionStore(): Storage | null {
  try {
    return typeof window === "undefined" ? null : window.sessionStorage;
  } catch {
    return null;
  }
}

/** A reload was asked for: the page runs on until it unloads, and a later failure is part of the same reload. */
let reloading = false;

/** Whether the browser says it is offline: a chunk that failed then is the network's, not a deploy's. */
function offline(): boolean {
  return typeof navigator !== "undefined" && navigator.onLine === false;
}

/**
 * Reloads the page for a chunk that did not load, when a reload is allowed now, and answers whether it did: the
 * caller then reports nothing. Offline it does not reload (the WebView would show its own error page and the state
 * would be lost): the failure goes on as built, to the crash screen and its «Обновить». Once a reload was asked for,
 * every later chunk failure answers `true` too, so nothing reports or shows a crash in the moments before the unload.
 * Called where errors arrive — the window handlers of `global.ts`, `useRenderReport` of the two error boundaries and
 * `MapViewBoundary`.
 */
export function reloadOnStaleChunk(error: unknown, reload: () => void = () => location.reload()): boolean {
  if (!isChunkLoadError(error)) {
    return false;
  }
  if (reloading) {
    return true;
  }
  if (offline() || !claimStaleReload(Date.now(), sessionStore())) {
    return false;
  }
  reloading = true;
  reload();
  return true;
}

/** Tests only. */
export function resetStaleReload(): void {
  reloading = false;
}
