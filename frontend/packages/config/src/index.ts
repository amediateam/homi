/**
 * Shared, environment-independent product constants (ADR-0006, docs/infrastructure/environments.md).
 * Environment-specific values come from NEXT_PUBLIC_* variables in each app, never from here.
 */

export { brand, type BrandProfile } from "./brand";

export const locales = ["ru", "uz", "en"] as const;
export type Locale = (typeof locales)[number];
export const defaultLocale: Locale = "ru";

/** Public landing paths used by both the site and the Mini App. */
export const sitePaths = {
  home: { ru: "/", uz: "/uz/", en: "/en/" },
  privacy: { ru: "/privacy/", uz: "/uz/privacy/", en: "/en/privacy/" },
  owners: { ru: "/sdat-kvartiru/", uz: "/uz/kvartira-ijaraga-berish/", en: "/en/list-your-apartment/" },
} as const satisfies Record<string, Record<Locale, string>>;

export const currencies = ["UZS", "USD"] as const;
export type Currency = (typeof currencies)[number];
/** As `config/settings.php` of the backend (ADR-0006, amended on 2026-12-24). */
export const defaultCurrency: Currency = "USD";

/** Display time zone; the API stores and returns UTC. */
export const displayTimeZone = "Asia/Tashkent";

export const apiVersion = "v1";

export function isLocale(value: string): value is Locale {
  return (locales as readonly string[]).includes(value);
}
