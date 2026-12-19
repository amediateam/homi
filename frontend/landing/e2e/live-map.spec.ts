import { expect, stubMedia, test } from "@homi/testing/playwright";
import type { Locator, Page } from "@playwright/test";

import { formatMoney, formatNumber } from "../lib/landing/format";
import type { PhonePin, PhonePins } from "../lib/landing/pins";

const listing = (number: number) => `https://t.me/homi_ci_bot?startapp=l_${number}-web`;
const button = (layer: Locator, name: string) => layer.getByRole("button", { name, exact: true });

function phoneOf(page: Page) {
  const phone = page.locator("[data-phone]");
  const search = phone.locator(".phone-search");
  const map = search.locator(".phone-map");
  return {
    phone,
    screen: phone.locator(".phone-screen"),
    map,
    pin: (number: number) => map.locator(`[data-number="${number}"]`),
    card: map.locator(".phone-map-card"),
    feed: search.locator(".phone-feed"),
    sheet: phone.locator('[role="dialog"][data-open]'),
    control: (name: string) => button(search, name),
    tab: (name: string) => button(phone.locator(".phone-tabs"), name),
    panel: phone.locator(".phone-tab-screen"),
  };
}

async function tap(target: Locator) {
  if (test.info().project.name === "landing-phone") await target.tap();
  else await target.click();
}

// Keep the interaction targets inside the phone on both projects. The real stub route is checked separately below.
const chilonzor = { code: "chilonzor", name: "Чиланзар" } as const;
const flat: PhonePin = {
  number: 101, x: 38, y: 46, rooms: 2, price_usd: 500, area: 54, floor: 3, floors_total: 9,
  district: { code: "mirobod", name: "Мирабад" }, point: null, photo_url: null, age_min: 1,
  is_owner: true, tone: "good", delta_pct: -12, in_all: true, in_rooms: true,
};
const rent: PhonePins = {
  source: "stub",
  pins: [
    flat,
    { ...flat, number: 102, x: 49, rooms: 3, price_usd: 800, tone: "high", delta_pct: 20, age_min: 2 },
    { ...flat, number: 103, y: 62, price_usd: 450, district: { code: "yunusobod", name: "Юнусабад" }, tone: null, age_min: 3 },
    { ...flat, number: 104, x: 49, y: 62, price_usd: 400, district: chilonzor, is_owner: false, tone: "same", age_min: 4 },
    { ...flat, number: 105, x: 44, y: 38, price_usd: 600, district: chilonzor, is_owner: null, in_all: false, age_min: 5 },
    // The $550 story label at (43.5, 55) wins this collision. The listing still belongs in the list.
    { ...flat, number: 106, x: 46.2, y: 55, price_usd: 700, in_rooms: false, age_min: 6 },
  ],
};

async function nearbyPins(page: Page) {
  await page.route("/api/pins/?deal=rent&locale=ru", (route) => route.fulfill({ json: rent }));
}

async function scrollToBeat(page: Page, share: number) {
  await page.locator("#landing-story").evaluate((section, share) => {
    const length = section.querySelector<HTMLElement>("[data-story-timeline]")!.offsetHeight - innerHeight;
    scrollTo({ top: scrollY + section.getBoundingClientRect().top + length * share, behavior: "instant" });
  }, share);
}

async function openMap(page: Page) {
  await page.goto("/?v=2&anim=off");
  const demo = phoneOf(page);
  await demo.phone.scrollIntoViewIfNeeded();
  await expect(demo.phone).toHaveAttribute("data-live", "true");
  await expect(demo.screen).not.toHaveAttribute("inert");
  await expect(demo.map).toHaveAttribute("data-shown", "true");
  await expect(demo.map.locator(".phone-map-note [data-demo-marker]")).toBeVisible();
  return demo;
}

async function expectFeed(feed: Locator, numbers: number[]) {
  await expect(feed).not.toHaveAttribute("inert");
  const cards = feed.getByRole("link");
  await expect(cards).toHaveCount(numbers.length);
  for (const [index, number] of numbers.entries()) await expect(cards.nth(index)).toHaveAttribute("href", listing(number));
}

test.beforeEach(async ({ page }) => {
  await stubMedia(page);
});

test("v1 ignores a tap during the show and hands the same map to the visitor at beat 2", async ({ page }) => {
  await nearbyPins(page);
  await page.goto("/?v=1&motion=raw");
  const story = page.locator("#landing-story");
  const { phone, screen, map, pin, card } = phoneOf(page);

  await expect(story).toHaveAttribute("data-step", "posts");
  await scrollToBeat(page, 0.85);
  await expect(story).toHaveAttribute("data-step", "map");
  await expect(story).toHaveAttribute("data-beat", "0");
  await expect(phone).toHaveRole("img");
  await expect(screen).toHaveAttribute("inert", "");
  await expect(map).toHaveCSS("opacity", "1");
  await expect(pin(101)).toBeInViewport({ ratio: 0.99 });
  await pin(101).evaluate((price) => price.focus());
  await expect(pin(101)).not.toBeFocused();
  // Use a real pointer at the price: locator.click() would wait for inert to go away.
  const box = (await pin(101).boundingBox())!;
  const x = box.x + box.width / 2;
  const y = box.y + box.height / 2;
  if (test.info().project.name === "landing-phone") await page.touchscreen.tap(x, y);
  else await page.mouse.click(x, y);
  await expect(card).toHaveAttribute("inert", "");
  await expect(map.locator("[data-chosen]")).toHaveCount(0);
  await expect(page).toHaveURL("/?v=1&motion=raw");
  expect(page.context().pages()).toHaveLength(1);

  await scrollToBeat(page, 0.95);
  await expect(story).toHaveAttribute("data-beat", "2");
  await expect(phone).toHaveRole("group");
  await expect(screen).not.toHaveAttribute("inert");
  await expect(pin(0)).toHaveAttribute("data-chosen", "true");
  await tap(pin(101));
  await expect(card.getByRole("link")).toHaveAttribute("href", listing(101));
  await scrollToBeat(page, 0.89);
  await expect(screen).toHaveAttribute("inert", "");
});

test("Tab skips the covered feed and reaches older prices, Enter and Space select, Escape returns", async ({ page }) => {
  // Thirty newer flats at one address occupy one label and fill the entire list.
  const newer = Array.from({ length: 30 }, (_, index) => ({ ...flat, number: 101 + index }));
  const older = { ...flat, number: 131, price_usd: 970, rooms: 3, age_min: 60, x: 85, y: 25 };
  await page.route("/api/pins/?deal=rent&locale=ru", (route) =>
    route.fulfill({ json: { source: "stub", pins: [...newer, older] } }));
  const { control, feed, pin, card } = await openMap(page);
  await expect(feed).toHaveAttribute("inert", "");
  await expect(feed.locator("a")).toHaveCount(30);
  await expect(feed.locator(`a[href="${listing(131)}"]`)).toHaveCount(0);
  await expect(pin(131)).not.toBeInViewport();
  await control("Без риелторов").focus();
  await page.keyboard.press("Tab");
  await expect(pin(0)).toBeFocused();
  for (const [number, key] of [[101, "Enter"], [131, "Space"]] as const) {
    await page.keyboard.press("Tab");
    await expect(pin(number)).toBeFocused();
    await expect(pin(number)).toBeInViewport({ ratio: 0.99 });
    await expect(pin(number)).toHaveAccessibleName(number === 101 ? /^\$500 · 2.комн\.$/ : /^\$970 · 3.комн\.$/);
    await page.keyboard.press(key);
    await expect(card.getByRole("link")).toBeFocused();
    await expect(card.getByRole("link")).toHaveAttribute("href", listing(number));
    await page.keyboard.press("Escape");
    await expect(card).toHaveAttribute("inert", "");
    await expect(pin(number)).toBeFocused();
  }
});

test("narrow v1 shows the short hint only over an uncovered live map", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await nearbyPins(page);
  await page.goto("/?v=1&motion=raw");
  await expect(page.locator("#landing-story")).toHaveAttribute("data-step", "posts");
  await scrollToBeat(page, 0.95);
  const { tab, control } = phoneOf(page);
  const hint = page.locator(".steps-try-short");
  await expect(hint).toBeVisible();
  await expect(hint).toBeInViewport({ ratio: 0.99 });
  await expect(page.locator(".steps-title")).toHaveCSS("opacity", "0");
  await tab("Избранное").click();
  await expect(hint).toBeHidden();
  await tab("Поиск").click();
  await expect(hint).toBeVisible();
  await control("Список").click();
  await expect(hint).toBeHidden();
});

test("a drag takes over the painted demo pan and scrolling back resets the plane", async ({ page }) => {
  await nearbyPins(page);
  await page.goto("/?v=1&motion=raw");
  const { phone, map, pin, screen } = phoneOf(page);
  const plane = map.locator(".phone-map-plane");
  await expect(pin(101)).toHaveCount(1);
  await scrollToBeat(page, 0.95);
  await expect(phone).toHaveAttribute("data-live", "true");
  // Pause the browser's own transition halfway, independently of the machine's frame rate.
  await expect.poll(() => plane.evaluate((node) => {
    const pan = node.getAnimations().find((item) => item instanceof CSSTransition && item.transitionProperty === "translate");
    if (!pan) return false;
    pan.pause();
    pan.currentTime = 450;
    return true;
  }), { intervals: [100], timeout: 8000 }).toBe(true);
  const box = (await map.boundingBox())!;
  const x = box.x + box.width / 2;
  const y = box.y + box.height / 2;
  const painted = (await plane.boundingBox())!;
  await page.mouse.move(x, y);
  await page.mouse.down();
  await expect(phone.locator(".phone-tap")).toHaveCount(0);
  await expect(plane).toHaveCSS("transition-duration", "0s");
  await page.mouse.move(x + 12, y);
  await page.mouse.up();
  const dragged = (await plane.boundingBox())!;
  expect(dragged.x - painted.x).toBeCloseTo(12, 0);
  expect(dragged.y - painted.y).toBeCloseTo(0, 0);

  await scrollToBeat(page, 0.89);
  await expect(screen).toHaveAttribute("inert", "");
  await expect(plane).toHaveCSS("translate", "none");
  await expect(pin(0)).toBeInViewport({ ratio: 0.99 });
});

test("v2 fades the scripted cursor before the map bar reaches the live beat", async ({ page }) => {
  await nearbyPins(page);
  await page.goto("/?v=2&anim=on");
  const story = page.locator("#landing-story");
  await expect(story).toHaveAttribute("data-step", "posts");
  const step = story.locator('[data-step-id="map"]');
  await step.click();
  await expect(step.locator(".step-bar")).toHaveCSS("animation-duration", "4.1s");
  await page.waitForFunction(() => document.querySelector(".phone-tap[data-fading]")?.getAnimations()
    .some((animation) => animation instanceof CSSTransition && animation.transitionProperty === "opacity"),
  undefined, { timeout: 5000 });
  await expect(story.locator(".phone-tap")).toHaveCount(0);
  await expect(story).toHaveAttribute("data-beat", "1");
  await expect(story).toHaveAttribute("data-beat", "2");
  await expect(story.locator(".phone-screen")).not.toHaveAttribute("inert");
});

test("prices leave the story pin clear and the selected card shows its facts and market tone", async ({ page }) => {
  await nearbyPins(page);
  const { map, pin, card, control, feed } = await openMap(page);
  await expect(map.locator("[data-number]")).toHaveText(["$550", "$500", "$800", "$450", "$400"]);
  await expect(pin(106)).toHaveCount(0);
  await expect(pin(101)).toHaveAttribute("data-tone", "good");
  await expect(pin(101)).toHaveCSS("color", "rgb(19, 128, 60)");
  await expect(pin(102)).toHaveAttribute("data-tone", "high");
  await expect(pin(102)).toHaveCSS("color", "rgb(180, 83, 10)");
  await expect(pin(103)).not.toHaveAttribute("data-tone");
  await tap(pin(101));
  await expect(pin(101)).toHaveAttribute("data-chosen", "true");
  await expect(card).toHaveAttribute("data-open", "true");
  const link = card.getByRole("link");
  await expect(link).toHaveAttribute("href", listing(101));
  await expect(link).toHaveAttribute("target", "_blank");
  await expect(link).toHaveAttribute("rel", "noopener");
  await expect(link.getByText("2-комн. квартира · 54 м² · 3/9 эт.", { exact: true })).toBeVisible();
  await expect(link.locator(".phone-mark")).toHaveText("−12% к рынку");
  await expect(link.locator(".phone-tag")).toBeVisible();
  await expect(link.locator(".phone-tag")).toHaveText("Ниже рынка");
  await expect(link.locator("[data-demo-marker]")).toBeVisible();
  await expect(link.locator("img")).toHaveCount(0);
  await tap(pin(102));
  await expect(link.locator(".phone-mark")).toHaveText("+20% к рынку");
  await expect(link.locator(".phone-tag")).toBeVisible();
  await expect(link.locator(".phone-tag")).toHaveText("Хозяин");
  await tap(pin(104));
  await expect(link.locator(".phone-mark")).toHaveText("≈ рынок");
  await tap(pin(103));
  await expect(link).toHaveAttribute("href", listing(103));
  await expect(link.locator(".phone-mark")).toHaveCount(0);
  await control("Список").click();
  await expectFeed(feed, [101, 102, 103, 104, 106]);
  await expect(feed.locator("[data-demo-marker]")).toBeVisible();
  await expect(feed.getByRole("link").first().locator(".phone-tag")).toHaveText("Ниже рынка");
});

test("a five-pixel drag moves the map without selecting a pin and the theme row opens nothing", async ({ page }) => {
  await nearbyPins(page);
  const { pin, card, tab, panel, sheet } = await openMap(page);
  await expect(pin(0)).toHaveAttribute("data-chosen", "true");
  const price = pin(101);
  await expect(price).toBeInViewport({ ratio: 0.99 });
  const box = (await price.boundingBox())!;
  const x = box.x + box.width / 2;
  const y = box.y + box.height / 2;
  await page.mouse.move(x, y);
  await page.mouse.down();
  await page.mouse.move(x + 5, y);
  await page.mouse.up();
  await expect.poll(async () => (await price.boundingBox())!.x - box.x).toBeCloseTo(5, 0);
  await expect(pin(0)).toHaveAttribute("data-chosen", "true");
  await expect(card.getByRole("link")).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web/);
  await tap(price);
  await expect(card.getByRole("link")).toHaveAttribute("href", listing(101));

  await tab("Настройки").click();
  await tap(panel.getByText("Тема", { exact: true }));
  await expect(panel.getByText("Как в Telegram", { exact: true })).toBeVisible();
  await expect(tab("Настройки")).toHaveAttribute("aria-current", "page");
  await expect(sheet).toHaveCount(0);
  await expect(page).toHaveURL("/?v=2&anim=off");
  expect(page.context().pages()).toHaveLength(1);
});

test("rooms, price, districts and owner filter the pins and list, with forecasts only for known filters", async ({ page, request }) => {
  const api = new URL(process.env.API_URL ?? "https://api.homi.loc/api/v1");
  expect(["127.0.0.1", "localhost", "api.homi.loc", "[::1]"]).toContain(api.hostname);
  const response = await request.get(`${api.href.replace(/\/$/, "")}/landing/live`, {
    headers: { "Accept-Language": "ru" }, maxRedirects: 0,
  });
  expect(response.status()).toBe(200);
  const live = await response.json();
  expect(live.meta.source).toBe("stub");

  await nearbyPins(page);
  const { map, feed, sheet, control } = await openMap(page);
  const footer = sheet.locator(".phone-sheet-foot");
  const show = footer.getByRole("button");
  async function expectForecast({ count, per_day }: { count: number; per_day: number }) {
    const flow = per_day >= 1 ? `≈${formatNumber(Math.round(per_day), "ru")} в день`
      : `${formatNumber(Math.round(per_day * 7), "ru")} за неделю`;
    await expect(footer.locator(".phone-hint")).toHaveText(`📡 Радар: ${flow}`);
    await expect(show).toHaveText(`Показать ${formatNumber(count, "ru")}`);
  }
  async function checkBoth(prices: string[], numbers: number[]) {
    await show.click();
    await expect(map).not.toHaveAttribute("inert");
    await expect(map.locator("[data-number]")).toHaveText(prices);
    await control("Список").click();
    await expectFeed(feed, numbers);
    await control("Карта").click();
    await control("Фильтры").click();
  }

  await control("Фильтры").click();
  await expectForecast(live.data.sheet.all);
  await button(sheet, "2").click();
  await expect(show).toHaveText("Показать");
  await expect(footer.locator(".phone-hint")).toBeEmpty();
  // A single room count uses in_rooms, including 105 and excluding 106.
  await checkBoth(["$550", "$500", "$450", "$400", "$600"], [101, 103, 104, 105]);
  await button(sheet, "до $500").click();
  await checkBoth(["$500", "$450", "$400"], [101, 103, 104]);
  await button(sheet, "Чиланзар").click();
  await button(sheet, "Мирабад").click();
  await checkBoth(["$500", "$400"], [101, 104]);
  await button(sheet, "Без риелторов").click();
  await checkBoth(["$500"], [101]);
  await button(sheet, "до $500").click();
  await expectForecast(live.data.sheet.demo);
  await checkBoth(["$550", "$500", "$600"], [101, 105]);
  await button(sheet, "Только хозяева").click();
  await checkBoth(["$500"], [101]);
});

test("the live map preloads sale once and both views reuse the stub pins across deal changes", async ({ page }) => {
  const saleRequests: string[] = [];
  page.on("request", (request) => {
    const url = new URL(request.url());
    if (/^\/api\/pins\/?$/.test(url.pathname) && url.searchParams.get("deal") === "sale") saleRequests.push(url.search);
  });
  const [rentResponse, saleResponse, { map, pin, feed, sheet, control }] = await Promise.all([
    page.waitForResponse("/api/pins/?deal=rent&locale=ru"),
    page.waitForResponse("/api/pins/?deal=sale&locale=ru"),
    openMap(page),
  ]);
  expect(rentResponse.status()).toBe(200);
  expect(saleResponse.status()).toBe(200);
  const rented: PhonePins = await rentResponse.json();
  const sale: PhonePins = await saleResponse.json();
  expect(rented.source).toBe("stub");
  expect(sale.source).toBe("stub");
  const prices = map.locator("[data-number]:not([data-tap])");
  await expect(prices.first()).toBeVisible();
  for (const price of await prices.all()) {
    const number = Number(await price.getAttribute("data-number"));
    const shown = rented.pins.find((row) => row.number === number);
    expect(shown?.in_all).toBe(true);
    await expect(price).toHaveText(formatMoney(shown!.price_usd, "ru"));
    expect(await price.getAttribute("data-tone")).toBe(shown!.tone);
  }
  const forSale = sale.pins.filter((row) => row.in_all);
  expect(forSale.length).toBeGreaterThan(0);

  await control("Фильтры").click();
  await button(sheet, "до $500").click();
  await button(sheet, "Показать").click();
  await control("Список").click();
  await control("Продажа").click();
  await expectFeed(feed, forSale.toSorted((a, b) => a.age_min - b.age_min).map((row) => row.number));
  await control("Аренда").click();
  await expect(control("Цена, $")).toBeVisible();
  await control("Продажа").click();
  await control("Карта").click();
  await expect(pin(forSale[0].number)).toHaveText(formatMoney(forSale[0].price_usd, "ru"));
  await expect(pin(0)).toHaveCount(0);
  await control("Фильтры").click();
  await expect(sheet.locator(".phone-sheet-foot .phone-hint")).toBeEmpty();
  await expect(button(sheet, "Показать")).toBeVisible();
  expect(saleRequests).toEqual(["?deal=sale&locale=ru"]);
});

test("favourites last for this page and the radar opens the two-district feed", async ({ page }) => {
  await nearbyPins(page);
  const { phone, pin, card, tab, panel, feed, control } = await openMap(page);
  await tap(pin(101));
  const heart = button(card, "В избранное");
  await heart.click();
  await expect(heart).toHaveAttribute("aria-pressed", "true");
  await tab("Избранное").click();
  await expect(panel.getByRole("link")).toHaveAttribute("href", listing(101));

  await tab("Радар").click();
  const tile = panel.getByRole("button", { name: /Чиланзар · Мирабад/ });
  await expect(tile).toContainText("Без риелторов");
  await expect(tile).toContainText(/≈[\d\s]+ в день|[\d\s]+ за неделю/);
  const toggle = panel.getByRole("switch", { name: "Присылать в чат" });
  await expect(toggle).toBeChecked();
  await toggle.click();
  await expect(toggle).not.toBeChecked();
  await expect(tile).toContainText("На паузе");
  await expect(panel.getByRole("link", { name: /Новый радар/ })).toHaveAttribute(
    "href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web--v[a-z0-9]{10}$/,
  );
  await tap(tile);
  await expect(tab("Поиск")).toHaveAttribute("aria-current", "page");
  await expect(control("Список")).toHaveAttribute("aria-pressed", "true");
  await expectFeed(feed, [101, 105]);
  await expect(feed.getByRole("button", { name: "В избранное", pressed: true })).toHaveCount(1);
  await tab("Избранное").click();
  await expect(panel.getByRole("link")).toHaveAttribute("href", listing(101));

  await page.reload();
  await phone.scrollIntoViewIfNeeded();
  await expect(phone).toHaveAttribute("data-live", "true");
  await tab("Избранное").click();
  await expect(panel.getByText("Здесь пока пусто")).toBeVisible();
  await expect(panel.getByRole("link")).toHaveCount(0);
});

for (const version of ["v2", "static"] as const) {
  test(`${version} under reduced motion lets the visitor use the map without the show`, async ({ page }) => {
    await nearbyPins(page);
    await page.emulateMedia({ reducedMotion: "reduce" });
    await page.goto(version === "v2" ? "/?v=2" : "/?v=1");
    await expect(page.locator("html")).toHaveAttribute("data-display", version);
    const { phone, screen, map, pin, card, control, sheet } = phoneOf(page);
    await phone.scrollIntoViewIfNeeded();
    if (version === "v2") {
      await expect(page.locator("html")).toHaveAttribute("data-simple", "");
      await expect(page.locator("#landing-story")).toHaveAttribute("data-step", "map");
      await expect(page.locator("#landing-story")).toHaveAttribute("data-beat", "2");
    } else {
      await expect(page.locator("#landing-story")).toHaveAttribute("data-step", "feed");
      await control("Карта").click();
    }
    await expect(screen).not.toHaveAttribute("inert");
    await expect(map).toHaveAttribute("data-shown", "true");
    await expect(phone.locator(".phone-tap")).toHaveCount(0);
    await tap(pin(101));
    await expect(card.getByRole("link")).toHaveAttribute("href", listing(101));
    const step = page.locator('[data-step-id="filters"]');
    await step.press("Enter");
    await expect(sheet).toBeFocused();
    await page.keyboard.press("Escape");
    await expect(step).toBeFocused();
    await expect(sheet).toHaveCount(0);
  });
}
