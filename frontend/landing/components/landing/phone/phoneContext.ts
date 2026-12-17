import type { Locale } from "@homi/config";
import { createContext, type Dispatch, use } from "react";

import type { Words } from "../../../lib/landing/market";
import type { PhoneAction, PhoneView } from "../../../lib/landing/phoneView";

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
