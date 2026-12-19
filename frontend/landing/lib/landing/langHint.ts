import type { Locale } from "@homi/config";

export const LANDING_LANGUAGE_KEY = "homi-landing-lang";

export function readLandingLanguage(value: string | null): Locale | null {
  return value === "ru" || value === "uz" || value === "en" ? value : null;
}

export function resolveLandingLanguage(query: Locale | null, prefix: Locale | null, stored: Locale | null): Locale {
  return query || prefix || stored || "ru";
}

/* eslint-disable no-var -- The parser-time script embeds these helpers as ES5 source. */
export function shouldShowLanguageHint(
  pathname: string,
  query: Locale | null,
  stored: Locale | null,
  languages: readonly string[],
): boolean {
  if (pathname !== "/" || query || stored) return false;

  var english = false;
  for (var i = 0; i < languages.length; i++) {
    var base = languages[i].toLowerCase().split("-")[0];
    if (base === "uz") return true;
    if (["ru", "kk", "ky", "tg", "tk", "be"].indexOf(base) !== -1) return false;
    if (base === "en") english = true;
  }
  return english;
}

export function languageHref(pathname: string, search: string, hash: string, omitSource = false): string {
  var params = new URLSearchParams(search);
  params.delete("lang");
  if (omitSource) params.delete("s");
  var query = params.toString();
  return pathname + (query ? "?" + query : "") + hash;
}
/* eslint-enable no-var */
