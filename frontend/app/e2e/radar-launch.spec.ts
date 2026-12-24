import type { Page } from "@playwright/test";

import { expect, launchApp, stubMedia, test } from "@homi/testing/playwright";

import { normaliseAddress } from "../lib/navigation/history";
import { routes } from "../lib/navigation/routes";

// The first entry in the stub API's radars/list.json fixture.
const RADAR_ID = "01JD0000000000000000000001";
// A ULID the fixture does not hold: a radar that was deleted after the bot sent its link.
const UNKNOWN_ID = "01JD0000000000000000000099";

const card = (page: Page) => page.locator("article[data-listing]").filter({ visible: true }).first();
const isRadarRead = (url: string) => new URL(url).pathname === "/bff/radars";

test("a radar launch opens its filtered feed", { annotation: [{ type: "screen", description: "SCR-007" }] }, async ({ page }) => {
  await stubMedia(page);
  await launchApp(page, { path: routes.feed({ radar: RADAR_ID }) });

  const feed = routes.feed({ city: "tashkent", districts: ["yunusobod", "mirobod"], rooms_min: 2, rooms_max: 2, price_max: 700 });
  await expect(page).toHaveURL((url) => normaliseAddress(url.pathname + url.search) === feed);
  await expect(page.locator('[data-route="feed"]').filter({ visible: true })).toBeVisible();
});

test("a launch with an unknown radar opens the plain feed without a message", { annotation: [{ type: "screen", description: "SCR-007" }] }, async ({ page }) => {
  await stubMedia(page);
  const lookup = page.waitForResponse((response) => isRadarRead(response.url()));
  await launchApp(page, { path: routes.feed({ radar: UNKNOWN_ID }) });

  expect((await lookup).status()).toBe(200);
  await expect(page).toHaveURL((url) => normaliseAddress(url.pathname + url.search) === routes.feed());
  await expect(card(page)).toBeVisible();
  await expect(page.locator("[data-toast]").filter({ visible: true })).toHaveCount(0);
});

test("@radars-off a radar launch opens the plain feed and asks for no radar", { annotation: [{ type: "screen", description: "SCR-007" }] }, async ({ page }) => {
  await stubMedia(page);
  const reads: string[] = [];
  page.on("request", (request) => {
    if (isRadarRead(request.url())) {
      reads.push(request.url());
    }
  });
  await launchApp(page, { path: routes.feed({ radar: RADAR_ID }) });

  await expect(page).toHaveURL((url) => normaliseAddress(url.pathname + url.search) === routes.feed());
  await expect(card(page)).toBeVisible();
  expect(reads).toEqual([]);
});
