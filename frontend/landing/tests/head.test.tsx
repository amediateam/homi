import { getLandingMessages } from "@homi/i18n";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, describe, expect, it, vi } from "vitest";

import manifest from "../app/manifest";
import robots from "../app/robots";
import sitemap from "../app/sitemap";
import { JsonLd, organizationGraph, serializeJsonLd } from "../components/JsonLd";
import { getLandingBrand } from "../lib/brand";
import { homeMetadata, landingMetadata } from "../lib/seo/metadata";

afterEach(() => { vi.unstubAllEnvs(); });

const site = {
  name: "HOMI",
  siteUrl: "https://homi.uz",
  botUsername: "homi_ci_bot",
  supportUsername: null,
  instagramUrl: null,
  profiles: [],
} satisfies ReturnType<typeof getLandingBrand>;

describe("landing head", () => {
  it.each([["ru", "/", "ru_RU"], ["uz", "/uz/", "uz_UZ"], ["en", "/en/", "en_US"]] as const)(
    "uses the catalogue, language alternates and the %s OG asset",
    (locale, path, ogLocale) => {
      const metadata = homeMetadata(locale, { ...site, siteUrl: "https://homi.uz/?s=campaign" });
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

  it("uses a query-free metadata base and includes every size", () => {
    const metadata = landingMetadata({ ...site, siteUrl: "https://homi.uz/?s=campaign" });
    expect(String(metadata.metadataBase)).toBe("https://homi.uz/");
    expect(metadata.icons).toMatchObject({
      apple: "/apple-touch-icon.png",
      icon: expect.arrayContaining(["32x32", "48x48", "96x96", "192x192"].map((sizes) =>
        expect.objectContaining({ sizes }),
      )),
    });
    expect(metadata.manifest).toBe("/manifest.webmanifest");
  });

  it("allows indexing only on the production site and keeps the A2 sitemap and Russian manifest", () => {
    vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", site.botUsername);
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", site.siteUrl);
    expect(robots()).toEqual({
      rules: { userAgent: "*", allow: "/" },
      sitemap: "https://homi.uz/sitemap.xml",
    });
    expect(sitemap()).toEqual(["/", "/uz/", "/en/"].map((path) => ({ url: `https://homi.uz${path}` })));
    expect(manifest()).toMatchObject({ name: "HOMI", lang: "ru", start_url: "/" });
    expect(homeMetadata("ru", site).robots).toEqual({ index: true, follow: true });

    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://staging.homi.uz");
    expect(robots()).toEqual({ rules: { userAgent: "*", disallow: "/" } });
    expect(homeMetadata("ru", getLandingBrand()).robots).toEqual({ index: false, follow: true });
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
