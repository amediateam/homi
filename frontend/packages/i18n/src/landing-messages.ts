import type { Locale } from "@homi/config";

import homiEn from "../messages/homi-landing/en.json";
import homiRu from "../messages/homi-landing/ru.json";
import homiUz from "../messages/homi-landing/uz.json";
import landingEn from "../messages/landing/en.json";
import landingRu from "../messages/landing/ru.json";
import landingUz from "../messages/landing/uz.json";
import privacyEn from "../messages/privacy/en.json";
import privacyRu from "../messages/privacy/ru.json";
import privacyUz from "../messages/privacy/uz.json";
import { mergeMessages } from "./messages";

export type LandingMessages = typeof landingRu & typeof homiRu & { privacy: typeof privacyRu };

const layers = {
  ru: [landingRu, homiRu, privacyRu],
  uz: [landingUz, homiUz, privacyUz],
  en: [landingEn, homiEn, privacyEn],
} as const;

const cache = new Map<Locale, LandingMessages>();

export function getLandingMessages(locale: Locale): LandingMessages {
  const cached = cache.get(locale);
  if (cached) return cached;

  const [base, override, privacy] = layers[locale];
  const messages = { ...mergeMessages(base, override), privacy } as LandingMessages;
  cache.set(locale, messages);
  return messages;
}
