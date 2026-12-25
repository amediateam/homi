import { expect, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { hydrated } from "./hydration";

async function languagePreferences(page: Page, languages: string[], stored?: string) {
  await page.addInitScript(({ languages, stored }) => {
    Object.defineProperty(navigator, "languages", { get: () => languages });
    if (stored && !sessionStorage.getItem("e2e-language-seeded")) {
      sessionStorage.setItem("e2e-language-seeded", "yes");
      localStorage.setItem("homi-landing-lang", stored);
    }
  }, { languages, stored });
}

const hint = "#landing-language-hint";

for (const languages of [["en-US"], ["en-US", "uz-Latn"]]) {
  test(`browser languages ${languages.join(", ")} show the hint before hydration`, async ({ page }) => {
    await languagePreferences(page, languages);
    await page.route("**/_next/static/**/*.js", (route) =>
      route.fulfill({ contentType: "application/javascript", body: "" }));
    await page.goto("/?lang=xx&s=Insta_1&utm_source=tg#main");
    await expect(page.locator("html")).toHaveAttribute("lang", "ru");
    await expect(page.locator(hint)).toBeVisible();
    const uz = page.getByRole("link", { name: "Oʻzbek tilida ochish" });
    await expect(uz).toHaveAttribute("href", /\/uz\/\?s=Insta_1&utm_source=tg#main$/);
    await expect(page.getByRole("link", { name: "Open in English" })).toHaveAttribute("href", /\/en\/\?s=Insta_1&utm_source=tg#main$/);
    await uz.click();
    await expect(page).toHaveURL(/\/uz\/\?s=Insta_1&utm_source=tg#main$/);
    expect(await page.evaluate(() => localStorage.getItem("homi-landing-lang"))).toBeNull();
    await page.goto("/");
    await expect(page.locator(hint)).toBeVisible();
  });
}

test("a Russian-family browser language overrides the English hint", async ({ page }) => {
  await languagePreferences(page, ["en-US", "kk-KZ"]);
  await page.goto("/");
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");
  await expect(page.locator(hint)).toBeHidden();
});

test("a valid Russian query suppresses both the stored choice and the hint", async ({ page }) => {
  await languagePreferences(page, ["en-US"], "uz");
  await page.goto("/?lang=ru");
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");
  await expect(page.locator(hint)).toBeHidden();
  await expect(page).toHaveURL(/\/\?lang=ru$/);
});

test("the query overrides a prefix or stored choice and keeps other parameters", async ({ page, request, baseURL }) => {
  const query = "?lang=en&s=Insta_1&utm_source=tg";
  const response = await request.get("/" + query, { maxRedirects: 0 });
  expect(response.status()).toBe(307);
  expect(new URL(response.headers().location, baseURL).href).toBe(new URL("/en/?s=Insta_1&utm_source=tg", baseURL).href);

  await languagePreferences(page, ["ru"], "uz");
  await page.goto("/uz/" + query + "#main");
  await expect(page).toHaveURL(/\/en\/\?s=Insta_1&utm_source=tg#main$/);
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
});

test("a prefix beats stored language and an invalid query leaves the saved root choice active", async ({ page }) => {
  await languagePreferences(page, ["en-US"], "uz");
  await page.goto("/en/");
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
  await expect(page.locator(hint)).toBeHidden();

  await page.goto("/?lang=no&s=Insta_1#main", { waitUntil: "commit" });
  await expect(page).toHaveURL(/\/uz\/\?s=Insta_1#main$/);
  await expect(page.locator("html")).toHaveAttribute("lang", "uz");
});

test("the footer languages work before the scripts have loaded, also back to Russian", async ({ page }) => {
  await languagePreferences(page, ["en-US"], "uz");
  await page.route("**/_next/static/**/*.js", (route) =>
    route.fulfill({ contentType: "application/javascript", body: "" }));
  const language = (name: string) => page.getByRole("contentinfo").getByRole("link", { name });
  await page.goto("/uz/");
  await language("English").click();
  await expect(page).toHaveURL(/\/en\/$/);
  await language("Русский").click();
  await expect(page).toHaveURL(/\/\?lang=ru$/);
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");

  await page.goto("/uz/privacy/");
  await language("Русский").click();
  await expect(page).toHaveURL(/\/privacy\/\?lang=ru$/);
});

test("the menu and footer keep attribution and hash, persist the selection and set no cookie", async ({ page }) => {
  await languagePreferences(page, ["en-US"]);
  await page.goto("/?lang=ru&s=Insta_1#main");
  const languageButton = page.getByRole("button", { name: "RU — Язык: Русский" });
  await languageButton.click();
  await expect(languageButton).toHaveAttribute("aria-expanded", "true");
  await page.getByRole("menuitemradio", { name: "Oʻzbekcha" }).click();
  await expect(page).toHaveURL(/\/uz\/\?s=Insta_1#main$/);
  await expect(page.locator(hint)).toBeHidden();
  expect(await page.evaluate(() => localStorage.getItem("homi-landing-lang"))).toBe("uz");

  const english = page.getByRole("contentinfo").getByRole("link", { name: "English" });
  await expect(english).not.toHaveAttribute("aria-current");
  await hydrated(english);
  await english.click();
  await expect(page).toHaveURL(/\/en\/\?s=Insta_1#main$/);
  await expect(page.getByRole("contentinfo").getByRole("link", { name: "English" })).toHaveAttribute("aria-current", "true");
  expect(await page.evaluate(() => localStorage.getItem("homi-landing-lang"))).toBe("en");
  expect(await page.context().cookies()).toEqual([]);
});
