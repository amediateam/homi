import { getLandingMessages } from "@homi/i18n";
import { expect, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

const messages = getLandingMessages("ru");
const html = (page: Page) => page.locator("html");
const story = (page: Page) => page.locator("#landing-story");
const step = (page: Page, name: string) => page.locator(".steps-list").getByRole("button", { name: new RegExp(`^${name}`) });

/** Scrolls v1 to a share of its timeline; `phase` is a share of the lock phase instead. */
async function scrollStory(page: Page, share: number, phase = false) {
  await page.evaluate(({ share, phase }) => {
    const section = document.querySelector<HTMLElement>("#landing-story")!;
    const timeline = document.querySelector<HTMLElement>("[data-story-timeline]")!.offsetHeight;
    const length = timeline - innerHeight;
    const offset = phase ? length + 250 + (section.offsetHeight - timeline - 250) * share : length * share;
    scrollTo({ top: scrollY + section.getBoundingClientRect().top + offset, behavior: "instant" });
  }, { share, phase });
}

async function expectPhoneInside(page: Page) {
  await expect.poll(() => page.locator("[data-phone]").evaluate((phone) => {
    const box = phone.getBoundingClientRect();
    return box.top >= 0 && box.left >= 0 && box.right <= innerWidth && box.bottom <= innerHeight;
  })).toBe(true);
}

test("the version is set while the page is parsed and needs no script of ours", async ({ page }) => {
  await page.route("**/_next/static/**/*.js", (route) => route.fulfill({ contentType: "application/javascript", body: "" }));
  const coarse = test.info().project.name === "landing-phone";
  await page.goto("/");
  await expect(html(page)).toHaveAttribute("data-display", coarse ? "v2" : "v1");
  await page.goto("/?v=2&anim=off");
  await expect(html(page)).toHaveAttribute("data-display", "v2");
  await expect(html(page)).toHaveAttribute("data-simple", "");
});

test("v1 plays by the scroll, forwards and backwards", async ({ page }) => {
  await page.goto("/?v=1&motion=raw");
  await expect(html(page)).toHaveAttribute("data-display", "v1");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  const phoneTop = () => page.locator("[data-phone]").evaluate((phone) => phone.getBoundingClientRect().top);
  expect(await phoneTop()).toBeGreaterThan(await page.evaluate(() => innerHeight));

  // Half way up: a range that jumps straight to its end would leave it at its place already.
  await scrollStory(page, 0.075);
  await expect.poll(phoneTop).toBeLessThan(await page.evaluate(() => innerHeight));
  const rising = await phoneTop();
  await scrollStory(page, 0.2);
  await expect.poll(phoneTop).toBeLessThan(rising - 100);
  await expectPhoneInside(page);
  await expect(page.locator(".story-caption")).toBeVisible();
  await expect(page.locator(".landing-hero")).toHaveCSS("opacity", "0");

  for (const [share, name, shown] of [[0.4, "Лента", "feed"], [0.78, "Фильтры", "filters"], [0.95, "Карта", "map"]] as const) {
    await scrollStory(page, share);
    await expect(story(page)).toHaveAttribute("data-step", shown);
    await expect(step(page, name)).toHaveAttribute("aria-current", "step");
    await expectPhoneInside(page);
  }

  await page.getByRole("button", { name: messages.cue }).click();
  await expect(story(page)).toHaveAttribute("data-step", "lock");
  await expect(page.getByRole("heading", { name: messages.lock.h2 })).toBeVisible();
  await expect(page.locator(".phone-push")).toHaveCount(1);
  await scrollStory(page, 0.9, true);
  await expect(page.locator(".phone-push")).toHaveCount(4);
  await expectPhoneInside(page);
  await scrollStory(page, 0.3, true);
  await expect(page.locator(".phone-push")).toHaveCount(2);
  await scrollStory(page, 0);
  await expect(page.locator(".phone-push")).toHaveCount(0);
  await expect(page.locator(".landing-hero")).toHaveCSS("opacity", "1");
});

test("v1 shows a faded layer that the Tab key reaches", async ({ page }) => {
  await page.goto("/?v=1&motion=raw");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  await expect(step(page, "Фильтры")).toHaveCount(1);
  await page.locator("#landing-hero-cta").focus();
  await page.keyboard.press("Tab");
  await expect(step(page, "Лента")).toBeFocused();
  await expect(story(page)).toHaveAttribute("data-step", "feed");
  await page.keyboard.press("Shift+Tab");
  await expect(page.locator("#landing-hero-cta")).toBeFocused();
  await expect(page.locator(".landing-hero")).toHaveCSS("opacity", "1");
});

test("v1 gives way to the static layout in a window too short for it", async ({ page }) => {
  await page.goto("/?v=1");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  await page.setViewportSize({ width: 640, height: 400 });
  await expect(html(page)).toHaveAttribute("data-display", "static");
  await page.locator("#landing-hero-cta").scrollIntoViewIfNeeded();
  await expect(page.locator("#landing-hero-cta")).toBeInViewport({ ratio: 1 });
  await step(page, "Фильтры").click();
  await expect(page.locator(".phone-sheet")).toHaveAttribute("data-open", "true");
});

test("v1 trails the wheel and then catches up", async ({ page }) => {
  test.skip(test.info().project.name === "landing-phone", "the smoothing is for a mouse");
  await page.goto("/");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  const lag = () => page.locator("[data-story-timeline]").evaluate((timeline) => parseFloat((timeline as HTMLElement).style.top));
  const height = await page.evaluate(() => document.documentElement.scrollHeight);
  await scrollStory(page, 1);
  await expect.poll(lag).toBeGreaterThan(0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBe(height);
  await expect.poll(lag).toBe(0);
});

for (const query of ["/?v=1&motion=raw", "/?v=2&anim=off"]) test(`the theme colour turns white after the dark scene on ${query}`, async ({ page }) => {
  await page.goto(query);
  const meta = page.locator('meta[name="theme-color"]');
  await expect(page.locator(".phone-map-plane img")).toHaveCount(1);
  await expect(meta).toHaveAttribute("content", "#0e0e10");
  await page.evaluate(() => scrollTo({ top: document.body.scrollHeight, behavior: "instant" }));
  await expect(meta).toHaveAttribute("content", "#ffffff");
  await page.evaluate(() => scrollTo({ top: 0, behavior: "instant" }));
  await expect(meta).toHaveAttribute("content", "#0e0e10");
});

test("v2 plays once by the clock and lets the page go", async ({ page }) => {
  await page.goto("/?v=2&anim=on");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  await expect(page.locator("[data-post]").first()).toBeVisible();
  await page.locator("[data-phone]").evaluate((phone) =>
    scrollTo({ top: scrollY + phone.getBoundingClientRect().top - 110, behavior: "instant" }));

  // The posts fly over a page that stands still.
  await expect(html(page)).toHaveCSS("overflow-y", "hidden");
  await expect(story(page)).toHaveAttribute("data-step", "feed");
  await expect(html(page)).toHaveCSS("overflow-y", "visible");
  await expect(page.locator("[data-post]").first()).toBeHidden();
  await expect(story(page)).toHaveAttribute("data-step", "filters");

  await step(page, "Карта").click();
  await expect(story(page)).toHaveAttribute("data-step", "map");
  const example = page.locator('[data-phone] [data-tap="example"]');
  await expect(example).toBeVisible();
  await expect(example).toHaveText("$550");
  await expect(story(page)).toHaveAttribute("data-beat", "2", { timeout: 8000 });
  await expect(story(page).locator("[data-phone] .phone-screen")).not.toHaveAttribute("inert");
  await expect(page.locator(".story-lock")).toBeHidden();
});

for (const [name, query] of [["simple v2", "/?v=2&anim=off"], ["static", "/?v=1"]] as const) {
  test(`${name} shows everything without motion`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: "reduce" });
    await page.goto(query);
    await expect(html(page)).toHaveAttribute("data-display", name === "static" ? "static" : "v2");
    await expect(page.locator("#landing-hero-cta")).toBeVisible();
    await expect(page.locator("[data-post]").first()).toBeVisible();
    await page.locator("[data-phone]").scrollIntoViewIfNeeded();
    await expect(step(page, "Лента")).toBeVisible();
    if (name !== "static") await expect(story(page)).toHaveAttribute("data-step", "map");
    await step(page, "Фильтры").click();
    await expect(page.locator(".phone-sheet")).toHaveAttribute("data-open", "true");
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });
}

test("without JavaScript the hero, the steps and the first card are there", async ({ browser, baseURL }) => {
  const context = await browser.newContext({ baseURL, javaScriptEnabled: false });
  const page = await context.newPage();
  await page.goto("/en/");
  await expect(page.locator("#landing-hero-cta")).toBeVisible();
  await expect(page.getByRole("heading", { name: getLandingMessages("en").app.h2 })).toBeVisible();
  await expect(page.locator(".phone-card").first()).toBeVisible();
  await expect(page.locator(".story-lock")).toBeHidden();
  await context.close();
});

test("the pins route answers the phone and refuses anything else", async ({ request }) => {
  const answer = await request.get("/api/pins/?deal=sale&locale=uz");
  expect(answer.status()).toBe(200);
  expect(answer.headers()["set-cookie"]).toBeUndefined();
  const body = await answer.json();
  expect(Object.keys(body).sort()).toEqual(["pins", "source"]);
  const { source, pins } = body;
  expect(source).toBe("stub");
  expect(pins.length).toBeGreaterThan(0);
  for (const pin of pins) {
    expect(Object.keys(pin).sort()).toEqual([
      "age_min", "area", "delta_pct", "district", "floor", "floors_total", "in_all", "in_rooms",
      "is_owner", "number", "photo_url", "point", "price_usd", "rooms", "tone", "x", "y",
    ]);
    if (pin.district !== null) expect(Object.keys(pin.district).sort()).toEqual(["code", "name"]);
    expect(pin.in_all || pin.in_rooms).toBe(true);
  }
  expect((await request.get("/api/pins?deal=rent&locale=ru", { maxRedirects: 0 })).status()).toBe(200);
  expect((await request.get("/api/pins/?deal=rent&locale=xx")).status()).toBe(400);
  expect((await request.get("/api/pins/more/", { maxRedirects: 0 })).status()).toBe(404);
});
