import { brand as sharedBrand, type Locale } from "@homi/config";

/** A link per locale; `null` hides the row that would show it. */
export type LocaleLink = Record<Locale, string | null>;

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
  /** All `null` until the product owner supplies them. */
  links: {
    methodology: { ru: null, uz: null, en: null } satisfies LocaleLink as LocaleLink,
    instagram: {
      ru: sharedBrand.instagramUrl,
      uz: sharedBrand.instagramUrl,
      en: sharedBrand.instagramUrl,
    } satisfies LocaleLink,
    privacy: { ru: null, uz: null, en: null } satisfies LocaleLink as LocaleLink,
    /** The owners' landing page (WP-61; its content DEC-97): `null` until it is built, so the landlord block offers the bot link only (DEC-91). */
    owners: { ru: null, uz: null, en: null } satisfies LocaleLink as LocaleLink,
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
