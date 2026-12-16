import { describe, expect, it } from "vitest";

import {
  languageHref,
  readLandingLanguage,
  resolveLandingLanguage,
  shouldShowLanguageHint,
} from "../lib/landing/langHint";

describe("landing language order", () => {
  it("resolves query, prefix, stored choice and Russian default in order", () => {
    expect(resolveLandingLanguage("en", "uz", "ru")).toBe("en");
    expect(resolveLandingLanguage(null, "uz", "en")).toBe("uz");
    expect(resolveLandingLanguage(null, null, "en")).toBe("en");
    expect(resolveLandingLanguage(null, null, null)).toBe("ru");
    expect(resolveLandingLanguage(readLandingLanguage("xx"), "uz", "en")).toBe("uz");
  });
});

describe("root language hint", () => {
  it.each(["ru", "kk", "ky", "tg", "tk", "be"])("lets %s beat English", (locale) => {
    expect(shouldShowLanguageHint("/", null, null, ["en-GB", `${locale}-Latn`])).toBe(false);
  });

  it("selects the first Uzbek or Russian-family match, with English as fallback", () => {
    expect(shouldShowLanguageHint("/", null, null, ["en", "UZ-Latn", "ru"])).toBe(true);
    expect(shouldShowLanguageHint("/", null, null, ["en", "ru", "uz"])).toBe(false);
    expect(shouldShowLanguageHint("/", null, null, ["fr", "en-US"])).toBe(true);
    expect(shouldShowLanguageHint("/", null, null, ["fr"])).toBe(false);
    expect(shouldShowLanguageHint("/", null, null, [])).toBe(false);
  });

  it("only shows on the root when query and storage have no valid choice", () => {
    expect(shouldShowLanguageHint("/", readLandingLanguage("xx"), readLandingLanguage("xx"), ["uz"])).toBe(true);
    expect(shouldShowLanguageHint("/", "ru", null, ["uz"])).toBe(false);
    expect(shouldShowLanguageHint("/", null, "ru", ["uz"])).toBe(false);
    expect(shouldShowLanguageHint("/en/", null, null, ["uz"])).toBe(false);
  });

  it("keeps attribution, repeated query parameters and the fragment", () => {
    expect(languageHref("/uz/", "?lang=xx&s=Insta_1&utm_source=tg&k=one&k=two", "#main"))
      .toBe("/uz/?s=Insta_1&utm_source=tg&k=one&k=two#main");
    expect(languageHref("/", "?lang=ru", "#main")).toBe("/#main");
  });
});
