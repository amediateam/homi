import { expect, launchApp, setScenario, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

const START_PARAM = "f_rent-ctashkent-dyunusobod-r2-m700-o-web";
/** A filter launch's mark (F1): the digests of the launch hash and of the parameter, never the parameter itself. */
const FILTER_MARK = /^[0-9a-z]+:f_:[0-9a-z]+$/;
const SEARCH = { city: "tashkent", owner: "owners", districts: "yunusobod", rooms_min: "2", rooms_max: "2", price_max: "700" };

interface FakeWindow {
  __homiFakeTelegram: {
    webApp: { BackButton: { isVisible: boolean } };
    emit(event: string): void;
  };
  launchHistoryLength: number;
}

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });
const route = (page: Page, name: string) => visible(page, `[data-route="${name}"]`);
const chip = (page: Page, key: string) => visible(page, `[data-topbar="search-list"] [data-chip="${key}"]`);
const ready = (page: Page) => expect(page.locator("html")).toHaveAttribute("data-session", "ready");
const back = (page: Page) => page.evaluate(() => (window as unknown as FakeWindow).__homiFakeTelegram.emit("backButtonClicked"));

function addressOf(href: string) {
  const url = new URL(href);
  return { pathname: url.pathname, search: Object.fromEntries(url.searchParams) };
}

function landed(page: Page, pathname = "/ru", search: Record<string, string> = SEARCH) {
  return expect.poll(() => addressOf(page.url())).toEqual({ pathname, search });
}

/** Every address the main frame showed from now on, soft navigations (`router.replace`) included. */
function recordAddresses(page: Page): string[] {
  const seen: string[] = [];
  page.on("framenavigated", (frame) => {
    if (frame === page.mainFrame()) {
      seen.push(frame.url());
    }
  });
  return seen;
}

/** `updateSettings` is sent as a Server Action, including in header mode. */
async function watchActions(page: Page): Promise<string[]> {
  const bodies: string[] = [];
  await page.route("**/*", async (route) => {
    const request = route.request();
    if (request.method() === "POST" && request.headers()["next-action"] !== undefined) {
      bodies.push(request.postData() ?? "");
    }
    await route.fallback();
  });
  return bodies;
}

/** The feed's page-one reads through `/bff` from now on: `/bff/listings` without a cursor (WP-24). */
function recordFirstPages(page: Page): string[] {
  const seen: string[] = [];
  page.on("request", (request) => {
    const url = new URL(request.url());
    if (url.pathname === "/bff/listings" && !url.searchParams.has("cursor")) {
      seen.push(request.url());
    }
  });
  return seen;
}

function cityPickerVisits(page: Page): string[] {
  const visited: string[] = [];
  page.on("framenavigated", (frame) => {
    if (frame === page.mainFrame() && new URL(frame.url()).pathname.endsWith("/welcome/city")) {
      visited.push(frame.url());
    }
  });
  return visited;
}

test.describe("filtered launch (WP-62)", { annotation: [{ type: "screen", description: "SCR-007" }] }, () => {
  test("lands on a filtered root and keeps an edited search across reload and the map switch", async ({ page }) => {
    test.setTimeout(60_000);
    await setScenario(page, "no_city");
    await stubMedia(page);
    const actions = await watchActions(page);
    const cityVisits = cityPickerVisits(page);
    await page.addInitScript(() => Object.assign(window, { launchHistoryLength: window.history.length }));
    const app = await launchApp(page, { startParam: START_PARAM });

    await ready(page);
    await landed(page);
    await expect(route(page, "feed")).toBeVisible();
    await expect(chip(page, "rooms")).toHaveText("2-комн.");
    await expect(chip(page, "price")).toHaveText("до $700");
    await expect(chip(page, "owner")).toHaveText("Только хозяева");
    await expect(chip(page, "filters").locator('[data-slot="header-chip-badge"]')).toHaveText("4");
    await expect.poll(() => page.evaluate(() => (window as unknown as FakeWindow).__homiFakeTelegram.webApp.BackButton.isVisible)).toBe(false);
    expect((await app.calls()).some((call) => call.member === "BackButton.show")).toBe(false);
    expect(await page.evaluate(() => window.history.length - (window as unknown as FakeWindow).launchHistoryLength)).toBe(0);
    await expect.poll(() => page.evaluate(() => sessionStorage.getItem("homi-launch-done"))).toMatch(FILTER_MARK);

    await chip(page, "filters").click();
    const filters = route(page, "filters");
    await expect(filters.getByRole("button", { name: "Юнусабад", exact: true })).toHaveAttribute("aria-pressed", "true");
    await back(page);
    await landed(page);

    await chip(page, "rooms").click();
    await expect(route(page, "filters/rooms")).toBeVisible();
    await visible(page, '[data-slot="bottom-sheet"] [data-action="reset"]').click();
    await visible(page, '[data-slot="bottom-sheet"] [data-action="apply"]').click();
    const edited = { city: SEARCH.city, owner: SEARCH.owner, districts: SEARCH.districts, price_max: SEARCH.price_max };
    await landed(page, "/ru", edited);
    const afterReload = recordAddresses(page);
    await page.reload();
    await ready(page);
    await landed(page, "/ru", edited);
    await expect(chip(page, "filters").locator('[data-slot="header-chip-badge"]')).toHaveText("3");
    await expect(visible(page, "article[data-listing]").first()).toBeVisible();

    await visible(page, '[data-view-toggle="list"]').click();
    await landed(page, "/ru/map", edited);
    await expect(visible(page, "[data-map-view]")).toBeVisible();
    await expect(route(page, "welcome/city")).toHaveCount(0);
    expect(cityVisits).toEqual([]);
    expect(actions.filter((body) => /"city"\s*:/.test(body))).toEqual([]);
    // From the reload to the map: the reloaded launch never replayed its target (rooms back) nor dropped the search.
    expect(afterReload.length).toBeGreaterThanOrEqual(2);
    expect(afterReload.map((href) => addressOf(href).search)).toEqual(afterReload.map(() => edited));

    const mark = await page.evaluate(() => sessionStorage.getItem("homi-launch-done") ?? "");
    const plain = await page.context().newPage();
    await plain.addInitScript((prior) => sessionStorage.setItem("homi-launch-done", prior), mark);
    await stubMedia(plain);
    // The control of `cityPickerVisits`: the gate's soft replace to the city picker is recorded.
    const plainCityVisits = cityPickerVisits(plain);
    await launchApp(plain, { hash: "a".repeat(64) });
    await ready(plain);
    await expect(plain).toHaveURL(/\/ru\/welcome\/city$/);
    await expect(route(plain, "welcome/city")).toBeVisible();
    expect(plainCityVisits).toHaveLength(1);
    await plain.close();

    const linked = await page.context().newPage();
    await linked.addInitScript((prior) => sessionStorage.setItem("homi-launch-done", prior), mark);
    await stubMedia(linked);
    await launchApp(linked, { startParam: START_PARAM, hash: "b".repeat(64) });
    await ready(linked);
    await landed(linked);
    await expect(route(linked, "feed")).toBeVisible();
    // Seeded with the old mark, so the poll waits for this launch's own mark before the format is checked.
    const linkedMark = () => linked.evaluate(() => sessionStorage.getItem("homi-launch-done"));
    await expect.poll(linkedMark).not.toBe(mark);
    expect(await linkedMark()).toMatch(FILTER_MARK);
    await linked.close();
  });

  test("the language picker comes first and the filtered search works with a null profile city", async ({ page }) => {
    test.setTimeout(60_000);
    await setScenario(page, "first_launch");
    await stubMedia(page);
    const actions = await watchActions(page);
    const cityVisits = cityPickerVisits(page);
    await launchApp(page, { startParam: START_PARAM });
    await ready(page);

    const language = route(page, "welcome/language");
    await expect(language).toBeVisible();
    await expect(page).toHaveURL(/\/ru\/welcome\/language$/);
    // Another locale than the launch's, so the filter target has to survive the locale switch (P12).
    await language.locator('[data-locale="en"]').click();

    await landed(page, "/en");
    await expect(route(page, "feed")).toBeVisible();
    await expect(chip(page, "owner")).toHaveText("Owners only");

    // The re-tap at the top refreshes page one of the filtered search and leaves the address as it is (WP-90).
    await expect(visible(page, "article[data-listing]").first()).toBeVisible();
    const reTap = recordAddresses(page);
    const firstPages = recordFirstPages(page);
    const indicator = visible(page, "[data-ptr]");
    await visible(page, '[data-tab="search"]').click();
    await expect(indicator).toHaveAttribute("data-ptr", "refreshing");
    await expect.poll(() => firstPages.length).toBe(1);
    await expect(indicator).toHaveAttribute("data-ptr", "idle");
    const read = new URL(firstPages[0]).searchParams;
    expect([read.get("city"), read.getAll("districts[]")]).toEqual([SEARCH.city, [SEARCH.districts]]);
    await landed(page, "/en");
    expect(reTap).toEqual([]);

    await visible(page, '[data-view-toggle="list"]').click();
    await landed(page, "/en/map");
    await expect(visible(page, "[data-map-view]")).toBeVisible();
    await visible(page, '[data-tab="radars"]').click();
    await visible(page, '[data-topbar="radars"]').getByRole("link", { name: "New radar" }).click();
    await landed(page, "/en/radars/new");
    const radar = route(page, "radars/new");
    await expect(radar.getByRole("button", { name: "Yunusabad", exact: true })).toHaveAttribute("aria-pressed", "true");
    await expect(route(page, "welcome/city")).toHaveCount(0);
    expect(cityVisits).toEqual([]);
    expect(actions).toHaveLength(1);
    expect(actions[0]).toContain('{"locale":"en"}');
    expect(actions[0]).not.toMatch(/"city"\s*:/);
  });
});
