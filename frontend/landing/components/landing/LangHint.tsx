import { getLandingMessages } from "@homi/i18n";

import { homePaths } from "../../i18n/routing";
import {
  LANDING_LANGUAGE_KEY,
  languageHref,
  readLandingLanguage,
  resolveLandingLanguage,
  shouldShowLanguageHint,
} from "../../lib/landing/langHint";

const hintId = "landing-language-hint";

// Only the fixed app paths, storage key and pure helpers enter this script.
export const languageBootScript = `{
  const readLanguage = (${readLandingLanguage.toString()});
  const resolveLanguage = (${resolveLandingLanguage.toString()});
  const shouldShowHint = (${shouldShowLanguageHint.toString()});
  const toLanguageHref = (${languageHref.toString()});
  if (location.pathname === "/") {
    const query = readLanguage(new URLSearchParams(location.search).get("lang"));
    let stored = null;
    try { stored = readLanguage(localStorage.getItem(${JSON.stringify(LANDING_LANGUAGE_KEY)})); } catch {}
    const locale = resolveLanguage(query, null, stored);
    if (locale !== "ru") {
      const paths = ${JSON.stringify(homePaths)};
      location.replace(toLanguageHref(paths[locale], location.search, location.hash));
    } else if (shouldShowHint("/", query, stored, navigator.languages?.length ? navigator.languages : [navigator.language])) {
      const hint = document.getElementById(${JSON.stringify(hintId)});
      if (hint) {
        for (const link of hint.querySelectorAll("a")) {
          link.href = toLanguageHref(link.pathname, location.search, location.hash);
        }
        hint.hidden = false;
      }
    }
  }
}`;

export function LangHint() {
  return (
    <>
      <p id={hintId} className="landing-lang-hint" hidden suppressHydrationWarning>
        <a href={homePaths.uz} lang="uz" hrefLang="uz" suppressHydrationWarning>
          {getLandingMessages("uz").lang.hint}
        </a>
        <span aria-hidden="true"> · </span>
        <a href={homePaths.en} lang="en" hrefLang="en" suppressHydrationWarning>
          {getLandingMessages("en").lang.hint}
        </a>
      </p>
      <script id="landing-language-boot" dangerouslySetInnerHTML={{ __html: languageBootScript }} />
    </>
  );
}
