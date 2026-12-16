import { defaultLocale, locales, type Locale } from "@homi/config";
import { defineRouting } from "next-intl/routing";

export const routing = defineRouting({
  locales,
  defaultLocale,
  localePrefix: "as-needed",
  localeDetection: false,
  localeCookie: false,
  alternateLinks: false,
});

export const homePaths = { ru: "/", uz: "/uz/", en: "/en/" } as const satisfies Record<Locale, string>;
