import { expect, launchApp, test } from "@homi/testing/playwright";
import type { Request } from "@playwright/test";

/**
 * The rich card switched off end to end (WP-66), tagged `@radars-off`: the second API leaves `BOT_RICH_CARDS` unset, so
 * `GET /reference` says `rich_cards_enabled: false`. A direct load of the card styles ends on the settings tab, which
 * has no row for them, and no Server Action is sent.
 */

const isServerAction = (request: Request) => request.method() === "POST" && request.headers()["next-action"] !== undefined;

test("the card styles give way to the settings tab, which does not offer them @radars-off", async ({ page }) => {
  const sent: Request[] = [];
  page.on("request", (request) => {
    if (isServerAction(request)) {
      sent.push(request);
    }
  });
  await launchApp(page, { path: "/settings/cards" });

  await expect(page).toHaveURL(/\/ru\/settings$/);
  // Anchor: the list is loaded, so the missing row is not one still on its way.
  await expect(page.locator('[data-route="settings"] [data-settings-row="theme"]')).toBeVisible({ timeout: 20_000 });
  await expect(page.locator('[data-settings-row="cards"], [data-card-style-option]')).toHaveCount(0);
  expect(sent).toEqual([]);
});
