import type { Locale } from "@homi/config";

import { noAccessStartUrl, supportUrl } from "@/lib/deeplinks/build";
import type { Launch } from "@/lib/deeplinks/parse";
import { accessReason, type AccessReason } from "@/lib/session/types";

/**
 * What the no-access screen offers (WP-23, SCR-003, D-S-4). The reason whitelist is the session's (`accessReason()`
 * of `lib/session/types.ts`) and the links are WP-21's: the post address its launch parser built and the builders of
 * `lib/deeplinks/build.ts`, so nothing is parsed or spelled here. Pure.
 */

/** One large button of the screen; the screen picks its label, haptic and report by `action`. */
export type NoAccessRow =
  | { action: "post"; url: string }
  | { action: "toBot"; url: string }
  | { action: "back" }
  | { action: "support"; url: string };

export interface NoAccessInput {
  /** The session's refusal; anything but the six reasons reads as `private`. */
  reason: unknown;
  /** An automatic re-check is scheduled or running (`useBootRetryState().checking`). */
  checking: boolean;
  /** `parseLaunch(tg.initData(), location.search)`. */
  launch: Pick<Launch, "source" | "listingNumber" | "postUrl">;
  /** The support account of the reference data; `null` while it is unknown. */
  supportUsername: string | null;
  /** The address's locale: the SEO source of the bot link carries it (`noAccessStartUrl`). */
  locale: Locale;
}

export interface NoAccessView {
  reason: AccessReason;
  /** The checking line: while a re-check is pending, never for `blocked`. */
  checking: boolean;
  rows: NoAccessRow[];
}

/** The refusals whose bot link passes no source: the user cannot get in through the bot either. */
const NO_SOURCE: readonly AccessReason[] = ["blocked", "paused"];

/**
 * The main button: «Перейти в бота» with `?start=s_<source>[--l<number>]` when the launch is a listing link (an `l_…`
 * start parameter: the parser sets `source` for no other), the bot is known (`brand.botUsername`, which
 * `noAccessStartUrl` reads) and the reason is neither `blocked` nor `paused`; otherwise «Вернуться в бот», which
 * closes the app.
 */
export function mainRow(reason: AccessReason, launch: NoAccessInput["launch"], locale: Locale): NoAccessRow {
  const url =
    !NO_SOURCE.includes(reason) && launch.source !== null
      ? noAccessStartUrl(launch.source, launch.listingNumber ?? undefined, locale)
      : null;
  return url === null ? { action: "back" } : { action: "toBot", url };
}

/**
 * The screen of one refusal, in the order of legacy release `index-BWBs2Kjq` (WP-90, BR-APP-122): the main button
 * first, then «📢 Открыть пост в канале» only when the start parameter named a channel and a post
 * (`l_<id>-[seo-]<channel>-<post>`, TMA-011), then «Написать в поддержку» only when the reference data knows a support
 * account — while it does not the row is absent, and nothing waits for it.
 */
export function noAccessView({ reason, checking, launch, supportUsername, locale }: NoAccessInput): NoAccessView {
  const kind = accessReason(reason);
  const rows: NoAccessRow[] = [mainRow(kind, launch, locale)];
  if (launch.postUrl !== null) {
    rows.push({ action: "post", url: launch.postUrl });
  }
  const support = supportUsername === null ? null : supportUrl(supportUsername);
  if (support !== null) {
    rows.push({ action: "support", url: support });
  }
  return { reason: kind, checking: checking && kind !== "blocked", rows };
}
