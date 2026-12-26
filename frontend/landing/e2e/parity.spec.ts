import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { expect, stubMedia, test } from "@homi/testing/playwright";
import type { components } from "@homi/types";
import type { APIRequestContext, Locator, Page } from "@playwright/test";

import liveFixture from "../../../backend/resources/fixtures/v1/landing/live.json";
import saleFixture from "../../../backend/resources/fixtures/v1/landing/pins.sale.json";
import { tashkentDistricts } from "../lib/landing/districts";
import { formatMoney, formatNumber } from "../lib/landing/format";
import { phoneMessages } from "../lib/landing/phoneMessages";
import type { PhonePin, PhonePins } from "../lib/landing/pins";
import type { ShowcaseRows } from "../lib/landing/showcase";
import { homes, pages } from "./addresses";
import { onPhone } from "./device";

// 03b §1.6 groups the scenarios without individual numbers. Expand the groups in table order, with ru, uz, en in each.
const ru = getLandingMessages("ru");
const bot = "https://t.me/homi_ci_bot";
const listing = (number: number) => `${bot}?startapp=l_${number}-web`;
const html = (page: Page) => page.locator("html");
const story = (page: Page) => page.locator("#landing-story");
const showcase = (page: Page) => page.locator("#vit");
const hint = (page: Page) => page.locator("#landing-language-hint");
const button = (root: Locator, name: string) => root.getByRole("button", { name, exact: true });

function phoneOf(page: Page) {
  const phone = page.locator("[data-phone]");
  const search = phone.locator(".phone-search");
  const map = search.locator(".phone-map");
  return {
    phone,
    screen: phone.locator(".phone-screen"),
    feed: search.locator(".phone-feed"),
    map,
    pin: (number: number) => map.locator(`[data-number="${number}"]`),
    card: map.locator(".phone-map-card"),
    sheet: phone.getByRole("dialog", { name: "Фильтры" }),
    control: (name: string) => button(search, name),
    tab: (name: string) => button(phone.locator(".phone-tabs"), name),
    panel: phone.locator(".phone-tab-screen"),
  };
}

// Same nearby stub prices as live-map.spec.ts, so the selected pins fit in both projects.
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
    { ...flat, number: 104, x: 49, y: 62, price_usd: 400, district: { code: "chilonzor", name: "Чиланзар" }, is_owner: false, tone: "same", age_min: 4 },
    { ...flat, number: 105, x: 44, y: 38, price_usd: 600, district: { code: "chilonzor", name: "Чиланзар" }, is_owner: null, in_all: false, age_min: 5 },
  ],
};

async function nearbyPins(page: Page) {
  await page.route("/api/pins/?deal=rent&locale=ru", (route) => route.fulfill({ json: rent }));
}

async function stubLive(request: APIRequestContext, locale: Locale) {
  const api = new URL(process.env.API_URL ?? "https://api.homi.loc/api/v1");
  expect(["127.0.0.1", "localhost", "api.homi.loc", "[::1]"]).toContain(api.hostname);
  const response = await request.get(`${api.href.replace(/\/$/, "")}/landing/live`, {
    headers: { "Accept-Language": locale }, maxRedirects: 0,
  });
  expect(response.status()).toBe(200);
  const answer = await response.json();
  expect(answer.meta.source).toBe("stub");
  return answer.data as components["schemas"]["LandingLiveResource"];
}

// The v1 scroll geometry from landing-versions.spec.ts.
async function scrollStory(page: Page, share: number, lock = false) {
  await story(page).evaluate((section, { share, lock }) => {
    const timeline = section.querySelector<HTMLElement>("[data-story-timeline]")!.offsetHeight;
    const length = timeline - innerHeight;
    const offset = lock ? length + 250 + (section.getBoundingClientRect().height - timeline - 250) * share : length * share;
    scrollTo({ top: scrollY + section.getBoundingClientRect().top + offset, behavior: "instant" });
  }, { share, lock });
}

async function openV1(page: Page, path = "/") {
  await page.goto(`${path}?v=1&motion=raw`);
  await expect(html(page)).toHaveAttribute("data-display", "v1");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
}

async function openMap(page: Page) {
  await page.goto("/?v=2&anim=off");
  const demo = phoneOf(page);
  await demo.phone.scrollIntoViewIfNeeded();
  await expect(demo.screen).not.toHaveAttribute("inert");
  await expect(demo.map).toHaveAttribute("data-shown", "true");
  await expect(demo.map.locator("[data-demo-marker]")).toBeVisible();
  return demo;
}

async function expectFeed(feed: Locator, numbers: number[]) {
  const cards = feed.getByRole("link");
  await expect(cards).toHaveCount(numbers.length);
  for (const [index, number] of numbers.entries()) {
    await expect(cards.nth(index)).toHaveAttribute("href", listing(number));
  }
}

function radarFlow(per_day: number) {
  const flow = per_day >= 1 ? `≈${formatNumber(Math.round(per_day), "ru")} в день`
    : `${formatNumber(Math.round(per_day * 7), "ru")} за неделю`;
  return `📡 Радар: ${flow}`;
}

async function expectForecast(sheet: Locator, { count, per_day }: { count: number; per_day: number }) {
  await expect(sheet.locator(".phone-sheet-foot .phone-hint")).toHaveText(radarFlow(per_day));
  await expect(button(sheet, `Показать ${formatNumber(count, "ru")}`)).toBeVisible();
}

async function tap(target: Locator) {
  if (onPhone()) await target.tap();
  else await target.click();
}

async function expectFullScene(page: Page, request: APIRequestContext, path: string, locale: Locale) {
  const copy = getLandingMessages(locale);
  const { phone: words } = phoneMessages(locale);
  const { phone, feed, map, pin, card } = phoneOf(page);
  await openV1(page, path);
  await expect(html(page)).toHaveAttribute("lang", locale);
  await expect(page.getByRole("heading", { name: copy.hero.kicker })).toBeVisible();
  await expect(page.locator(".landing-hero").getByRole("link", { name: copy.cta })).toBeVisible();
  await expect(page.locator("[data-post]")).toHaveCount(7);

  for (const [share, step] of [[0.35, "feed"], [0.78, "filters"], [0.89, "map"]] as const) {
    await scrollStory(page, share);
    await expect(story(page)).toHaveAttribute("data-step", step);
    await expect(page.locator(".steps-list").getByRole("button").filter({ hasText: copy.st[step]._ }))
      .toHaveAttribute("aria-current", "step");
    await expect(phone).toHaveRole("img");
    if (step === "feed") {
      const first = feed.locator(".phone-card").first();
      await expect(first.locator(".phone-price")).toContainText("$550");
      await expect(first.locator(".phone-price")).toContainText(words.perMonth);
      await expect(first).toContainText(copy.dist.chilonzor);
    } else if (step === "filters") {
      const sheet = phone.locator(".phone-sheet");
      await expect(sheet).toHaveAttribute("data-open", "true");
      await expect(sheet.locator("[data-tap='rooms-2']")).toHaveAttribute("aria-pressed", "true");
    } else {
      await expect(map).toHaveAttribute("data-shown", "true");
      await expect(pin(0)).toHaveAttribute("data-chosen", "true");
      await expect(card.locator(".phone-price")).toContainText("$550");
    }
  }

  const latest = (await stubLive(request, locale)).latest.slice(0, 4).reverse();
  expect(latest.length).toBeGreaterThan(0);
  await scrollStory(page, 0.9, true);
  await expect(story(page)).toHaveAttribute("data-step", "lock");
  const pushes = phone.locator(".phone-push");
  await expect(pushes).toHaveCount(latest.length);
  // V1 draws the lock screen inside the inert phone. The standalone live section owns the push links.
  for (const [index, { price_usd }] of latest.entries()) {
    await expect(pushes.nth(index)).toContainText(formatMoney(price_usd, locale));
  }
  await scrollStory(page, 0);
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  await expect(pushes).toHaveCount(0);
}

async function expectTimedHero(page: Page) {
  await page.goto("/?v=2&anim=on");
  await expect(html(page)).toHaveAttribute("data-display", "v2");
  await expect(story(page)).toHaveAttribute("data-step", "posts");
  const posts = page.locator("[data-post]").first();
  await expect(posts).toBeVisible();
  const enter = () => phoneOf(page).phone.evaluate((phone) =>
    scrollTo({ top: scrollY + phone.getBoundingClientRect().top - 110, behavior: "instant" }));
  await enter();
  await expect(html(page)).toHaveCSS("overflow-y", "hidden");
  await expect(story(page)).toHaveAttribute("data-step", "feed");
  await expect(posts).toBeHidden();
  await expect(html(page)).toHaveCSS("overflow-y", "visible");
  await expect(story(page)).toHaveAttribute("data-step", "filters");
  await expect(story(page)).toHaveAttribute("data-step", "map", { timeout: 12_000 });
  await expect(story(page)).toHaveAttribute("data-beat", "2", { timeout: 8000 });
  await expect(phoneOf(page).screen).not.toHaveAttribute("inert");

  await page.evaluate(() => scrollTo({ top: 0, behavior: "instant" }));
  await expect.poll(() => page.evaluate(() => scrollY)).toBe(0);
  await enter();
  await expect(phoneOf(page).phone).toBeInViewport();
  await expect(posts).toBeHidden();
  await expect(html(page)).toHaveCSS("overflow-y", "visible");
  await expect(story(page)).toHaveAttribute("data-beat", "2");
}

async function expectSale(page: Page, v1: boolean) {
  const saleReply = page.waitForResponse("/api/pins/?deal=sale&locale=ru");
  const rentReply = page.waitForResponse("/api/pins/?deal=rent&locale=ru");
  const demo = phoneOf(page);
  if (v1) {
    await openV1(page);
    await scrollStory(page, 0.95);
    await expect(demo.phone).toHaveAttribute("data-live", "true");
  } else {
    await openMap(page);
  }
  const [sale, rented] = await Promise.all([saleReply, rentReply]);
  expect(sale.status()).toBe(200);
  expect(rented.status()).toBe(200);
  const salePins: PhonePins = await sale.json();
  const rentPins: PhonePins = await rented.json();
  expect(salePins.source).toBe("stub");
  expect(rentPins.source).toBe("stub");
  const numbers = ({ pins }: PhonePins) => pins.filter((pin) => pin.in_all)
    .toSorted((a, b) => a.age_min - b.age_min).slice(0, 30).map(({ number }) => number);
  expect(numbers(salePins).length).toBeGreaterThan(0);
  expect(numbers(rentPins).length).toBeGreaterThan(0);
  await demo.control("Список").click();
  await demo.control("Продажа").click();
  await expect(demo.control("Продажа")).toHaveAttribute("aria-pressed", "true");
  await expectFeed(demo.feed, numbers(salePins));
  await demo.control("Карта").click();
  const expected = saleFixture.pins.filter((pin) => pin.in_all);
  await expect(demo.map.locator("[data-number]")).toHaveCount(expected.length);
  for (const { number, price_usd } of expected) {
    await expect(demo.pin(number)).toBeVisible();
    await expect(demo.pin(number)).toHaveText(formatMoney(price_usd, "ru"));
  }
  await expect(demo.pin(0)).toHaveCount(0);
  await demo.control("Список").click();
  await demo.control("Аренда").click();
  await expectFeed(demo.feed, numbers(rentPins));
}

test.beforeEach(async ({ page }) => {
  await stubMedia(page);
});

for (const [index, [path, locale]] of homes.entries()) {
  test(`SCN-0${index + 1} ${locale}-desktop`, async ({ page, request }) => {
    test.skip(onPhone(), "Desktop v1 scene");
    await expectFullScene(page, request, path, locale);
  });
}

for (const [index, [path, locale]] of homes.entries()) {
  test(`SCN-0${index + 4} ${locale}-phone-v1`, async ({ page, request }) => {
    test.skip(!onPhone(), "Phone with v1 forced");
    await expectFullScene(page, request, path, locale);
  });
}

for (const [index, [path, locale]] of homes.entries()) {
  test(`SCN-0${index + 7} ${locale}-desktop-live`, async ({ page }) => {
    test.skip(onPhone(), "Desktop live map after v1");
    const rentReply = page.waitForResponse(`/api/pins/?deal=rent&locale=${locale}`);
    await openV1(page, path);
    await scrollStory(page, 0.95);
    const demo = phoneOf(page);
    await expect(demo.phone).toHaveRole("group");
    // Stop the demo finger before it replaces the first card from 03b LND-008.
    await demo.control(phoneMessages(locale).phone.map).focus();
    const copy = getLandingMessages(locale);
    await expect(demo.pin(0)).toHaveAttribute("data-chosen", "true");
    await expect(demo.card.locator(".phone-price")).toContainText("$550");
    await expect(demo.card).toContainText(copy.phone.flat.replace("{n}", "2"));
    await expect(demo.card.locator(".phone-hint")).toContainText(copy.dist.chilonzor);
    await expect(demo.map.locator("[data-demo-marker]")).toBeVisible();
    const response = await rentReply;
    expect(response.status()).toBe(200);
    const pins: PhonePins = await response.json();
    expect(pins.source).toBe("stub");
    const first = demo.map.locator("[data-number]:not([data-tap])").first();
    await expect(first).toBeVisible();
    const number = Number(await first.getAttribute("data-number"));
    const row = pins.pins.find((pin) => pin.number === number);
    expect(row?.in_all).toBe(true);
    await expect(first).toHaveText(formatMoney(row!.price_usd, locale));
    await expect(demo.card.getByRole("link")).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web--v[a-z0-9]{10}$/);
  });
}

test("SCN-10 ru-phone-v2-hero", async ({ page }) => {
  test.skip(!onPhone(), "Phone v2");
  await expectTimedHero(page);
});

test("SCN-11 ru-desktop-v2-hero", async ({ page }) => {
  test.skip(onPhone(), "Desktop with v2 forced");
  await expectTimedHero(page);
});

test("SCN-12 live-phone-v1", async ({ page }) => {
  test.skip(!onPhone(), "Live v1 on a touch phone");
  await nearbyPins(page);
  await openV1(page);
  const { screen, pin, map, card } = phoneOf(page);
  await scrollStory(page, 0.85);
  await expect(story(page)).toHaveAttribute("data-beat", "0");
  await expect(screen).toHaveAttribute("inert", "");
  await expect(pin(101)).toBeInViewport({ ratio: 0.99 });
  const box = (await pin(101).boundingBox())!;
  await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
  await expect(map.locator("[data-chosen]")).toHaveCount(0);
  await scrollStory(page, 0.95);
  await expect(story(page)).toHaveAttribute("data-beat", "2");
  await expect(screen).not.toHaveAttribute("inert");
  await tap(pin(101));
  await expect(card.getByRole("link")).toHaveAttribute("href", listing(101));
  await scrollStory(page, 0.89);
  await expect(screen).toHaveAttribute("inert", "");
});

test("SCN-13 deal-sale", async ({ page }) => {
  test.skip(onPhone(), "Desktop deal switch");
  await expectSale(page, false);
});

test("SCN-14 deal-sale-phone-v1", async ({ page }) => {
  test.skip(!onPhone(), "Phone deal switch after v1");
  await expectSale(page, true);
});

test("SCN-15 sheet-filters", async ({ page, request }) => {
  await nearbyPins(page);
  const { control, sheet, map, feed } = await openMap(page);
  const { sheet: counts } = await stubLive(request, "ru");
  await control("Фильтры").click();
  await expectForecast(sheet, counts.all);
  for (const choice of ["2", "Чиланзар", "Мирабад", "Без риелторов"]) {
    await button(sheet, choice).click();
  }
  await expectForecast(sheet, counts.demo);
  await button(sheet, "до $500").click();
  await expect(sheet.locator(".phone-sheet-foot .phone-hint")).toBeEmpty();
  await button(sheet, "Показать").click();
  await expect(map.locator("[data-number]")).toHaveText(["$500"]);
  await control("Список").click();
  await expectFeed(feed, [101]);
});

test("SCN-16 sheet-toggles", async ({ page }) => {
  await nearbyPins(page);
  const { control, sheet, feed } = await openMap(page);
  await control("Фильтры").click();
  for (const rooms of ["2", "3"]) await button(sheet, rooms).click();
  await expect(button(sheet, "2")).toHaveAttribute("aria-pressed", "true");
  await expect(button(sheet, "3")).toHaveAttribute("aria-pressed", "true");
  await button(sheet, "3").click();
  await expect(button(sheet, "Любые")).toHaveAttribute("aria-pressed", "true");
  for (const choice of ["2", "Чиланзар", "Мирабад", "Без риелторов"]) {
    await button(sheet, choice).click();
  }
  await sheet.locator(".phone-sheet-foot").getByRole("button").click();
  await control("Список").click();
  await expectFeed(feed, [101, 105]);
  await control("Фильтры").click();
  await button(sheet, "Только хозяева").click();
  await button(sheet, "Показать").click();
  await expectFeed(feed, [101]);
});

test("SCN-17 sheet-sale", async ({ page }) => {
  const { control, sheet, pin } = await openMap(page);
  const presets = sheet.getByRole("button", { name: /^до \$/ });
  const priceLabel = (amount: number) => `до ${formatMoney(amount, "ru")}`;
  await control("Фильтры").click();
  await expect(button(sheet, "Продажа")).toBeDisabled();
  await button(sheet, "до $500").click();
  await button(sheet, "Показать").click();
  await control("Продажа").click();
  await expect(control("Продажа")).toHaveAttribute("aria-pressed", "true");
  await expect(pin(0)).toHaveCount(0);
  await control("Фильтры").click();
  await expect(button(sheet, "Продажа")).toHaveAttribute("aria-pressed", "true");
  await expect(button(sheet, "Аренда")).toBeDisabled();
  await expect(presets).toHaveText([40_000, 60_000, 80_000, 100_000, 150_000, 200_000].map(priceLabel));
  await expect(button(sheet, priceLabel(40_000))).toHaveAttribute("aria-pressed", "false");
  const footer = sheet.locator(".phone-sheet-foot");
  await expect(footer.locator(".phone-hint")).toBeEmpty();
  await expect(button(footer, "Показать")).toBeVisible();
  await button(sheet, priceLabel(40_000)).click();
  await button(footer, "Показать").click();
  await control("Аренда").click();
  await control("Фильтры").click();
  await expect(button(sheet, "Аренда")).toHaveAttribute("aria-pressed", "true");
  await expect(presets).toHaveText([300, 400, 500, 600, 800, 1000, 1500].map(priceLabel));
  await expect(button(sheet, "до $500")).toHaveAttribute("aria-pressed", "false");
});

test("SCN-18 pin-card", async ({ page }) => {
  await nearbyPins(page);
  const { pin, card } = await openMap(page);
  await expect(pin(101)).toHaveAccessibleName("$500 · 2‑комн.");
  await expect(pin(101)).toHaveAttribute("data-tone", "good");
  await tap(pin(101));
  await expect(pin(101)).toHaveAttribute("data-chosen", "true");
  const link = card.getByRole("link");
  await expect(link).toHaveAttribute("href", listing(101));
  await expect(link).toHaveAttribute("target", "_blank");
  await expect(link).toContainText("2-комн. квартира · 54 м² · 3/9 эт.");
  await expect(link).toContainText("−12% к рынку");
});

test("SCN-19 pin-other", async ({ page }) => {
  await nearbyPins(page);
  const { pin, card } = await openMap(page);
  const link = card.getByRole("link");
  await expect(link).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web--v[a-z0-9]{10}$/);
  await tap(pin(101));
  await expect(link).toHaveAttribute("href", listing(101));
  await tap(pin(103));
  await expect(pin(101)).not.toHaveAttribute("data-chosen");
  await expect(pin(103)).toHaveAttribute("data-chosen", "true");
  await expect(link).toHaveAttribute("href", listing(103));
  await expect(link).toContainText("Юнусабад");
  await expect(link.locator(".phone-mark")).toHaveCount(0);
});

test("SCN-20 sub-switch", async ({ page, request }) => {
  await nearbyPins(page);
  const { tab, panel, feed } = await openMap(page);
  const { sheet: { demo } } = await stubLive(request, "ru");
  const flow = radarFlow(demo.per_day);
  await tab("Радар").click();
  const tile = panel.getByRole("button", { name: /Чиланзар · Мирабад/ });
  const toggle = panel.getByRole("switch", { name: "Присылать в чат" });
  await expect(toggle).toBeChecked();
  await expect(tile).toContainText(flow);
  await toggle.click();
  await expect(toggle).not.toBeChecked();
  await expect(tile).toContainText("На паузе");
  await toggle.click();
  await expect(toggle).toBeChecked();
  await expect(tile).toContainText(flow);
  await tap(tile);
  await expect(tab("Поиск")).toHaveAttribute("aria-current", "page");
  await expectFeed(feed, [101, 105]);
});

test("SCN-21 owner-agent", async ({ page }) => {
  await page.goto("/?v=2&anim=off");
  const block = page.getByRole("region", { name: ru.or2.title });
  const toggle = block.getByRole("switch");
  const active = block.locator('.comparison-sets > [aria-hidden="false"]');
  const prices = active.locator(".comparison-price");
  await expect(toggle).not.toBeChecked();
  await expect(active).toContainText(ru.or2.lead.owner);
  await expect(prices).toHaveText(["$650 · Чиланзар", "$550 · Мирзо-Улугбек", "$850 · Юнусабад"]);
  await toggle.press("Space");
  await expect(toggle).toBeChecked();
  await expect(active).toContainText(ru.or2.lead.agent);
  await expect(prices).toHaveText(["$550 · Чиланзар", "$750 · Яккасарай", "$700 · Шайхантахур"]);

  // The comparison is independent of the cabinet. The adjacent call to owners is checked with the cabinet on.
  await expect(page.locator(".owners").getByRole("link", { name: ru.own.cta }))
    .toHaveAttribute("href", pages.owners.ru);
  const owners = await page.goto(`${pages.owners.ru}?s=tenant`);
  expect(owners?.status()).toBe(200);
  await expect(page).toHaveURL(/\/sdat-kvartiru\/\?s=tenant$/);
  await expect(page.getByRole("main").getByRole("link", { name: ru.owners.list, exact: true }))
    .toHaveAttribute("href", `${bot}?startapp=owner_new`);
});

test("SCN-22 qr-close", async ({ page }) => {
  test.skip(onPhone(), "Floating QR requires a wide screen and a fine pointer");
  await page.emulateMedia({ reducedMotion: "reduce" });
  await page.goto("/?v=1");
  const floating = page.locator(".landing-floating-qr");
  await expect(floating).toBeHidden();
  const passStory = () => story(page).evaluate((section) =>
    scrollTo({ top: scrollY + section.getBoundingClientRect().bottom + 24, behavior: "instant" }));
  await passStory();
  const aside = page.getByRole("complementary", { name: ru.qr.aside });
  await expect(aside.getByRole("link", { name: ru.qr.aside })).toHaveAttribute("href", bot);

  const final = page.getByRole("region", { name: ru.final.h2 });
  await final.scrollIntoViewIfNeeded();
  await expect(final.getByRole("link", { name: ru.qr.aside })).toBeInViewport();
  // The frame hands off to the final QR through visibility. There is no animated morph to inspect.
  await expect(floating).toBeHidden();
  await passStory();
  await button(aside, ru.qr.close).click();
  await expect(floating).toBeHidden();
  await final.scrollIntoViewIfNeeded();
  await expect(page.locator(".landing-dock")).toBeHidden();
  await passStory();
  await expect(page.locator(".landing-dock")).toBeVisible();
  await expect(floating).toBeHidden();
});

async function expectStatic(page: Page, path: string, locale: Locale) {
  await page.emulateMedia({ reducedMotion: "reduce" });
  await page.goto(`${path}?v=1`);
  const copy = getLandingMessages(locale);
  await expect(html(page)).toHaveAttribute("lang", locale);
  await expect(html(page)).toHaveAttribute("data-display", "static");
  for (const name of [copy.hero.kicker, copy.app.h2, copy.vit.h2, copy.lock.h2,
    copy.or2.title, copy.own.h2, copy.pc.h2, copy.faq.h2, copy.final.h2]) {
    await expect(page.getByRole("heading", { name, exact: true })).toBeVisible();
  }
  const post = page.locator("[data-post]").first();
  await expect(post).toBeVisible();
  await expect(post).toHaveCSS("animation-name", "none");
  await expect(story(page)).toHaveAttribute("data-step", "feed");
  await expect(phoneOf(page).screen).not.toHaveAttribute("inert");
  await page.locator(".steps-list").getByRole("button").filter({ hasText: copy.st.filters._ }).click();
  await expect(phoneOf(page).phone.locator(".phone-sheet")).toHaveAttribute("data-open", "true");
  await expect(page.locator(".story-lock")).toBeHidden();
  await expect(page.locator(".phone-tap")).toHaveCount(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}

for (const [index, [path, locale]] of homes.entries()) {
  test(`SCN-${index + 23} ${locale}-desktop-static`, async ({ page }) => {
    test.skip(onPhone(), "Desktop reduced-motion layout");
    await expectStatic(page, path, locale);
  });
}

for (const [index, [path, locale]] of homes.entries()) {
  test(`SCN-${index + 26} ${locale}-phone-static`, async ({ page }) => {
    test.skip(!onPhone(), "Phone reduced-motion layout");
    await expectStatic(page, path, locale);
  });
}

async function openShowcase(page: Page, path = "/") {
  await page.emulateMedia({ reducedMotion: "reduce" });
  const response = await page.goto(`${path}?v=1&s=campaign#vit`);
  expect(response?.status()).toBe(200);
  const block = showcase(page);
  await expect(block.locator("a.showcase-submit")).toHaveCount(1);
  return block;
}

async function expectShowcaseSale(page: Page, locale: "ru" | "uz") {
  const { vit, dist, foot } = getLandingMessages(locale);
  const block = await openShowcase(page, locale === "ru" ? "/" : "/uz/");
  const row = block.locator(".showcase-row");
  const cards = row.getByRole("link");
  const districts = block.getByRole("navigation", { name: foot.districts });
  async function expectCounts(deal: "rent" | "sale") {
    const rows = liveFixture.showcase[deal];
    await expect(districts.locator("small")).toHaveCount(rows.length);
    // The list always has the fixed districts; one more of HOMI's reference stands there only with a count.
    const listed = Object.entries(dist).filter(([code]) =>
      tashkentDistricts.some((fixed) => fixed === code) || rows.some(({ district_code }) => district_code === code));
    await expect(districts.getByRole("link")).toHaveCount(listed.length);
    for (const [code, label] of listed) {
      const link = districts.getByRole("link").filter({ hasText: label });
      await expect(link).toHaveAttribute("href", `${bot}?startapp=f_${deal}-ctashkent-d${code}-web`);
      const row = rows.find(({ district_code }) => district_code === code);
      const count = link.locator("small");
      if (row) {
        await expect(count).toBeVisible();
        await expect(count).toHaveText(new RegExp(`^${row.count}\\s`));
      } else {
        await expect(count).toHaveCount(0);
      }
    }
  }
  await expect(block.getByRole("heading", { name: vit.h2 })).toBeVisible();
  await expect(cards).toHaveCount(6);
  await expectCounts("rent");
  const next = button(block, vit.next);
  const prev = button(block, vit.prev);
  await expect(prev).toBeDisabled();
  await next.click();
  await expect.poll(() => row.evaluate((element) => element.scrollLeft)).toBeGreaterThan(0);
  await expect(prev).toBeEnabled();
  await prev.click();
  await expect(prev).toBeDisabled();

  const [response] = await Promise.all([
    page.waitForResponse(`/api/pins/?deal=sale&locale=${locale}&view=showcase`),
    button(block, vit.sale).click(),
  ]);
  expect(response.status()).toBe(200);
  const sale: ShowcaseRows = await response.json();
  expect(sale.source).toBe("stub");
  expect(sale.cards).toHaveLength(2);
  const firstSale = sale.cards[0];
  expect(firstSale.facts).toMatch(/\S/);
  expect(firstSale.age).toMatch(/\S/);
  await expect(button(block, vit.sale)).toHaveAttribute("aria-pressed", "true");
  await expect(cards).toHaveCount(2);
  await expect(cards.first()).toHaveAttribute("href", listing(firstSale.number));
  await expect(cards.first()).toContainText(firstSale.facts);
  await expect(cards.first()).toContainText(firstSale.age!);
  await expect(block.getByRole("link", { name: vit.row.sale })).toHaveAttribute("href", `${bot}?startapp=f_sale-ctashkent-web`);
  await expectCounts("sale");
  if (onPhone()) await block.getByRole("button", { name: vit.pill._ }).click();
  const form = block.getByRole("search", { name: vit.search });
  await expect(form.getByRole("combobox", { name: vit.budget.sale })).toBeVisible();
  await expect(form.locator('select[name="max"] option').last()).toHaveAttribute("value", "250000");
}

test("SCN-29 vit-sale", async ({ page }) => {
  test.skip(onPhone(), "Russian desktop showcase");
  await expectShowcaseSale(page, "ru");
});

test("SCN-30 vit-sale-uz-phone", async ({ page }) => {
  test.skip(!onPhone(), "Uzbek phone showcase");
  await expectShowcaseSale(page, "uz");
  await expect(page).toHaveURL(/\/uz\/\?v=1&s=campaign#vit$/);
});

test("SCN-31 vit-search", async ({ page }) => {
  const { vit } = ru;
  const block = await openShowcase(page);
  if (onPhone()) await block.getByRole("button", { name: vit.pill._ }).click();
  const form = block.getByRole("search", { name: vit.search });
  await form.getByRole("combobox", { name: vit.where }).selectOption("yunusobod");
  await form.getByRole("combobox", { name: vit.rooms }).selectOption("2");
  await form.getByRole("combobox", { name: vit.budget._ }).selectOption("700");
  await form.getByRole("switch", { name: vit.owners._ }).check();
  // DEC-95 replaces the legacy SEO result with the WP-62 launch payload.
  await expect(form.getByRole("link", { name: vit.go }))
    .toHaveAttribute("href", `${bot}?startapp=f_rent-ctashkent-dyunusobod-r2-m700-o-web`);
});

test("SCN-32 vit-sheet-phone", async ({ page }) => {
  test.skip(!onPhone(), "Showcase search sheet at 390 px");
  const { vit } = ru;
  const block = await openShowcase(page);
  const pill = block.getByRole("button", { name: vit.pill._ });
  const dialog = block.getByRole("dialog", { name: vit.sheet });
  const address = page.url();
  for (const close of ["cross", "back"]) {
    await pill.click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole("search")).toBeFocused();
    await expect(html(page)).toHaveCSS("overflow-y", "hidden");
    if (close === "cross") await button(dialog, vit.close).click();
    else await page.goBack();
    await expect(dialog).toBeHidden();
    await expect(html(page)).not.toHaveCSS("overflow-y", "hidden");
    await expect.poll(() => page.evaluate(() => Boolean(history.state?.showcaseSheet))).toBe(false);
    await expect(pill).toBeFocused();
    await expect(page).toHaveURL(address);
  }
});

// The preferences are installed before the inline language script runs (landing-language.spec.ts).
async function languagePreferences(page: Page, languages: string[], stored?: Locale) {
  await page.addInitScript(({ languages, stored }) => {
    Object.defineProperty(navigator, "languages", { get: () => languages });
    if (stored) localStorage.setItem("homi-landing-lang", stored);
  }, { languages, stored });
}

async function expectBrowserHint(page: Page, language: string) {
  await languagePreferences(page, [language]);
  await page.goto("/?lang=xx&s=Insta_1&utm_source=tg#main");
  await expect(page).toHaveURL(/\/\?lang=xx&s=Insta_1&utm_source=tg#main$/);
  await expect(html(page)).toHaveAttribute("lang", "ru");
  await expect(hint(page)).toBeVisible();
  await expect(hint(page).getByRole("link", { name: "Oʻzbek tilida ochish" }))
    .toHaveAttribute("href", /\/uz\/\?s=Insta_1&utm_source=tg#main$/);
  await expect(hint(page).getByRole("link", { name: "Open in English" }))
    .toHaveAttribute("href", /\/en\/\?s=Insta_1&utm_source=tg#main$/);
}

async function chooseLanguage(page: Page, from: Locale, to: Locale) {
  await page.getByRole("banner").getByRole("button", { name: new RegExp(`^${from.toUpperCase()} —`) }).click();
  await page.getByRole("menuitemradio", { name: getLandingMessages(to).lang.name }).click();
}

async function expectSwitchedHome(page: Page, request: APIRequestContext, locale: "uz" | "en") {
  const copy = getLandingMessages(locale);
  await expect(page).toHaveURL(new URL(`/${locale}/?s=Insta_1#main`, page.url()).href);
  await expect(html(page)).toHaveAttribute("lang", locale);
  await expect(hint(page)).toBeHidden();
  expect(await page.evaluate(() => localStorage.getItem("homi-landing-lang"))).toBe(locale);
  await expect(page.getByRole("banner").getByRole("link", { name: "HOMI" })).toHaveAttribute("href", `/${locale}/`);
  await expect(page.getByRole("contentinfo").getByRole("link", { name: copy.foot.privacy }))
    .toHaveAttribute("href", pages.privacy[locale]);

  const ownerTabs = page.getByRole("navigation", { name: copy.top.tabs_aria });
  await expect(ownerTabs.getByRole("link", { name: copy.top.rent_out, exact: true })).toHaveAttribute("href", pages.owners[locale]);
  await expect(page.locator(".owners").getByRole("link", { name: copy.own.cta })).toHaveAttribute("href", pages.owners[locale]);
  await expect(page.getByRole("contentinfo").getByRole("link", { name: copy.foot.owners.list }))
    .toHaveAttribute("href", pages.owners[locale]);

  await expect(page.locator("#landing-hero-cta")).toHaveAttribute("href", /^https:\/\/t\.me\/homi_ci_bot\?start=s_web_insta_1--v[a-z0-9]{10}$/);
  await expect(page.getByRole("contentinfo").getByRole("link", { name: copy.foot.map }))
    .toHaveAttribute("href", "https://www.openstreetmap.org/copyright");
  const local = await page.locator("a[href], img[src]").evaluateAll((elements) =>
    Array.from(new Set(elements.flatMap((element) => {
      const url = new URL(element instanceof HTMLAnchorElement ? element.href : (element as HTMLImageElement).src);
      if (url.origin !== location.origin) return [];
      url.hash = "";
      return [url.href];
    }))));
  const required = [`/${locale}/`, pages.owners[locale], pages.privacy[locale], "/logo.svg"];
  expect(local).toEqual(expect.arrayContaining(required.map((path) => new URL(path, page.url()).href)));
  await Promise.all(local.map(async (url) => {
    const response = await request.get(url, { maxRedirects: 0 });
    expect(response.status(), url).toBe(200);
  }));
}

test("SCN-33 browser-uz", async ({ page }) => {
  await expectBrowserHint(page, "uz-Latn");
});

test("SCN-34 browser-en", async ({ page }) => {
  test.skip(onPhone(), "Desktop English browser");
  await expectBrowserHint(page, "en-US");
});

test("SCN-35 browser-kk", async ({ page }) => {
  await languagePreferences(page, ["en-US", "kk-KZ"]);
  await page.goto("/");
  await expect(page).toHaveURL(new URL("/", page.url()).href);
  await expect(html(page)).toHaveAttribute("lang", "ru");
  await expect(hint(page)).toBeHidden();
});

test("SCN-36 query-lang-en", async ({ page, request, baseURL }) => {
  const path = "/?lang=en&s=Insta_1";
  const response = await request.get(path, { maxRedirects: 0 });
  expect(response.status()).toBe(307);
  expect(new URL(response.headers().location, baseURL).pathname).toBe("/en/");
  await page.goto(path + "#main");
  await expect(page).toHaveURL(new URL("/en/?s=Insta_1#main", baseURL).href);
  await expect(html(page)).toHaveAttribute("lang", "en");
});

test("SCN-37 stored-lang-uz", async ({ page }) => {
  await languagePreferences(page, ["en-US"], "uz");
  await page.goto("/?s=Insta_1#main", { waitUntil: "commit" });
  await expect(page).toHaveURL(/\/uz\/\?s=Insta_1#main$/);
  await expect(html(page)).toHaveAttribute("lang", "uz");
  await expect(hint(page)).toBeHidden();
});

test("SCN-38 menu-lang-uz", async ({ page, request }) => {
  await page.goto("/?lang=ru&s=Insta_1#main");
  await chooseLanguage(page, "ru", "uz");
  await expectSwitchedHome(page, request, "uz");
});

test("SCN-39 menu-lang-en-from-uz", async ({ page, request }) => {
  await page.goto("/uz/?s=Insta_1#main");
  await chooseLanguage(page, "uz", "en");
  await expectSwitchedHome(page, request, "en");
});

test("SCN-40 browser-en-phone", async ({ page }) => {
  test.skip(!onPhone(), "English browser on a phone");
  await expectBrowserHint(page, "en-US");
});

test("SCN-41 browser-en-menu-uz", async ({ page, request }) => {
  await languagePreferences(page, ["en-US"]);
  await page.goto("/?s=Insta_1#main");
  await expect(hint(page)).toBeVisible();
  await chooseLanguage(page, "ru", "uz");
  await expectSwitchedHome(page, request, "uz");
});

async function expectAttribution(page: Page, query: string, tag: string) {
  await page.emulateMedia({ reducedMotion: "reduce" });
  await page.goto(`/?v=1&${query}`);
  const hero = page.locator("#landing-hero-cta");
  await expect(hero).toHaveAttribute("href", new RegExp(`\\?start=s_web_${tag}--v[a-z0-9]{10}$`));
  const href = (await hero.getAttribute("href"))!;
  const destination = new URL(href);
  expect(destination.origin + destination.pathname).toBe(bot);
  await expect(page.locator("#landing-final-cta")).toHaveAttribute("href", href);
  await expect(page.locator(".landing-dock a")).toHaveAttribute("href", href);
  const demo = phoneOf(page);
  await demo.phone.scrollIntoViewIfNeeded();
  await demo.tab("Радар").click();
  await expect(demo.panel.getByRole("link", { name: /Новый радар/ })).toHaveAttribute("href", href);
  await expect.poll(() => page.locator(`a[href^="${bot}?start=s_web"]`).evaluateAll((links) =>
    [...new Set(links.map((link) => (link as HTMLAnchorElement).href))])).toEqual([href]);
  await expect(page.locator("#landing-final-qr")).toHaveAttribute("href", bot);
}

test("SCN-42 source-tag", async ({ page }) => {
  await expectAttribution(page, "s=Insta_1", "insta_1");
});

test("SCN-43 source-tag-chatgpt", async ({ page }) => {
  await expectAttribution(page, "utm_source=chatgpt.com", "chatgpt-com");
});

async function expectPrivacy(page: Page, locale: "ru" | "uz", suffix = "") {
  const copy = getLandingMessages(locale).privacy;
  await expect(page).toHaveURL(new URL(pages.privacy[locale] + suffix, page.url()).href);
  await expect(html(page)).toHaveAttribute("lang", locale);
  const main = page.getByRole("main");
  await expect(main.getByRole("heading", { level: 1, name: copy.title })).toBeVisible();
  await expect(main.getByText(copy.purpose, { exact: true })).toBeVisible();
  await expect(main.getByText(copy.modelLog, { exact: true })).toBeVisible();
  await expect(main.getByRole("heading", { level: 2 })).toHaveCount(5);
  await expect(main.getByRole("link", { name: copy.home })).toHaveAttribute("href", locale === "ru" ? "/" : "/uz/");
  await expect(hint(page)).toHaveCount(0);
}

test("SCN-44 privacy-ru", async ({ page }) => {
  const response = await page.goto("/privacy.html");
  expect(response?.status()).toBe(200);
  expect((await response?.request().redirectedFrom()?.response())?.status()).toBe(308);
  await expectPrivacy(page, "ru");
});

test("SCN-45 privacy-uz", async ({ page, request, baseURL }) => {
  const path = "/privacy/?lang=uz&s=campaign";
  const response = await request.get(path, { maxRedirects: 0 });
  expect(response.status()).toBe(307);
  expect(new URL(response.headers().location, baseURL).href).toBe(new URL("/uz/privacy/?s=campaign", baseURL).href);
  await page.goto(path);
  await expectPrivacy(page, "uz", "?s=campaign");
});

test("SCN-46 privacy-en-browser", async ({ page }) => {
  await languagePreferences(page, ["en-GB"]);
  const response = await page.goto(pages.privacy.ru);
  expect(response?.status()).toBe(200);
  await expectPrivacy(page, "ru");
});

test("SCN-47 privacy-stored-uz", async ({ page }) => {
  await languagePreferences(page, ["en-GB"], "uz");
  await page.goto("/privacy/?s=test#main", { waitUntil: "commit" });
  await expectPrivacy(page, "uz", "?s=test#main");
});
