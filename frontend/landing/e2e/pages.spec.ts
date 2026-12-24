import { brand, locales, type Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import brandWords from "@homi/i18n/brand-words.json";
import { expect, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { homes, pages } from "./addresses";
import { hydrated } from "./hydration";

async function expectOwnerLinks(page: Page, locale: Locale, current: "home" | "owners" | "privacy") {
  const { top, foot } = getLandingMessages(locale);
  const tabs = page.getByRole("navigation", { name: top.tabs_aria });
  const home = homes.find(([, language]) => language === locale)![0];
  const rent = tabs.getByRole("link", { name: top.rent, exact: true });
  const list = tabs.getByRole("link", { name: top.rent_out, exact: true });
  await expect(rent).toHaveAttribute("href", home);
  await expect(list).toHaveAttribute("href", pages.owners[locale]);
  await expect(tabs.locator('[aria-current="page"]')).toHaveCount(current === "privacy" ? 0 : 1);
  if (current !== "privacy") await expect(current === "home" ? rent : list).toHaveAttribute("aria-current", "page");
  const column = page.getByRole("contentinfo").getByRole("navigation", { name: foot.owners._ });
  await expect(column.getByRole("link", { name: foot.owners.list })).toHaveAttribute("href", pages.owners[locale]);
}

for (const [home, locale] of homes) {
  const messages = getLandingMessages(locale);
  const ownerPath = pages.owners[locale];
  const privacyPath = pages.privacy[locale];

  for (const kind of ["privacy", "owners"] as const) {
    const paths = pages[kind];
    const path = paths[locale];
    const copy = messages[kind];
    test(`${path} has localized HTML, links and metadata`, async ({ page, baseURL }) => {
      const response = await page.goto(`${path}?s=tenant`);
      expect(response?.status()).toBe(200);
      expect(page.url()).toBe(new URL(`${path}?s=tenant`, baseURL).href);
      const html = await response!.text();
      expect(html).toContain(`<html lang="${locale}"`);
      expect(html).toContain(copy.title);
      for (const pattern of brandWords.patterns) expect(html).not.toMatch(new RegExp(pattern, "iu"));
      await expect(page.getByRole("heading", { level: 1 })).toHaveText(copy.title);
      await expect(page).toHaveTitle(copy.meta.title.replace("{brand}", brand.name));
      await expect(page.locator('meta[name="description"]')).toHaveAttribute("content", copy.meta.desc.replace("{brand}", brand.name));
      await expect(page.locator('link[rel="canonical"]')).toHaveAttribute("href", new URL(path, baseURL).href);
      for (const lang of [...locales, "x-default"] as const) {
        await expect(page.locator(`link[rel="alternate"][hreflang="${lang}"]`))
          .toHaveAttribute("href", new URL(paths[lang === "x-default" ? "ru" : lang], baseURL).href);
      }
      await expect(page.locator('meta[property="og:image"]')).toHaveAttribute("content", new URL(`/og-${locale}.jpg`, baseURL).href);
      await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", /noindex/);
      await expect(page.locator('script[type="application/ld+json"]')).toHaveCount(0);
      await expectOwnerLinks(page, locale, kind);
      const main = page.getByRole("main");
      if (kind === "owners") {
        await expect(main.getByRole("listitem")).toHaveCount(3);
        await expect(main.getByRole("link", { name: messages.owners.list, exact: true }))
          .toHaveAttribute("href", "https://t.me/homi_ci_bot?startapp=owner_new");
        await expect(main.getByRole("link", { name: messages.owners.bot, exact: true }))
          .toHaveAttribute("href", "https://t.me/homi_ci_bot?start=owner_new");
        await expect(main.getByRole("link", { name: messages.owners.privacy })).toHaveAttribute("href", privacyPath);
        await expect(page.locator('a[href*="tenant"]')).toHaveCount(0);
      } else {
        await expect(main.getByText(messages.privacy.purpose, { exact: true })).toBeVisible();
        await expect(main.getByText(messages.privacy.modelLog, { exact: true })).toBeVisible();
        await expect(main.getByRole("heading", { level: 2 })).toHaveCount(5);
        await expect(main.getByRole("link", { name: messages.privacy.home })).toHaveAttribute("href", home);
        await expect(page.locator("#landing-language-hint")).toHaveCount(0);
      }
    });

    test(`${path} switches languages within the same page from both menus`, async ({ page, baseURL }) => {
      const next = locales[(locales.indexOf(locale) + 1) % locales.length];
      const suffix = kind === "privacy" ? "?s=tenant&key=1#main" : "?key=1#main";
      await page.goto(`${path}?s=tenant&key=1#main`);
      const menu = page.getByRole("banner").getByRole("button", { name: new RegExp(`^${locale.toUpperCase()} —`) });
      await hydrated(menu);
      await menu.click();
      await page.getByRole("menuitemradio", { name: getLandingMessages(next).lang.name }).click();
      await expect(page).toHaveURL(new URL(paths[next] + suffix, baseURL).href);
      const back = page.getByRole("contentinfo").getByRole("link", { name: messages.lang.name });
      await hydrated(back);
      await back.click();
      await expect(page).toHaveURL(new URL(path + suffix, baseURL).href);
      expect(await page.context().cookies()).toEqual([]);
    });
  }

  test(`${home} links to the owner form page three times`, async ({ page }) => {
    const response = await page.goto(`${home}?s=tenant&utm_source=tg`);
    const html = await response!.text();
    expect(html.split(`href="${ownerPath}"`).length - 1).toBe(3);
    await expectOwnerLinks(page, locale, "home");
    await expect(page.getByRole("main").getByRole("link", { name: messages.own.cta, exact: true }))
      .toHaveAttribute("href", ownerPath);
  });

  // The reference switch is server configuration. The @owner-off build uses the second stub API.
  test(`@owner-off ${ownerPath} returns 404 and has no entry points`, async ({ page }) => {
    for (const path of [home, privacyPath]) {
      const response = await page.goto(path);
      expect(response?.status()).toBe(200);
      expect(await response!.text()).not.toContain(`href="${ownerPath}"`);
      await expect(page.getByRole("navigation", { name: messages.top.tabs_aria })).toHaveCount(0);
      await expect(page.getByRole("navigation", { name: messages.foot.owners._ })).toHaveCount(0);
      await expect(page.locator(`a[href^="${ownerPath}"]`)).toHaveCount(0);
    }
    const response = await page.goto(`${ownerPath}?s=tenant`);
    expect(response?.status()).toBe(404);
    expect(response?.request().redirectedFrom()).toBeNull();
    await expect(page.getByRole("heading", { name: messages.errors.notFound })).toBeVisible();
    await expect(page.getByRole("link", { name: messages.foot.privacy })).toHaveAttribute("href", privacyPath);
    await expect(page.locator('a[href*="owner_new"]')).toHaveCount(0);
  });
}

test("privacy.html keeps the query on the permanent redirect, then lang chooses the page", async ({ request, baseURL }) => {
  const response = await request.get("/privacy.html?lang=uz&s=campaign", { maxRedirects: 0 });
  expect(response.status()).toBe(308);
  expect(new URL(response.headers().location, baseURL).href).toBe(new URL("/privacy/?lang=uz&s=campaign", baseURL).href);
  const localized = await request.get("/privacy/?lang=uz&s=campaign", { maxRedirects: 0 });
  expect(localized.status()).toBe(307);
  expect(new URL(localized.headers().location, baseURL).href).toBe(new URL("/uz/privacy/?s=campaign", baseURL).href);
});

test("privacy ignores browser languages and follows a saved choice only on the unprefixed page", async ({ page }) => {
  await page.addInitScript(() => Object.defineProperty(navigator, "languages", { get: () => ["en-GB"] }));
  await page.goto("/privacy/");
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");
  await expect(page.locator("#landing-language-hint")).toHaveCount(0);
  await page.evaluate(() => localStorage.setItem("homi-landing-lang", "uz"));
  await page.goto("/privacy/?s=test#main", { waitUntil: "commit" });
  await expect(page).toHaveURL(/\/uz\/privacy\/\?s=test#main$/);
  await page.goto("/en/privacy/");
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
});
