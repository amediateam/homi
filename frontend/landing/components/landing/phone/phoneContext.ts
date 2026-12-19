import type { Locale } from "@homi/config";
import { createContext, type Dispatch, use, useEffect, useReducer, useRef, useState } from "react";

import type { Words } from "../../../lib/landing/market";
import { type PhoneAction, phoneReducer, type PhoneView, scriptedView, startView } from "../../../lib/landing/phoneView";
import type { Scene } from "../../../lib/motion/scene";

/** The phone and the hint beside it follow the same view, including changes made inside the phone. */
export function useStoryPhone(scene: Scene | null, live: boolean, plays: number) {
  const [own, dispatch] = useReducer(phoneReducer, startView);
  const [entered, setEntered] = useState<string | null>(null);
  const [touched, setTouched] = useState(false);
  const opener = useRef<HTMLElement | null>(null);
  const sheetElement = useRef<HTMLDivElement>(null);

  const step = scene?.step;
  const entry = live ? `${step} ${plays}` : null;
  if (entry !== entered) {
    setEntered(entry);
    if (entry === null) setTouched(true);
    else if (step === "feed" || step === "filters" || step === "map") dispatch({ type: "enter", step });
  }

  const view = live ? own : scriptedView(scene);
  // Each live opening takes focus, even when the visitor replays the same step.
  useEffect(() => {
    if (!live) {
      opener.current = null;
    } else if (view.sheet) {
      sheetElement.current?.focus({ preventScroll: true });
    } else if (opener.current) {
      opener.current.focus({ preventScroll: true });
      opener.current = null;
    }
  }, [live, view.sheet, plays]);

  return {
    view,
    dispatch,
    sheetElement,
    rememberOpener(button: HTMLElement | null) {
      opener.current = button;
    },
    stopFinger: touched ? undefined : () => setTouched(true),
  };
}

type Phone = {
  locale: Locale;
  words: Words;
  botUsername: string;
  view: PhoneView;
  /** The visitor controls the phone; else it is a picture of the show. */
  live: boolean;
  dispatch: Dispatch<PhoneAction>;
};

export const PhoneContext = createContext<Phone | null>(null);

export function usePhone(): Phone {
  const phone = use(PhoneContext);
  if (!phone) throw new Error("The phone's parts are drawn inside PhoneDemo");
  return phone;
}
