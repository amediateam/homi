import type { Locale } from "@homi/config";

export const LANDING_LANGUAGE_KEY = "homi-landing-lang";

export function readLandingLanguage(value: string | null): Locale | null {
  return value === "ru" || value === "uz" || value === "en" ? value : null;
}

export function resolveLandingLanguage(query: Locale | null, prefix: Locale | null, stored: Locale | null): Locale {
  return query ?? prefix ?? stored ?? "ru";
}

// Keep this function self-contained. Its source is also used by the parser-time script.
export function shouldShowLanguageHint(
  pathname: string,
  query: Locale | null,
  stored: Locale | null,
  languages: readonly string[],
): boolean {
  if (pathname !== "/" || query || stored) return false;

  let english = false;
  for (const language of languages) {
    const base = language.toLowerCase().split("-")[0];
    if (base === "uz") return true;
    if (["ru", "kk", "ky", "tg", "tk", "be"].includes(base)) return false;
    if (base === "en") english = true;
  }
  return english;
}

export function languageHref(pathname: string, search: string, hash: string): string {
  const params = new URLSearchParams(search);
  params.delete("lang");
  const query = params.toString();
  return pathname + (query ? "?" + query : "") + hash;
}
