import { expect, launchApp, setScenario, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { SHOWS_TIMEOUT_MS } from "./support/pages";

/**
 * The saved language against the address of a layer (`LocaleGuard`, `lib/session/localeLoad.ts`). A sheet and the
 * listing are intercepted routes: a soft move to another locale changes their address and keeps the page's language,
 * and the radar sheet, which asks for its own address, disappears. The stub profiles `uz` and `en` have that language
 * saved; the Telegram language and the address differ from it as a case says. No session mode in a title: both projects
 * run every test. In header mode the new document signs in again with the launch data the SDK kept; without the SDK
 * they are gone with the document, so there is no other document. A layer with pages below it is not loaded either. Both
 * stay in the old language, page and address, until the layer closes.
 */

const RADAR = "01JD0000000000000000000001";
const LISTING = 100012;

const LAYERS = [
  { path: `/radars/${RADAR}`, shows: '[data-route="radar"] [data-radar-settings]' },
  { path: `/listing/${LISTING}`, shows: `[data-route="listing"][data-listing-number="${LISTING}"]` },
  { path: "/filters", shows: '[data-route="filters"]' },
  { path: "/sort", shows: '[data-route="sort"]' },
];

interface FakeWindow {
  __homiFakeTelegram: { emit(type: string): void };
}

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });

/** The document requests of the page from now on: call it before the launch. */
function documents(page: Page): string[] {
  const paths: string[] = [];
  page.on("request", (request) => {
    if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
      paths.push(new URL(request.url()).pathname);
    }
  });
  return paths;
}

/** The names of the journal's events (`POST /bff/events`) from now on: call it before the launch. */
function journal(page: Page): string[] {
  const names: string[] = [];
  page.on("request", (request) => {
    if (new URL(request.url()).pathname === "/bff/events" && request.method() === "POST") {
      names.push((JSON.parse(request.postData() ?? "{}") as { name: string }).name);
    }
  });
  return names;
}

async function settledIn(page: Page, locale: string, path: string): Promise<void> {
  await expect(page).toHaveURL(new RegExp(`/${locale}${path}$`), { timeout: SHOWS_TIMEOUT_MS });
  await expect(page.locator("html")).toHaveAttribute("lang", locale === "uz" ? /^uz/ : locale, { timeout: SHOWS_TIMEOUT_MS });
  await expect(page.locator("html")).toHaveAttribute("data-session", "ready", { timeout: SHOWS_TIMEOUT_MS });
}

test.describe("the saved language on the address of a layer", () => {
  for (const { path, shows } of LAYERS) {
    test(`${path} under /ru opens in the saved uz, one copy of it, with at most one more document`, async ({ page }) => {
      const loaded = documents(page);
      const events = journal(page);
      await stubMedia(page);
      await setScenario(page, "uz");
      await launchApp(page, { path: `/ru${path}`, locale: "ru" });

      await settledIn(page, "uz", path);
      await expect(visible(page, shows)).toHaveCount(1, { timeout: SHOWS_TIMEOUT_MS });
      expect(loaded.length, loaded.join(", ")).toBeLessThanOrEqual(2);
      await expect.poll(() => events.filter((name) => name === "app_launch" || name === "app_opened").sort()).toEqual(["app_launch", "app_opened"]);
    });
  }

  test("an address already in the saved en stays: a Telegram language HOMI does not detect moves no layer to /ru", async ({ page }) => {
    const loaded = documents(page);
    const moves: string[] = [];
    page.on("request", (request) => {
      if (new URL(request.url()).pathname.startsWith("/ru")) {
        moves.push(request.url());
      }
    });
    await stubMedia(page);
    await setScenario(page, "en");
    await launchApp(page, { path: `/en/radars/${RADAR}`, locale: "en" });

    await settledIn(page, "en", `/radars/${RADAR}`);
    await expect(visible(page, LAYERS[0].shows)).toHaveCount(1, { timeout: SHOWS_TIMEOUT_MS });
    expect(moves).toEqual([]);
    expect(loaded).toEqual([`/en/radars/${RADAR}`]);
  });

  test("without the Telegram SDK the session stays: no other document, which could not sign in", async ({ page }) => {
    const loaded = documents(page);
    await stubMedia(page);
    await setScenario(page, "uz");
    await launchApp(page, { path: "/ru/filters", locale: "ru", sdk: false });

    await expect(page.locator("html")).toHaveAttribute("data-session", "ready", { timeout: SHOWS_TIMEOUT_MS });
    await expect(page).toHaveURL(/\/ru\/filters$/);
    await expect(visible(page, '[data-route="filters"]')).toHaveCount(1);

    await page.getByRole("button", { name: "Закрыть", exact: true }).filter({ visible: true }).first().click();
    await settledIn(page, "uz", "");
    await expect(visible(page, '[data-route="feed"]')).toHaveCount(1);
    expect(loaded).toEqual(["/ru/filters"]);
  });

  test("Back onto a listing after a language change keeps the search below it", async ({ page }) => {
    const loaded = documents(page);
    await stubMedia(page);
    await launchApp(page, { path: "/ru?deal=sale", locale: "ru" });
    await expect(page.locator("html")).toHaveAttribute("data-session", "ready", { timeout: SHOWS_TIMEOUT_MS });
    await visible(page, '[data-route="feed"] a[href*="/listing/"]').first().click();
    await expect(visible(page, '[data-route="listing"][data-layer="overlay"]')).toHaveCount(1, { timeout: SHOWS_TIMEOUT_MS });

    const emit = (type: string) => page.evaluate((name) => (window as unknown as FakeWindow).__homiFakeTelegram.emit(name), type);
    await emit("settingsButtonClicked");
    await visible(page, '[data-route="settings"] [data-settings-row="language"]').click();
    await page.getByRole("radio", { name: "English" }).filter({ visible: true }).click();
    await expect(page.locator("html")).toHaveAttribute("lang", "en", { timeout: SHOWS_TIMEOUT_MS });
    await emit("backButtonClicked");
    await expect(page).toHaveURL(/\/en\/settings$/);
    await emit("backButtonClicked");
    await expect(page).toHaveURL(/\/ru\/listing\/\d+$/);
    await expect(visible(page, '[data-route="listing"]')).toHaveCount(1);
    await emit("backButtonClicked");

    await expect(page).toHaveURL(/\/en\?deal=sale$/);
    await expect(page.locator("html")).toHaveAttribute("lang", "en", { timeout: SHOWS_TIMEOUT_MS });
    await expect(visible(page, '[data-route="feed"]')).toHaveCount(1);
    expect(loaded).toHaveLength(1);
  });

  // Header mode in both projects: a new document would lose its token. In cookie mode Next loads the document by itself on
  // this way back, and the stub profile then forgets the picked language.
  test("Back onto the sheet the document was opened at, after a language change, does not load it anew", async ({ page }) => {
    const loaded = documents(page);
    await stubMedia(page);
    await launchApp(page, { path: "/ru/filters", locale: "ru", mode: "header" });
    await expect(page.locator("html")).toHaveAttribute("data-session", "ready", { timeout: SHOWS_TIMEOUT_MS });
    await expect(visible(page, '[data-route="filters"]')).toHaveCount(1, { timeout: SHOWS_TIMEOUT_MS });

    const emit = (type: string) => page.evaluate((name) => (window as unknown as FakeWindow).__homiFakeTelegram.emit(name), type);
    await emit("settingsButtonClicked");
    await visible(page, '[data-route="settings"] [data-settings-row="language"]').click();
    await page.getByRole("radio", { name: "English" }).filter({ visible: true }).click();
    await expect(page.locator("html")).toHaveAttribute("lang", "en", { timeout: SHOWS_TIMEOUT_MS });
    await emit("backButtonClicked");
    await expect(page).toHaveURL(/\/en\/settings$/);
    await emit("backButtonClicked");

    await expect(page).toHaveURL(/\/ru\/filters$/);
    await expect(visible(page, '[data-route="filters"]')).toHaveCount(1);
    await emit("backButtonClicked");
    await settledIn(page, "en", "");
    await expect(visible(page, '[data-route="feed"]')).toHaveCount(1);
    expect(loaded).toEqual(["/ru/filters"]);
  });

  test("a listing link waits for the saved language: address, page and Back agree", async ({ page }) => {
    await stubMedia(page);
    await setScenario(page, "uz");
    await launchApp(page, { path: `/?listing=${LISTING}`, locale: "ru" });

    await settledIn(page, "uz", `/listing/${LISTING}`);
    await expect(visible(page, `[data-route="listing"][data-layer="overlay"][data-listing-number="${LISTING}"]`)).toHaveCount(1, { timeout: SHOWS_TIMEOUT_MS });

    await page.evaluate(() => (window as unknown as FakeWindow).__homiFakeTelegram.emit("backButtonClicked"));
    await settledIn(page, "uz", "");
    await expect(visible(page, '[data-route="feed"]')).toHaveCount(1);
  });
});
