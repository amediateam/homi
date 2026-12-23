import { storageGet, storageSet } from "@/lib/storage";

/** What brought the strip: the title row's heart, or a call or a message to the author. */
export type SharePromptSrc = "fav" | "contact";

const DAY_MS = 24 * 60 * 60 * 1000;
/** At least this long between two shows (BR-APP-133). */
export const SHARE_PROMPT_INTERVAL_MS = 3 * DAY_MS;
/** The silence after ×, after two shows in a row without an answer, and after a share from the title row. */
export const SHARE_PROMPT_QUIET_MS = 30 * DAY_MS;
/** So many shows in a row without an answer start the silence. */
const IGNORED_LIMIT = 2;
/** After so many × the strip never shows again. */
const CLOSED_LIMIT = 2;
/** How long the strip stays, in time on screen. */
export const SHARE_PROMPT_SHOW_MS: Record<SharePromptSrc, number> = { fav: 6_000, contact: 10_000 };

/**
 * `homi-share` (mirrored to DeviceStorage; legacy `kv-share` since `index-iUBzVnPW.js`): how often the strip
 * «Поделиться объявлением» may come back. One state for all listings; no listing number is stored.
 */
export interface SharePromptState {
  /** When the strip last showed (ms). */
  shown: number;
  /** Shows in a row without an answer. */
  ignored: number;
  /** How many times × closed it. */
  closed: number;
  /** No strip before this time (ms). */
  quietUntil: number;
}

const KEY = "homi-share";

/** A fresh default: what a missing or broken value reads as. */
export function emptySharePromptState(): SharePromptState {
  return { shown: 0, ignored: 0, closed: 0, quietUntil: 0 };
}

const time = (value: unknown): number => (typeof value === "number" && Number.isFinite(value) ? value : 0);
const count = (value: unknown): number => Math.max(0, Math.floor(time(value)));

/** The stored value; not JSON or not an object reads as the default, and so does each field of another type. */
function parse(raw: string | null): SharePromptState {
  if (raw === null) {
    return emptySharePromptState();
  }
  let value: unknown;
  try {
    value = JSON.parse(raw);
  } catch {
    return emptySharePromptState();
  }
  if (typeof value !== "object" || value === null) {
    return emptySharePromptState();
  }
  const { shown, ignored, closed, quietUntil } = value as Record<keyof SharePromptState, unknown>;
  return { shown: time(shown), ignored: count(ignored), closed: count(closed), quietUntil: time(quietUntil) };
}

/** The state of this launch when the store refuses writes, as `features/nudges/storage.ts`; `null` while it keeps them. */
let memory: SharePromptState | null = null;

export function readSharePromptState(): SharePromptState {
  const raw = storageGet(KEY);
  return raw === null && memory !== null ? memory : parse(raw);
}

/** Reads, changes and stores the state in one step. */
export function updateSharePromptState(change: (state: SharePromptState) => SharePromptState): void {
  const next = change(readSharePromptState());
  const raw = JSON.stringify(next);
  storageSet(KEY, raw);
  memory = storageGet(KEY) === raw ? null : next;
}

/** Forgets the in-memory state; tests only. */
export function resetSharePromptMemory(): void {
  memory = null;
}

export function maySharePromptShow(state: SharePromptState, now: number): boolean {
  return state.closed < CLOSED_LIMIT && now >= state.quietUntil && now - state.shown >= SHARE_PROMPT_INTERVAL_MS;
}

/** A show counts as ignored until it is answered; the second in a row starts the count anew and the silence. */
export function sharePromptShown(state: SharePromptState, now: number): SharePromptState {
  const ignored = state.ignored + 1;
  return ignored < IGNORED_LIMIT
    ? { ...state, shown: now, ignored }
    : { ...state, shown: now, ignored: 0, quietUntil: now + SHARE_PROMPT_QUIET_MS };
}

/** Shared from the strip: only the time of the last show is kept. */
export function sharePromptAccepted(state: SharePromptState): SharePromptState {
  return { ...emptySharePromptState(), shown: state.shown };
}

export function sharePromptClosed(state: SharePromptState, now: number): SharePromptState {
  return { ...state, ignored: 0, closed: state.closed + 1, quietUntil: now + SHARE_PROMPT_QUIET_MS };
}

/** Shared from the title row: the user knows the way, so the strip stays away for the silence. */
export function sharedFromHeader(state: SharePromptState, now: number): SharePromptState {
  return { ...state, quietUntil: now + SHARE_PROMPT_QUIET_MS };
}
