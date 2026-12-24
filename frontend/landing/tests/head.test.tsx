import { getLandingMessages } from "@homi/i18n";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, describe, expect, it, vi } from "vitest";

import manifest from "../app/manifest";
import { generateMetadata as uzOwnerHead } from "../app/[locale]/kvartira-ijaraga-berish/page";
import EnOwnersPage, { generateMetadata as enOwnerHead } from "../app/[locale]/list-your-apartment/page";
import { generateMetadata as ruOwnerHead } from "../app/[locale]/sdat-kvartiru/page";
import robots from "../app/robots";
import sitemap from "../app/sitemap";
import { JsonLd, organizationGraph, serializeJsonLd } from "../components/JsonLd";
import { getLandingBrand } from "../lib/brand";
import { getOwnerEnabled } from "../lib/landing-data";
import { landingMetadata, pageMetadata } from "../lib/seo/metadata";

vi.mock("next/cache", () => ({ cacheLife: vi.fn() }));
vi.mock("../lib/landing-data", () => ({ getOwnerEnabled: vi.fn() }));

afterEach(() => { cleanup(); vi.unstubAllEnvs(); });

const site = {
  name: "HOMI",
  siteUrl: "https://homi.uz",
  botUsername: "homi_ci_bot",
  llmVendor: null,
  transcriptionVendor: null,
  supportUsername: null,
  instagramUrl: null,
  profiles: [],
} satisfies ReturnType<typeof getLandingBrand>;

describe("landing head", () => {
  it.each([["ru", "/", "ru_RU"], ["uz", "/uz/", "uz_UZ"], ["en", "/en/", "en_US"]] as const)(
    "uses the catalogue, language alternates and the %s OG asset",
    (locale, path, ogLocale) => {
      const metadata = pageMetadata("home", locale, site);
      expect(metadata.title).toBe(getLandingMessages(locale).meta.title);
      expect(metadata.description).toBe(getLandingMessages(locale).meta.desc);
      expect(metadata.alternates).toEqual({
        canonical: path,
        languages: { ru: "/", uz: "/uz/", en: "/en/", "x-default": "/" },
      });
      expect(metadata.openGraph).toMatchObject({ url: path, locale: ogLocale, images: [`/og-${locale}.jpg`] });
      expect(metadata.twitter).toMatchObject({ card: "summary_large_image", images: [`/og-${locale}.jpg`] });
    },
  );

  it("uses the site origin as the metadata base and includes every size", () => {
    const metadata = landingMetadata(site);
    expect(String(metadata.metadataBase)).toBe("https://homi.uz/");
    expect(metadata.icons).toMatchObject({
      apple: "/apple-touch-icon.png",
      icon: expect.arrayContaining(["32x32", "48x48", "96x96", "192x192"].map((sizes) =>
        expect.objectContaining({ sizes }),
      )),
    });
    expect(metadata.manifest).toBe("/manifest.webmanifest");
  });

  it.each([
    ["ru", ruOwnerHead, "/sdat-kvartiru/"],
    ["uz", uzOwnerHead, "/uz/kvartira-ijaraga-berish/"],
    ["en", enOwnerHead, "/en/list-your-apartment/"],
  ] as const)("guards the %s owner route before emitting metadata", async (locale, head, canonical) => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    const props = { params: Promise.resolve({ locale }), searchParams: Promise.resolve({}) };
    const enabled = vi.mocked(getOwnerEnabled).mockClear().mockResolvedValue(false);
    await expect(head(props)).rejects.toThrow(/NEXT_HTTP_ERROR_FALLBACK;404/);
    expect(enabled).toHaveBeenCalledWith(locale);
    enabled.mockClear().mockResolvedValue(true);
    const mismatch = Promise.resolve({ locale: locale === "ru" ? "uz" : "ru" });
    await expect(head({ ...props, params: mismatch })).rejects.toThrow(/NEXT_HTTP_ERROR_FALLBACK;404/);
    expect(enabled).not.toHaveBeenCalled();
    await expect(head(props)).resolves.toMatchObject({ alternates: { canonical } });
  });

  it.each([
    ["privacy", "/privacy/", "/uz/privacy/", "/en/privacy/"],
    ["owners", "/sdat-kvartiru/", "/uz/kvartira-ijaraga-berish/", "/en/list-your-apartment/"],
  ] as const)("gives %s its own localized head and Russian default", (page, ru, uz, en) => {
    const paths = { ru, uz, en };
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", "staging");
    for (const locale of ["ru", "uz", "en"] as const) {
      const metadata = pageMetadata(page, locale, site);
      const copy = getLandingMessages(locale)[page].meta;
      expect(metadata.title).toBe(copy.title.replace("{brand}", site.name));
      expect(metadata.description).toBe(copy.desc.replace("{brand}", site.name));
      expect(metadata.alternates).toEqual({ canonical: paths[locale], languages: { ...paths, "x-default": ru } });
      expect(metadata.openGraph).toMatchObject({ url: paths[locale], images: [`/og-${locale}.jpg`] });
      expect(metadata.robots).toEqual({ index: false, follow: true });
    }
  });

  it.each([true, false])("lists only enabled pages on the production site (owners: %s)", async (enabled) => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", site.siteUrl);
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", "production");
    expect(robots()).toEqual({
      rules: { userAgent: "*", allow: "/" },
      sitemap: "https://homi.uz/sitemap.xml",
    });
    vi.mocked(getOwnerEnabled).mockResolvedValue(enabled);
    const paths = ["/", "/uz/", "/en/", "/privacy/", "/uz/privacy/", "/en/privacy/"];
    if (enabled) paths.push("/sdat-kvartiru/", "/uz/kvartira-ijaraga-berish/", "/en/list-your-apartment/");
    expect(await sitemap()).toEqual(paths.map((path) => ({ url: `https://homi.uz${path}` })));
    expect(pageMetadata("home", "ru", site).robots).toEqual({ index: true, follow: true });
  });

  it("omits a failed owner locale from the sitemap, alternates and both language controls", async () => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", site.siteUrl);
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", "production");
    vi.mocked(getOwnerEnabled).mockImplementation(async (locale) => locale !== "uz");
    const urls = (await sitemap()).map(({ url }) => new URL(url).pathname);
    expect(urls).toContain("/uz/privacy/");
    expect(urls).not.toContain("/uz/kvartira-ijaraga-berish/");
    expect(urls).toContain("/sdat-kvartiru/");
    expect(urls).toContain("/en/list-your-apartment/");

    const props = { params: Promise.resolve({ locale: "en" }), searchParams: Promise.resolve({}) };
    expect((await enOwnerHead(props)).alternates?.languages).toEqual({
      ru: "/sdat-kvartiru/", en: "/en/list-your-apartment/", "x-default": "/sdat-kvartiru/",
    });
    const messages = getLandingMessages("en");
    render(
      <NextIntlClientProvider locale="en" messages={messages}>
        {await EnOwnersPage(props)}
      </NextIntlClientProvider>,
    );
    const footer = screen.getByRole("group", { name: messages.lang.aria });
    expect(within(footer).getAllByRole("link").map((link) => [link.lang, link.getAttribute("href")])).toEqual([
      ["ru", "/sdat-kvartiru/"], ["en", "/en/list-your-apartment/"],
    ]);
    const trigger = screen.getByRole("button", { name: /EN —/ });
    fireEvent.keyDown(trigger, { key: "ArrowUp" });
    const items = screen.getAllByRole("menuitemradio");
    expect(items.map((item) => item.lang)).toEqual(["ru", "en"]);
    expect(document.activeElement).toBe(items[1]);
    fireEvent.keyDown(items[1], { key: "ArrowDown" });
    expect(document.activeElement).toBe(items[0]);
  });

  it("omits the Russian x-default when only the English owner page is available", async () => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.mocked(getOwnerEnabled).mockImplementation(async (locale) => locale === "en");
    const props = { params: Promise.resolve({ locale: "en" }), searchParams: Promise.resolve({}) };
    expect((await enOwnerHead(props)).alternates).toEqual({
      canonical: "/en/list-your-apartment/", languages: { en: "/en/list-your-apartment/" },
    });
  });

  it.each([
    ["staging", undefined],
    ["ci", site.siteUrl],
    [undefined, site.siteUrl],
    ["production", "https://staging.homi.uz"],
  ])("disallows indexing for environment %s with site URL %s", async (env, siteUrl) => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", siteUrl);
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", env);
    expect(robots()).toEqual({ rules: { userAgent: "*", disallow: "/" } });
    expect(await sitemap()).toEqual([]);
    expect(pageMetadata("home", "ru", getLandingBrand()).robots).toEqual({ index: false, follow: true });
  });

  it("serves a Russian manifest", () => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", site.siteUrl);
    expect(manifest()).toMatchObject({ name: "HOMI", lang: "ru", start_url: "/" });
  });
});

describe("landing JSON-LD", () => {
  it("includes the organization logo and website, with sameAs only for public profiles", () => {
    const graph = organizationGraph(site);
    expect(graph["@graph"][0]).toMatchObject({
      "@type": "Organization",
      logo: "https://homi.uz/logo-512.png",
    });
    expect(graph["@graph"][0]).not.toHaveProperty("sameAs");
    expect(graph["@graph"][1]).toMatchObject({
      "@type": "WebSite",
      publisher: { "@id": "https://homi.uz/#organization" },
    });
    const profiles = [
      { name: "Profile one", url: "https://example.com/one" },
      { name: "Profile two", url: "https://example.com/two" },
    ];
    expect(organizationGraph({ ...site, profiles })["@graph"][0]).toHaveProperty(
      "sameAs", profiles.map((profile) => profile.url),
    );
  });

  it("makes a closing script tag inert in the rendered document", () => {
    const malicious = { ...site, name: "</script><script>broken</script>" };
    const graph = organizationGraph(malicious);
    const payload = serializeJsonLd(graph);
    expect(payload).toContain("\\u003c/script>");
    expect(payload).not.toContain("<");
    expect(JSON.parse(payload)).toEqual(graph);

    const html = renderToStaticMarkup(<JsonLd site={malicious} />);
    expect(html.match(/<\/script>/g)).toHaveLength(1);
  });
});
