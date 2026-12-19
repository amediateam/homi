import { getLandingMessages } from "@homi/i18n";
import { expect, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { tashkentDistricts } from "../lib/landing/districts";
import { homes } from "./addresses";

const root = (page: Page) => page.locator("#vit");
const phone = () => test.info().project.name === "landing-phone";
const bot = "https://t.me/homi_ci_bot?startapp=";
const saleRequest = (url: URL) => url.pathname === "/api/pins/" && url.searchParams.get("deal") === "sale"
  && url.searchParams.get("view") === "showcase";

test.use({ reducedMotion: "reduce" });

async function openHome(page: Page, path = "/") {
  await stubMedia(page);
  const response = await page.goto(`${path}?v=1&s=campaign#vit`);
  expect(response?.status()).toBe(200);
  // The direct link replaces the server's ordinary submit button on hydration, also inside the closed dialog.
  await expect(root(page).locator("a.showcase-submit")).toHaveCount(1);
  return response!;
}

for (const [path, locale] of homes) {
  test(`vit-sale ${locale} has rent in the HTML and loads sale just once`, async ({ page }) => {
    const { vit, dist } = getLandingMessages(locale);
    const saleRequests: string[] = [];
    page.on("request", (request) => {
      if (saleRequest(new URL(request.url()))) saleRequests.push(request.url());
    });
    const response = await openHome(page, path);
    const block = root(page);
    const rent = await page.evaluate((html) => {
      const section = new DOMParser().parseFromString(html, "text/html").querySelector("#vit")!;
      return {
        links: Array.from(section.querySelectorAll(".showcase-row a"), (a) => a.getAttribute("href")),
        counts: Array.from(section.querySelectorAll("nav small"), (el) => el.textContent),
        about: section.querySelector(".showcase-about")?.textContent,
      };
    }, await response.text());
    expect(rent.about).toContain("@homi_ci_bot");
    expect(rent.links).toHaveLength(6);
    for (const link of rent.links) expect(link).toMatch(/^https:\/\/t\.me\/homi_ci_bot\?startapp=l_\d+-web$/);
    expect(rent.counts.length).toBeGreaterThan(0);
    const row = block.locator(".showcase-row a");
    const districts = block.getByRole("navigation").getByRole("link");
    await expect(block.getByRole("heading", { name: vit.h2 })).toBeVisible();
    await expect(block.getByRole("link", { name: vit.row.rent })).toHaveAttribute("href", bot + "f_rent-ctashkent-web");
    await expect(districts).toHaveCount(12);
    for (const [i, code] of tashkentDistricts.entries()) {
      await expect(districts.nth(i)).toHaveAttribute("href", bot + `f_rent-ctashkent-d${code}-web`);
      await expect(districts.nth(i)).toContainText(dist[code]);
    }
    expect(saleRequests).toHaveLength(0);
    const buy = block.getByRole("button", { name: vit.sale, exact: true });
    const first = page.waitForResponse((reply) => saleRequest(new URL(reply.url())));
    await buy.click();
    const sale = await first;
    expect(sale.status()).toBe(200);
    const answer = await sale.json();
    expect(answer.source).toBe("stub");
    expect(answer.cards).toHaveLength(2);
    await expect(buy).toHaveAttribute("aria-pressed", "true");
    await expect(row).toHaveCount(2);
    await expect(row.first()).toHaveAttribute("href", bot + `l_${answer.cards[0].number}-web`);
    await expect(block.getByRole("link", { name: vit.row.sale })).toHaveAttribute("href", bot + "f_sale-ctashkent-web");
    await expect(districts.first()).toHaveAttribute("href", bot + "f_sale-ctashkent-dyunusobod-web");
    expect(await block.locator("nav small").allTextContents()).not.toEqual(rent.counts);
    const options = block.locator('select[name="max"] option');
    await expect(options.last()).toHaveAttribute("value", "250000");
    await block.getByRole("button", { name: vit.rent, exact: true }).click();
    await expect(row).toHaveCount(6);
    await expect(options.last()).toHaveAttribute("value", "1500");
    await buy.click();
    await expect(row).toHaveCount(2);
    expect(saleRequests).toHaveLength(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });
}

test("vit-search encodes all four fields and resets just the budget for a purchase", async ({ page }) => {
  await openHome(page);
  const block = root(page);
  if (phone()) await block.getByRole("button", { name: /Где искать/ }).click();
  const form = block.getByRole("search", { name: "Поиск квартиры" });
  await form.getByRole("combobox", { name: "Где" }).selectOption("yunusobod");
  await form.getByRole("combobox", { name: "Комнаты" }).selectOption("2");
  await form.getByRole("combobox", { name: "Бюджет в месяц" }).selectOption("700");
  await form.getByRole("switch", { name: "Только хозяева" }).check();
  const submit = form.getByRole("link", { name: "Найти" });
  await expect(submit).toHaveAttribute("href", bot + "f_rent-ctashkent-dyunusobod-r2-m700-o-web");
  if (phone()) await block.getByRole("button", { name: "Закрыть" }).click();
  await block.getByRole("button", { name: "Купить" }).click();
  if (phone()) await block.getByRole("button", { name: /Где искать/ }).click();
  await expect(submit).toHaveAttribute("href", bot + "f_sale-ctashkent-dyunusobod-r2-o-web");
});

test("the two scroll buttons stop at the ends of the rent row", async ({ page }) => {
  await openHome(page);
  const block = root(page);
  const prev = block.getByRole("button", { name: "Назад" });
  const next = block.getByRole("button", { name: "Дальше" });
  const list = block.locator(".showcase-row");
  await expect(prev).toBeDisabled();
  await expect(next).toBeEnabled();
  const total = await list.locator("li").count();
  for (let i = 0; i < total && await next.isEnabled(); i++) {
    const before = await list.evaluate((node) => node.scrollLeft);
    await next.click();
    await expect.poll(() => list.evaluate((node) => node.scrollLeft)).toBeGreaterThan(before);
    // The row scrolls smoothly: let it settle before the next isEnabled(), or the button can turn disabled under the click.
    await expect.poll(async () => {
      const start = await list.evaluate((node) => node.scrollLeft);
      await page.waitForTimeout(120);
      return (await list.evaluate((node) => node.scrollLeft)) === start;
    }).toBe(true);
  }
  await expect(next).toBeDisabled();
  await expect(prev).toBeEnabled();
  await expect.poll(() => list.evaluate((node) => node.scrollWidth - node.clientWidth - node.scrollLeft)).toBeLessThanOrEqual(1);
  await prev.click();
  await expect(next).toBeEnabled();
});

test("vit-sheet-phone closes on Back, Escape, backdrop, cross and resize without losing the locale", async ({ page }) => {
  test.skip(!phone(), "the phone sheet at 390 px");
  await openHome(page, "/uz/");
  const { vit } = getLandingMessages("uz");
  const address = page.url();
  const block = root(page);
  const pill = block.getByRole("button", { name: vit.pill._ });
  const dialog = block.getByRole("dialog", { name: vit.sheet });
  for (const method of ["back", "escape", "backdrop", "cross", "resize"]) {
    await pill.click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole("search")).toBeFocused();
    await expect(page.locator("html")).toHaveCSS("overflow-y", "hidden");
    await expect(page.locator(".landing-dock")).toBeHidden();
    await expect(page).toHaveURL(address);
    if (method === "back") {
      await page.goBack();
      await expect(dialog).toBeHidden();
      await expect(pill).toBeFocused();
      await page.goForward();
      await expect(dialog).toBeVisible();
      await expect(dialog.getByRole("search")).toBeFocused();
      await expect(page).toHaveURL(address);
      await page.goBack();
    }
    if (method === "escape") await page.keyboard.press("Escape");
    if (method === "backdrop") await page.touchscreen.tap(24, 24);
    if (method === "cross") await dialog.getByRole("button", { name: vit.close }).click();
    if (method === "resize") await page.setViewportSize({ width: 761, height: 844 });
    await expect(dialog).toBeHidden();
    await expect.poll(() => page.evaluate(() => Boolean(history.state?.showcaseSheet))).toBe(false);
    await expect(page).toHaveURL(address);
    await expect(page.locator("html")).not.toHaveCSS("overflow-y", "hidden");
    await expect(method === "resize" ? block.getByRole("search") : pill).toBeFocused();
  }
  await page.getByRole("contentinfo").getByRole("button", { name: "English" }).click();
  await expect(page).toHaveURL(/\/en\/\?v=1&s=campaign#vit$/);
});

test("without JavaScript the form still points at a local 303 with the same filter", async ({ browser, baseURL, request }) => {
  const context = await browser.newContext({ baseURL, javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
  try {
    const page = await context.newPage();
    await stubMedia(page);
    await page.goto("/en/");
    const form = root(page).getByRole("search");
    await expect(form.getByRole("button", { name: "Search" })).toBeVisible();
    await expect(form).toHaveAttribute("action", "/api/showcase/");
    await form.locator('[name="d"]').selectOption("yunusobod");
    await form.locator('[name="rooms"]').selectOption("2");
    await form.locator('[name="max"]').selectOption("700");
    await form.getByRole("switch").check();
    const query = await form.evaluate((node) => new URLSearchParams(
      [...new FormData(node as HTMLFormElement)].map(([key, value]) => [key, String(value)]),
    ).toString());
    const redirect = await request.get(`/api/showcase/?${query}`, { maxRedirects: 0 });
    expect(redirect.status()).toBe(303);
    expect(redirect.headers().location).toBe(bot + "f_rent-ctashkent-dyunusobod-r2-m700-o-web");
  } finally {
    await context.close();
  }
});
