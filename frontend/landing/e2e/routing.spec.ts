import { getLandingMessages } from "@homi/i18n";
import brandWords from "@homi/i18n/brand-words.json";
import { expect, test } from "@homi/testing/playwright";

import { formatNumber } from "../lib/landing/format";
import { homes, metadataRoutes, missingPages, permanentRedirects } from "./addresses";

const forbidden = brandWords.patterns.map((pattern) => new RegExp(pattern, "iu"));

function assertBrandWords(html: string) {
  for (const pattern of forbidden) expect(html).not.toMatch(pattern);
}

for (const [path, locale] of homes) {
  test(`${path} is prerendered in ${locale} with live stub counts and landing head`, async ({ page, request, baseURL }) => {
    const api = new URL(process.env.API_URL ?? "https://api.homi.loc/api/v1");
    expect(["127.0.0.1", "localhost", "api.homi.loc", "[::1]"]).toContain(api.hostname);
    const liveResponse = await request.get(`${api.href.replace(/\/$/, "")}/landing/live`, {
      headers: { "Accept-Language": locale },
      maxRedirects: 0,
    });
    expect(liveResponse.status()).toBe(200);
    const live = await liveResponse.json();
    expect(live.meta.source).toBe("stub");
    const count = live.data.day >= 100 ? live.data.day : live.data.week;
    expect(count).toBeGreaterThanOrEqual(100);

    const response = await page.goto(`${path}?s=Insta_1`);
    expect(response?.status()).toBe(200);
    expect(response?.headers()["cache-control"]).toContain("s-maxage=60");
    expect(response?.headers()["cache-control"]).toContain("stale-while-revalidate=240");
    expect((await response!.allHeaders())["set-cookie"]).toBeUndefined();
    const html = await response!.text();
    expect(html).toContain(`<html lang="${locale}"`);
    const renderedCounts = [...html.matchAll(/<span data-live-count="">([^<]+)<\/span>/g)].map((match) => match[1]);
    expect(renderedCounts).toEqual(Array(2).fill(formatNumber(count, locale)));
    assertBrandWords(html);
    await expect(page.locator("[data-demo-marker]")).toHaveCount(2);

    const messages = getLandingMessages(locale);
    await expect(page).toHaveTitle(messages.meta.title);
    await expect(page.locator('link[rel="canonical"]')).toHaveAttribute("href", new URL(path, baseURL).href);
    await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute("content", "#0e0e10");
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", /noindex/);
    for (const name of ["ru", "uz", "en", "x-default"]) {
      await expect(page.locator(`link[rel="alternate"][hreflang="${name}"]`)).toHaveCount(1);
    }
    for (const size of ["32x32", "48x48", "96x96", "192x192"]) {
      await expect(page.locator(`link[rel="icon"][sizes="${size}"]`)).toHaveCount(1);
    }
    await expect(page.locator('meta[property="og:image"]')).toHaveAttribute("content", new URL(`/og-${locale}.jpg`, baseURL).href);
    await expect(page.locator("#landing-hero-cta")).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web_insta_1--v[a-z0-9]{10}$/);
    await expect(page.locator("#landing-final-cta")).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web_insta_1--v[a-z0-9]{10}$/);
    await expect(page.locator("#landing-final-qr")).toHaveAttribute("href", "https://t.me/homi_ci_bot");
    await expect(page.locator('a[href*="privacy"], a[href*="sdat-kvartiru"], a[href*="kvartira-ijaraga-berish"], a[href*="list-your-apartment"]')).toHaveCount(0);
    expect(await page.context().cookies()).toEqual([]);
  });
}

for (const [path, locale] of missingPages) {
  test(`${path} returns a localized HTML 404 in ${locale}`, async ({ page }) => {
    const answer = await page.goto(`${path}?s=tenant`);
    expect(answer?.status()).toBe(404);
    expect(answer?.request().redirectedFrom()).toBeNull();
    expect(answer?.headers()["content-type"]).toContain("text/html");
    expect((await answer!.allHeaders())["set-cookie"]).toBeUndefined();
    const html = await answer!.text();
    expect(html).toMatch(/<meta name="robots" content="noindex(?:,\s*follow)?"\s*\/?>/);
    assertBrandWords(html);

    const messages = getLandingMessages(locale);
    await expect(page.locator("html")).toHaveAttribute("lang", locale);
    await expect(page.getByRole("heading", { name: messages.errors.notFound })).toBeVisible();
    await expect(page.locator('meta[name="robots"][content*="follow"]').first()).toHaveAttribute("content", /noindex/);
    await expect(page.getByRole("link", { name: messages.errors.home })).toHaveAttribute("href", "/");
    await expect(page.getByRole("link", { name: messages.cta })).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\b/);
    expect(await page.context().cookies()).toEqual([]);
  });
}

for (const [path, target] of permanentRedirects) {
  test(`${path} permanently redirects to ${target} and keeps the query`, async ({ request, baseURL }) => {
    const query = "?s=tenant&utm_source=tg&key=1&key=2";
    const response = await request.get(path + query, { maxRedirects: 0 });
    expect(response.status()).toBe(308);
    expect(new URL(response.headers().location, baseURL).href).toBe(new URL(target + query, baseURL).href);
    expect(response.headers()["set-cookie"]).toBeUndefined();
  });
}

test("serves the non-production robots rules, Russian manifest and three sitemap entries", async ({ request, baseURL }) => {
  const [robots, sitemap, manifest] = await Promise.all(metadataRoutes.map((path) => request.get(path)));
  expect([robots.status(), sitemap.status(), manifest.status()]).toEqual([200, 200, 200]);
  expect(await robots.text()).toMatch(/Disallow: \/\r?\n/);
  const xml = await sitemap.text();
  expect([...xml.matchAll(/<loc>([^<]+)<\/loc>/g)].map((match) => match[1]))
    .toEqual(homes.map(([path]) => new URL(path, baseURL).href));
  expect(await manifest.json()).toMatchObject({ name: "HOMI", lang: "ru", start_url: "/" });
});

test("serves the text logo and the neutral fallback QR as local SVGs", async ({ request }) => {
  const logo = await request.get("/logo.svg");
  expect(logo.status()).toBe(200);
  expect(logo.headers()["content-type"]).toContain("image/svg+xml");
  expect(await logo.text()).toContain(">HOMI</text>");

  const qr = await request.get("/img/qr-placeholder.svg");
  expect(qr.status()).toBe(200);
  expect(qr.headers()["content-type"]).toContain("image/svg+xml");
  expect(await qr.text()).toContain(">placeholder</tspan>");
});
