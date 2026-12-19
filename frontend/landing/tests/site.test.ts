// @vitest-environment node
import { NextRequest } from "next/server";
import { expect, it, vi } from "vitest";

import { languageHref } from "../lib/landing/langHint";
import { sitePaths } from "../lib/links/site";
import { proxy } from "../proxy";

vi.mock("next-intl/middleware", () => ({ default: () => () => new Response("localized") }));

it.each([
  ["ru", "/", "/privacy/", "/sdat-kvartiru/"],
  ["uz", "/uz/", "/uz/privacy/", "/uz/kvartira-ijaraga-berish/"],
  ["en", "/en/", "/en/privacy/", "/en/list-your-apartment/"],
] as const)("uses the public root-relative paths for %s", (locale, home, privacy, owners) => {
  expect(sitePaths.home[locale]).toBe(home);
  expect(sitePaths.privacy[locale]).toBe(privacy);
  expect(sitePaths.owners[locale]).toBe(owners);
});

it("drops every s on an owner language change but keeps the rest of the query and hash", () => {
  const search = "?s=tenant&lang=ru&s=again&k=1&k=2";
  expect(languageHref(sitePaths.owners.en, search, "#main", true)).toBe("/en/list-your-apartment/?k=1&k=2#main");
  expect(languageHref(sitePaths.privacy.en, search, "#main")).toBe("/en/privacy/?s=tenant&s=again&k=1&k=2#main");
});

it.each([
  ["/privacy", "/privacy/", 308],
  ["/privacy.html?lang=uz&s=tenant&k=1&k=2", "/privacy/?lang=uz&s=tenant&k=1&k=2", 308],
  ["/ru/privacy/?s=tenant", "/privacy/?s=tenant&lang=ru", 308],
  ["/uz/privacy.html", "/uz/privacy/", 308],
  ["/en/privacy", "/en/privacy/", 308],
  ["/privacy/?lang=uz&s=web", "/uz/privacy/?s=web", 307],
  ["/en/privacy/?lang=ru", "/privacy/?lang=ru", 307],
  ["/uz/privacy/?lang=en", "/en/privacy/", 307],
] as const)("redirects %s to %s with status %i", (from, to, status) => {
  const origin = "https://landing.example.test";
  const response = proxy(new NextRequest(origin + from));
  expect(response.status).toBe(status);
  expect(response.headers.get("location")).toBe(origin + to);
});
