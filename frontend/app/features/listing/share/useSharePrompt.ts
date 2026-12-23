"use client";

import { useEffect, useLayoutEffect, useRef, useState } from "react";

import { usePathname } from "@/i18n/navigation";
import { track } from "@/lib/analytics/events";
import { matchRoute } from "@/lib/navigation/routes";
import { tg } from "@/lib/telegram";
import { currentToast } from "@/lib/ui/toast";

import {
  maySharePromptShow,
  readSharePromptState,
  sharedFromHeader,
  SHARE_PROMPT_SHOW_MS,
  sharePromptAccepted,
  sharePromptClosed,
  sharePromptShown,
  type SharePromptSrc,
  updateSharePromptState,
} from "./sharePrompt";
import type { ShareSrc } from "./useShareListing";

export interface SharePromptOptions {
  /** `useShareListing`'s: without a share link there is nothing to offer. */
  shareable: boolean;
  /** Answers whether the tap was taken (`useShareListing`). */
  share: (src: ShareSrc) => boolean;
  /**
   * The user's own listing never gets the strip; `null` while that is not known, and in the screen's fallback instance.
   * Nothing is offered then: the resolved instance replaces the fallback, and the strip with it (WP-93 L14).
   */
  mine: boolean | null;
}

export interface SharePromptControl {
  /** Why the strip shows now; `null` while it does not. */
  prompt: SharePromptSrc | null;
  /** The title row's heart changed; `restored` when a failed save put it back. */
  onFavorite: (on: boolean, restored: boolean) => void;
  /** A call or a chat with the author opened. */
  onContacted: () => void;
  /** «Поделиться» of the title row. */
  onHeaderShare: () => void;
  /** «Поделиться объявлением» of the strip. */
  onShare: () => void;
  /** × of the strip. */
  onClose: () => void;
}

/**
 * The strip «Поделиться объявлением» of one listing (WP-93, BR-APP-133, BR-APP-134; legacy `useSharePrompt` since
 * `index-iUBzVnPW.js`). It is offered after the heart is turned on and after a contact opened, and shows when
 * `sharePrompt.ts` allows it, the listing itself is on screen (no sheet or other child route over it) and no toast
 * is. All of that is checked before the state is written, so a strip nobody could see is never counted.
 *
 * It hides itself after its time on screen: the timer stops while the document is hidden — «Позвонить» leaves the
 * app — and starts anew on the return. A listing hidden with its cached route loses the strip, without an event.
 */
export function useSharePrompt(number: number, { shareable, share, mine }: SharePromptOptions): SharePromptControl {
  const pathname = usePathname();
  const [prompt, setPrompt] = useState<SharePromptSrc | null>(null);
  const at = matchRoute(pathname);
  const free = shareable && mine === false && prompt === null && at.route === "listing" && at.number === String(number) && at.child === null;
  // A contact opens seconds after its tap, so the offer reads the latest render, not the tap's; `false` once hidden.
  const mayOffer = useRef(false);
  useLayoutEffect(() => {
    mayOffer.current = free;
    return () => {
      mayOffer.current = false;
    };
  }, [free]);
  useLayoutEffect(() => () => setPrompt(null), []);

  useEffect(() => {
    if (prompt === null) {
      return undefined;
    }
    let timer: ReturnType<typeof setTimeout> | undefined;
    const restart = () => {
      clearTimeout(timer);
      if (document.visibilityState !== "hidden") {
        timer = setTimeout(() => {
          track("share_prompt_expired", { listing_id: number, src: prompt });
          setPrompt(null);
        }, SHARE_PROMPT_SHOW_MS[prompt]);
      }
    };
    restart();
    document.addEventListener("visibilitychange", restart);
    return () => {
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", restart);
    };
  }, [number, prompt]);

  const offer = (src: SharePromptSrc) => {
    const now = Date.now();
    if (!mayOffer.current || currentToast("app") !== null || !maySharePromptShow(readSharePromptState(), now)) {
      return;
    }
    mayOffer.current = false;
    updateSharePromptState((state) => sharePromptShown(state, now));
    setPrompt(src);
    track("share_prompt_shown", { listing_id: number, src });
  };

  return {
    prompt,
    onFavorite: (on, restored) => {
      if (!on) {
        setPrompt((shown) => (shown === "fav" ? null : shown));
      } else if (!restored) {
        offer("fav");
      }
    },
    onContacted: () => offer("contact"),
    onHeaderShare: () => {
      if (share("header")) {
        updateSharePromptState((state) => sharedFromHeader(state, Date.now()));
        setPrompt(null);
      }
    },
    onShare: () => {
      if (prompt !== null && share(prompt)) {
        updateSharePromptState(sharePromptAccepted);
        setPrompt(null);
      }
    },
    onClose: () => {
      if (prompt === null) {
        return;
      }
      tg.haptic.impact("light");
      track("share_prompt_closed", { listing_id: number, src: prompt });
      updateSharePromptState((state) => sharePromptClosed(state, Date.now()));
      setPrompt(null);
    },
  };
}
