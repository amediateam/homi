import { expect, launchApp, type LaunchedApp, stubMedia, test as base } from "@homi/testing/playwright";
import type { Page, Request } from "@playwright/test";

/**
 * The strip «Поделиться объявлением» of the listing (WP-93, SCR-064, BR-APP-133, BR-APP-134) against the API on stubs,
 * in cookie and header mode. It needs a build with a bot's name — without one a listing has no share link — so it runs
 * in the `@analytics` run (`frontend/playwright.config.ts`), whose PostHog host it answers with an empty body.
 *
 * The heart brings it for 6 s, above the CTA bar and under nothing; × closes it and keeps it away on the next listing;
 * a call brings it with the other hint, and its button opens Telegram's share picker; the sheet of the listing's
 * actions takes it away for good. The times and the frequency are unit tests (`tests/listing/useSharePrompt.test.tsx`).
 */

const test = base.extend<{ quiet: void }>({
  quiet: [
    async ({ page }, use) => {
      await stubMedia(page);
      await page.route(
        (url) => url.hostname === "posthog.e2e.invalid",
        (route) => route.fulfill({ status: 200, contentType: "application/json", headers: { "access-control-allow-origin": "*" }, body: "{}" }),
      );
      await use();
    },
    { auto: true },
  ],
});

type Mode = "cookie" | "header";

const LISTING = 100001;
const OTHER = 100002;
const SHOW_MS = 6_000;

/** The visible copy only: the router keeps earlier routes hidden in `<Activity>`. */
const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });
const layer = (page: Page, number: number) => visible(page, `[data-route="listing"][data-listing-number="${number}"]`);
const strip = (page: Page) => visible(page, "[data-share-strip]");
const heart = (page: Page, number: number) => layer(page, number).locator('button[data-fav="plain"]');
const stored = (page: Page) => page.evaluate(() => JSON.parse(localStorage.getItem("homi-share") ?? "null") as Record<string, number> | null);

/** The journal events of the share strip that reached `/bff/events`, as `name:src`. */
function recordEvents(page: Page): string[] {
  const seen: string[] = [];
  page.on("request", (request: Request) => {
    if (request.method() === "POST" && new URL(request.url()).pathname === "/bff/events") {
      const { name, props } = JSON.parse(request.postData() ?? "{}") as { name?: string; props?: { src?: string } };
      if (name !== undefined && /^(share_prompt_|listing_shared)/.test(name)) {
        seen.push(`${name}:${props?.src}`);
      }
    }
  });
  return seen;
}

async function openListing(page: Page, mode: Mode, number: number): Promise<LaunchedApp> {
  const app = await launchApp(page, { mode, path: `/ru/listing/${number}` });
  await expect(page.locator("html")).toHaveAttribute("data-session", "ready");
  await expect(layer(page, number).locator("[data-listing-state]")).toHaveAttribute("data-listing-state", "loaded");
  return app;
}

for (const mode of ["cookie", "header"] as const) {
  test.describe(`share strip (${mode} mode) @analytics`, { annotation: [{ type: "screen", description: "SCR-064" }] }, () => {
    test("the heart brings it over the CTA bar for 6 s; × closes it and keeps it off the next listing", async ({ page }) => {
      const events = recordEvents(page);
      await openListing(page, mode, LISTING);
      await expect(page.locator("[data-share-strip]")).toHaveCount(0);

      await heart(page, LISTING).click();
      await expect(strip(page)).toHaveText("В избранном Поделиться объявлением");
      const shownAt = Date.now();
      await page.waitForFunction(() => document.querySelector("[data-share-strip]")?.getAnimations().every((animation) => animation.playState === "finished"));
      const box = (await strip(page).boundingBox())!;
      const cta = (await visible(page, "[data-cta]").boundingBox())!;
      const viewport = page.viewportSize()!;
      expect(box.y + box.height).toBeLessThanOrEqual(cta.y + 0.5);
      expect(box.x).toBeGreaterThanOrEqual(12);
      expect(box.x + box.width).toBeLessThanOrEqual(viewport.width - 12);
      // Scrolled to its end, the page keeps its last section clear of the strip.
      await layer(page, LISTING).locator("[data-section]").last().scrollIntoViewIfNeeded();
      await test.info().attach("share-strip", { body: await page.screenshot(), contentType: "image/png" });

      await expect(strip(page)).toHaveCount(0, { timeout: SHOW_MS + 4_000 });
      expect(Date.now() - shownAt).toBeGreaterThanOrEqual(SHOW_MS - 1_000);
      await expect.poll(() => events).toEqual(["share_prompt_shown:fav", "share_prompt_expired:fav"]);

      // As if three days had passed.
      await page.evaluate(() => localStorage.setItem("homi-share", JSON.stringify({ shown: 0, ignored: 1, closed: 0, quietUntil: 0 })));
      await heart(page, LISTING).click();
      await heart(page, LISTING).click();
      await strip(page).getByRole("button", { name: "Закрыть" }).click();
      await expect(strip(page)).toHaveCount(0);
      expect(await stored(page)).toMatchObject({ ignored: 0, closed: 1 });
      await expect.poll(() => events.at(-1)).toBe("share_prompt_closed:fav");

      await openListing(page, mode, OTHER);
      await heart(page, OTHER).click();
      await expect(heart(page, OTHER)).toHaveAttribute("aria-pressed", "true");
      await expect(page.locator("[data-share-strip]")).toHaveCount(0);
    });

    test("a call brings it with the other hint; its button opens the share picker; the actions sheet takes it away", async ({ page }) => {
      const events = recordEvents(page);
      const app = await openListing(page, mode, LISTING);

      await layer(page, LISTING).locator('button[data-cta-action="call"]').click();
      await expect(strip(page)).toHaveText("Выбираете вместе? Поделиться объявлением");
      await strip(page).locator('button[data-action="share-strip"]').click();
      await expect(strip(page)).toHaveCount(0);
      await expect
        .poll(async () => (await app.calls()).filter((call) => call.member === "shareMessage" || (call.member === "openTelegramLink" && String(call.args[0]).includes("/share/url"))).length)
        .toBe(1);
      await expect.poll(() => events).toEqual(["share_prompt_shown:contact", "listing_shared:contact"]);
      expect(await stored(page)).toMatchObject({ ignored: 0, closed: 0, quietUntil: 0 });

      await page.evaluate(() => localStorage.removeItem("homi-share"));
      await heart(page, LISTING).click();
      await expect(strip(page)).toBeVisible();
      await layer(page, LISTING).locator('button[data-action="menu"]').click();
      await expect(page).toHaveURL(/\/actions$/);
      await page.evaluate(() => (window as unknown as { __homiFakeTelegram: { emit(type: string): void } }).__homiFakeTelegram.emit("backButtonClicked"));
      await expect(page).toHaveURL(new RegExp(`/ru/listing/${LISTING}$`));
    });
  });
}
