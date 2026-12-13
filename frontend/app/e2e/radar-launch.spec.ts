import { expect, launchApp, stubMedia, test } from "@homi/testing/playwright";

import { normaliseAddress } from "../lib/navigation/history";
import { routes } from "../lib/navigation/routes";

// The first entry in the stub API's radars/list.json fixture.
const RADAR_ID = "01JD0000000000000000000001";

test("a radar launch opens its filtered feed", { annotation: [{ type: "screen", description: "SCR-007" }] }, async ({ page }) => {
  await stubMedia(page);
  await launchApp(page, { path: routes.feed({ radar: RADAR_ID }) });

  const feed = routes.feed({ city: "tashkent", districts: ["yunusobod", "mirobod"], rooms_min: 2, rooms_max: 2, price_max: 700 });
  await expect(page).toHaveURL((url) => normaliseAddress(url.pathname + url.search) === feed);
  await expect(page.locator('[data-route="feed"]').filter({ visible: true })).toBeVisible();
});
