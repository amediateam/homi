import type { Locale } from "@homi/config";

import homiEn from "../messages/homi-landing/en.json";
import homiRu from "../messages/homi-landing/ru.json";
import homiUz from "../messages/homi-landing/uz.json";
import landingEn from "../messages/landing/en.json";
import landingRu from "../messages/landing/ru.json";
import landingUz from "../messages/landing/uz.json";
import { mergeMessages } from "./messages";

export type LandingMessages = typeof landingRu & typeof homiRu;

const layers = {
  ru: [landingRu, homiRu],
  uz: [landingUz, homiUz],
  en: [landingEn, homiEn],
} as const;

const cache = new Map<Locale, LandingMessages>();

export function getLandingMessages(locale: Locale): LandingMessages {
  const cached = cache.get(locale);
  if (cached) return cached;

  const [base, override] = layers[locale];
  const messages = mergeMessages(base, override) as LandingMessages;
  cache.set(locale, messages);
  return messages;
}
