import { getLandingMessages } from "@homi/i18n";

import {
  LANDING_LANGUAGE_KEY,
  languageHref,
  readLandingLanguage,
  resolveLandingLanguage,
  shouldShowLanguageHint,
} from "../../lib/landing/langHint";
import { sitePaths } from "../../lib/links/site";

const hintId = "landing-language-hint";

// Only the fixed app paths, storage key and pure helpers enter this script.
export const languageBootScript = `{
  var readLanguage = (${readLandingLanguage.toString()});
  var resolveLanguage = (${resolveLandingLanguage.toString()});
  var shouldShowHint = (${shouldShowLanguageHint.toString()});
  var toLanguageHref = (${languageHref.toString()});
  var paths = location.pathname === ${JSON.stringify(sitePaths.privacy.ru)}
    ? ${JSON.stringify(sitePaths.privacy)} : ${JSON.stringify(sitePaths.home)};
  if (location.pathname === paths.ru) {
    var query = readLanguage(new URLSearchParams(location.search).get("lang"));
    var stored = null;
    try { stored = readLanguage(localStorage.getItem(${JSON.stringify(LANDING_LANGUAGE_KEY)})); } catch (error) {}
    var locale = resolveLanguage(query, null, stored);
    if (locale !== "ru") {
      var root = document.documentElement;
      var show = function () { root.style.visibility = ""; };
      root.style.visibility = "hidden";
      window.addEventListener("pageshow", function (event) { if (event.persisted) show(); });
      window.setTimeout(show, 3000);
      location.replace(toLanguageHref(paths[locale], location.search, location.hash));
    } else if (shouldShowHint(location.pathname, query, stored, navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language])) {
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

export function LangHint({ privacy = false }: { privacy?: boolean }) {
  return (
    <>
      {!privacy && <p id={hintId} className="landing-lang-hint" hidden suppressHydrationWarning>
        <a href={sitePaths.home.uz} lang="uz" hrefLang="uz" suppressHydrationWarning>
          {getLandingMessages("uz").lang.hint}
        </a>
        <span aria-hidden="true"> · </span>
        <a href={sitePaths.home.en} lang="en" hrefLang="en" suppressHydrationWarning>
          {getLandingMessages("en").lang.hint}
        </a>
      </p>}
      <script id="landing-language-boot" dangerouslySetInnerHTML={{ __html: languageBootScript }} />
    </>
  );
}
