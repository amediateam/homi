import { afterEach, expect, it, vi } from "vitest";

afterEach(() => vi.unstubAllEnvs());

async function linksFor(origin: string | undefined) {
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", origin);
  vi.resetModules();
  return (await import("@/lib/brand")).brand.links;
}

it("links each language to the public owners and privacy pages without adding attribution", async () => {
  const links = await linksFor("https://landing.example:8443/");
  expect(links.owners).toEqual({
    ru: "https://landing.example:8443/sdat-kvartiru/",
    uz: "https://landing.example:8443/uz/kvartira-ijaraga-berish/",
    en: "https://landing.example:8443/en/list-your-apartment/",
  });
  expect(links.privacy).toEqual({
    ru: "https://landing.example:8443/privacy/",
    uz: "https://landing.example:8443/uz/privacy/",
    en: "https://landing.example:8443/en/privacy/",
  });
});

it.each(["https://localhost:3000", "https://127.0.0.1", "https://homi.loc"])(
  "accepts the local HTTPS landing origin %s",
  async (origin) => {
    const links = await linksFor(origin);
    expect(links.owners.ru).toBe(`${origin}/sdat-kvartiru/`);
    expect(links.privacy.uz).toBe(`${origin}/uz/privacy/`);
  },
);

it.each([
  undefined, "", "  ", "landing.example", "https:landing.example", "https:///landing.example",
  "http://localhost:3000", "http://127.0.0.1", "http://homi.loc", "http://landing.homi.loc:3000",
  "http://landing.example", "http://localhost.example", "http://127.0.0.2", "http://homi.loc.example",
  "https://example.test/.", "https://example.test/path", "https://example.test/?", "https://example.test/#main",
  "https://user:pass@example.test", "https://*.example.test", "https://example.test:65536", "ftp://localhost",
])("hides both sets of links for a missing or invalid site origin %j", async (origin) => {
  const links = await linksFor(origin);
  const hidden = { ru: null, uz: null, en: null };
  expect(links.owners).toEqual(hidden);
  expect(links.privacy).toEqual(hidden);
});
