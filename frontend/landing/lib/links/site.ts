import type { Locale } from "@homi/config";

/** Root-relative public addresses, shared by server links, language navigation and the head. */
export const sitePaths = {
  home: { ru: "/", uz: "/uz/", en: "/en/" },
  privacy: { ru: "/privacy/", uz: "/uz/privacy/", en: "/en/privacy/" },
  owners: { ru: "/sdat-kvartiru/", uz: "/uz/kvartira-ijaraga-berish/", en: "/en/list-your-apartment/" },
} as const satisfies Record<string, Record<Locale, string>>;

export type SitePage = keyof typeof sitePaths;
