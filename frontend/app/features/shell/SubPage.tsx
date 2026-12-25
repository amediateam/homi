"use client";

import { cn, SubPageFrame, type SubPageFrameProps } from "@homi/ui";
import { useRef } from "react";

import { useBack } from "@/lib/navigation/useBack";
import { tg } from "@/lib/telegram";
import { useBottomMark } from "@/lib/ui/shellState";

import { FallbackClose } from "./FallbackClose";
import { useCoveringLayer, useLayerFocus } from "./useCoveringLayer";

export type SubPageProps = Omit<SubPageFrameProps, "rootRef" | "back" | "onBack" | "swipeBack" | "onSwipeStart" | "onSwipeCommit">;

/**
 * A settings sub-page (WP-23, SCR-033 … SCR-039; WP-31 wraps each one): `SubPageFrame` of `@homi/ui` closed through
 * `back()` of `useBack()`. Telegram's BackButton calls it through `TelegramButtons`; the swipe back here calls it
 * once the page has slid out, after a light impact on the release that closes it (TMA-025). The swipe is touch only
 * and off on Android (`tg.isAndroid()`, the User-Agent check of TMA-041). The settings screen stays mounted below as
 * the layout, also on a direct load, whose Back goes to `/settings` (`parentOf`). Title, hint and `bare` pass through.
 * While it is mounted the app's toast sits 16 px above the bottom inset (`useBottomMark`, SCR-042). While the
 * Telegram SDK is absent the header's `back` slot holds the fallback cross, which closes as Back does (WP-36, TMA-047).
 * What lies below is inert while it covers it, and the page takes the focus and gives it back (`useCoveringLayer`,
 * `useLayerFocus`, KI-41).
 */
export function SubPage({ className, ...props }: SubPageProps) {
  const { back } = useBack();
  const root = useRef<HTMLElement>(null);
  useBottomMark("subpage");
  useCoveringLayer(root);
  useLayerFocus(root);

  return (
    <SubPageFrame
      {...props}
      rootRef={root}
      tabIndex={-1}
      className={cn("outline-none", className)}
      back={<FallbackClose onClose={back} />}
      onBack={back}
      swipeBack={!tg.isAndroid()}
      onSwipeCommit={() => tg.haptic.impact()}
    />
  );
}
