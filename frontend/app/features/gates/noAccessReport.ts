import type { AccessReason } from "@/lib/session/types";
import { tg } from "@/lib/telegram";

/**
 * The no-access screen's report (WP-90, BR-APP-122, DEC-118): its show and each of its buttons go to HOMI's action log
 * through `POST /bff/no-access` → `POST /api/v1/no-access`. A refused sign-in issues no token, so the body carries the
 * launch value (`tg.initData()`) for the API to verify; nothing is sent without one (outside Telegram). Fire-and-forget,
 * as legacy's `trackNoAccess`: `keepalive`, since a button opens a link or closes the app at once, and every failure is
 * swallowed. It does not go through `track()`: the journal stays closed on `denied` (WP-32).
 */

/** What happened on the screen, as the API names it. */
export type NoAccessAction = "shown" | "to_bot" | "back" | "post" | "support";

const PATH = "/bff/no-access";

/**
 * Sends one report. `reason` is the screen's (already brought to the six by `accessReason()`); `source` is the launch
 * source as it came (`parseLaunch(…).source`), also for `blocked` and `paused`, whose bot link drops it.
 */
export function reportNoAccess(action: NoAccessAction, reason: AccessReason, source: string | null): void {
  const initData = tg.initData();
  if (initData === "") {
    return;
  }
  const body = JSON.stringify({ init_data: initData, action, reason, source });
  try {
    void fetch(PATH, {
      method: "POST",
      keepalive: true,
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body,
    }).catch(() => undefined);
  } catch {
    // A fetch that throws at once (an engine without keepalive, a blocked request) changes nothing.
  }
}
