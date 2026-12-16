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
  var readLanguage = (${readLandingLanguage.toString()});
  var resolveLanguage = (${resolveLandingLanguage.toString()});
  var shouldShowHint = (${shouldShowLanguageHint.toString()});
  var toLanguageHref = (${languageHref.toString()});
  if (location.pathname === "/") {
    var query = readLanguage(new URLSearchParams(location.search).get("lang"));
    var stored = null;
    try { stored = readLanguage(localStorage.getItem(${JSON.stringify(LANDING_LANGUAGE_KEY)})); } catch (error) {}
    var locale = resolveLanguage(query, null, stored);
    if (locale !== "ru") {
      var paths = ${JSON.stringify(homePaths)};
      var root = document.documentElement;
      var show = function () { root.style.visibility = ""; };
      root.style.visibility = "hidden";
      window.addEventListener("pageshow", function (event) { if (event.persisted) show(); });
      window.setTimeout(show, 3000);
      location.replace(toLanguageHref(paths[locale], location.search, location.hash));
    } else if (shouldShowHint("/", query, stored, navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language])) {
      var hint = document.getElementById(${JSON.stringify(hintId)});
      if (hint) {
        var links = hint.querySelectorAll("a");
        for (var i = 0; i < links.length; i++) {
          links[i].href = toLanguageHref(links[i].pathname, location.search, location.hash);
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
