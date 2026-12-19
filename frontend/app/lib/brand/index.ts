import { brand as sharedBrand, sitePaths, type Locale } from "@homi/config";

/** A link per locale; `null` hides the row that would show it. */
export type LocaleLink = Record<Locale, string | null>;

function landingOrigin(value: string | undefined): string | null {
  if (!value || !/^https?:\/\/[^/\\?#@\s*]+\/?$/i.test(value)) return null;
  try {
    const url = new URL(value);
    if (url.hostname.includes("*")) return null;
    const local = url.hostname === "localhost" || url.hostname === "127.0.0.1" || url.hostname.endsWith(".loc");
    return url.protocol === "https:" || local ? url.origin : null;
  } catch {
    return null;
  }
}

const siteOrigin = landingOrigin(process.env.NEXT_PUBLIC_SITE_URL);

function landingLinks(paths: Record<Locale, string>): LocaleLink {
  if (!siteOrigin) return { ru: null, uz: null, en: null };
  return { ru: siteOrigin + paths.ru, uz: siteOrigin + paths.uz, en: siteOrigin + paths.en };
}

/**
 * The brand layer (WP-20, DEC-40): the only place where HOMI's name, bot, links and artwork are spelled. The
 * interface is the legacy one; its brand words live here and in the `homi` layer of @homi/i18n, nowhere else.
 */
export const brand = {
  name: sharedBrand.name,
  /** The bot's username without `@`; empty hides every bot link. */
  botUsername: process.env.NEXT_PUBLIC_TELEGRAM_BOT_USERNAME ?? "",
  /** Client storage keys are `homi-*` (WP-21). */
  storagePrefix: "homi",
  links: {
    methodology: { ru: null, uz: null, en: null } satisfies LocaleLink as LocaleLink,
    instagram: {
      ru: sharedBrand.instagramUrl,
      uz: sharedBrand.instagramUrl,
      en: sharedBrand.instagramUrl,
    } satisfies LocaleLink,
    privacy: landingLinks(sitePaths.privacy),
    owners: landingLinks(sitePaths.owners),
  },
  /**
   * Neutral placeholders of the legacy sizes (mascots 120 px, `hooray` 132 px); the final artwork is a product-owner
   * input and replaces the files without a code change.
   */
  assets: {
    logo: "/brand/logo.svg",
    favicon: "/brand/favicon.svg",
    emptyMagnifier: "/brand/empty-magnifier.svg",
    emptyShrug: "/brand/empty-shrug.svg",
    hooray: "/brand/hooray.svg",
  },
} as const;
