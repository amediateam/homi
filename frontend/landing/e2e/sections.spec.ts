import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { expect, test } from "@homi/testing/playwright";
import type { components } from "@homi/types";
import type { APIRequestContext } from "@playwright/test";

import { canonicalDistrict } from "../lib/landing/districts";
import { formatMoney, formatNumber } from "../lib/landing/format";
import { homes } from "./addresses";

const owners = { ru: "/sdat-kvartiru/", uz: "/uz/kvartira-ijaraga-berish/", en: "/en/list-your-apartment/" };

async function stub<T>(request: APIRequestContext, path: string, locale: Locale): Promise<T> {
  const api = new URL(process.env.API_URL ?? "https://api.homi.loc/api/v1");
  expect(["127.0.0.1", "localhost", "api.homi.loc", "[::1]"]).toContain(api.hostname);
  const response = await request.get(`${api.href.replace(/\/$/, "")}/${path}`, {
    headers: { "Accept-Language": locale }, maxRedirects: 0,
  });
  expect(response.status()).toBe(200);
  const answer = await response.json();
  expect(answer.meta.source).toBe("stub");
  return answer.data;
}

test.describe("server HTML", () => {
  test.use({ javaScriptEnabled: false });

  for (const [path, locale] of homes) {
    test(`the sections work without JavaScript in ${locale}`, async ({ page, request }) => {
      const messages = getLandingMessages(locale);
      // The prerendered landing does not forward the Mini App's scenario cookie. Read the configured switch.
      const [reference, rent, live] = await Promise.all([
        stub<{ owner_enabled: boolean }>(request, "reference", locale),
        stub<components["schemas"]["LandingPinsResource"]>(request, "landing/pins?deal=rent", locale),
        stub<components["schemas"]["LandingLiveResource"]>(request, "landing/live", locale),
      ]);
      const response = await page.goto(path);
      expect(response?.status()).toBe(200);
      const section = page.locator("#live");
      await expect(section.getByRole("heading")).toHaveText(messages.lock.h2);
      await expect(section).toContainText(messages.lock.lead);
      await expect(section.locator(".live-push")).toHaveCount(1);
      await expect(section.locator(".live-push")).toContainText(messages.dist.mirobod);
      await expect(section.locator(".live-push")).toContainText("$600");
      await expect(section.locator(".live-push")).toContainText("−23%");
      await expect(section.locator("#live-count b")).toHaveText(formatNumber(live.day >= 100 ? live.day : live.week, locale));
      await expect(section.locator("[data-demo-marker]")).toBeVisible();

      const comparison = page.locator(".comparison");
      await expect(comparison.getByRole("switch")).toHaveAttribute("aria-checked", "false");
      await expect(comparison).toContainText(messages.or2.lead.owner);
      await expect(comparison).toContainText(messages.ev.agentFee);
      await expect(comparison.getByRole("listitem")).toHaveCount(3);

      expect(typeof reference.owner_enabled).toBe("boolean");
      const block = page.locator(".owners");
      if (reference.owner_enabled) {
        await expect(block.getByRole("heading")).toHaveText(messages.own.h2);
        await expect(block).toContainText(messages.own.text);
        await expect(block.getByRole("link", { name: messages.own.cta })).toHaveAttribute("href", owners[locale]);
        await expect(block.locator("b")).toHaveText(["×11", "40%"]);
      } else {
        await expect(block).toHaveCount(0);
      }

      const savings = page.locator(".savings");
      await expect(savings.getByRole("heading")).toHaveText(messages.pc.h2);
      await expect(savings.locator("[data-demo-marker]")).toBeVisible();
      await expect(savings.getByRole("button", { name: messages.pc.rooms[2], pressed: true })).toBeVisible();
      const rows = rent.medians.flatMap((row) => {
        const code = canonicalDistrict(row.district_code);
        return code && [1, 2, 3].includes(row.rooms) && row.median_usd > 0 ? [{ ...row, code }] : [];
      });
      const total = (code: string) => rows.reduce((sum, row) => sum + (row.code === code ? row.n : 0), 0);
      const choices = rows.filter(({ rooms }) => rooms === 2).sort((a, b) => total(b.code) - total(a.code));
      const median = choices.find((row) => row.code === "chilonzor") ?? choices[0];
      expect(median).toBeDefined();
      const price = median.median_usd;
      const cheap = 10 * Math.round(price * 0.8 / 10);
      const districts = savings.getByRole("group", { name: messages.pc.districtAria });
      await expect(districts.getByRole("button")).toHaveText(choices.map(({ code }) => messages.dist[code]));
      await expect(districts.getByRole("button", { pressed: true })).toHaveText(messages.dist[median.code]);
      await expect(savings.locator(".savings-total strong")).toHaveText(formatMoney((price - cheap) * 12, locale));
      await expect(savings.locator(".savings-description")).toContainText(formatMoney(price, locale));
      await expect(savings.locator(".savings-description")).toContainText(formatMoney(cheap, locale));
      if (rent.bargains_week !== null && rent.bargains_week >= 100) {
        await expect(savings.locator(".savings-week")).toContainText(formatNumber(rent.bargains_week, locale));
      } else {
        await expect(savings.locator(".savings-week")).toHaveCount(0);
      }

      const faq = page.locator(".faq");
      await expect(faq.getByRole("heading")).toHaveText(messages.faq.h2);
      await expect(faq.locator("details")).toHaveCount(10);
      await expect(faq.locator("details[open] summary")).toHaveText(messages.faq.q0);
      await expect(faq.locator("details").first()).toContainText("@homi_ci_bot");
      await expect(faq.locator("details p").nth(8)).toHaveText(messages.faq.a8);
      expect(await response!.text()).not.toContain("FAQPage");
    });
  }
});

test("the final count returns to the server value after scrolling it into view", async ({ page }) => {
  await page.emulateMedia({ reducedMotion: "no-preference" });
  const response = await page.goto("/?v=2&anim=off");
  expect(response?.status()).toBe(200);
  const html = await response!.text();
  const finalHtml = html.match(/<section id="landing-final"[^>]*>([\s\S]*?)<\/section>/)?.[1];
  const serverCount = finalHtml?.match(/<span data-live-count="">([^<]+)<\/span>/)?.[1];
  expect(serverCount).toBeTruthy();

  const section = page.locator("#landing-final");
  const count = section.locator("[data-live-count]");
  await expect(page.locator("#landing-final-cta")).toHaveAttribute("href", /--v[a-z0-9]{10}$/);
  await expect(count).toHaveText(serverCount!);
  await Promise.all([expect(count).not.toHaveText(serverCount!), section.scrollIntoViewIfNeeded()]);
  await expect(count).toHaveText(serverCount!);
});

for (const reducedMotion of ["no-preference", "reduce"] as const) {
  test(`owner-agent by keyboard with ${reducedMotion}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion });
    await page.goto("/?v=2&anim=off");
    await expect(page.locator("#landing-hero-cta")).toHaveAttribute("href", /--v[a-z0-9]{10}$/);
    const { or2, ev } = getLandingMessages("ru");
    const block = page.locator(".comparison");
    const toggle = block.getByRole("switch");
    const active = block.locator('.comparison-sets > [aria-hidden="false"]');
    await expect(toggle).toHaveAttribute("aria-checked", "false");
    await expect(active).toContainText(or2.lead.owner);
    await toggle.press("Space");
    await expect(toggle).toHaveAttribute("aria-checked", "true");
    await expect(active).toContainText(or2.lead.agent);
    await expect(active.getByRole("listitem")).toHaveCount(3);
    await expect(active).toContainText(ev.agentFee);
    await expect(active).toHaveCSS("opacity", "1");
    if (reducedMotion === "reduce") await expect(active).toHaveCSS("transition-duration", "0s");
    await toggle.press("Enter");
    await expect(toggle).toHaveAttribute("aria-checked", "false");
    await expect(toggle).toBeFocused();
    await expect(active).toContainText(or2.lead.owner);
    await expect(active.getByRole("listitem")).toHaveCount(3);
    await expect(active).toHaveCSS("opacity", "1");
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });
}

test("the standalone phone replaces the lock phase only outside v1", async ({ page, request }) => {
  await page.goto("/?v=1");
  await expect(page.locator("html")).toHaveAttribute("data-display", "v1");
  await expect(page.locator("#live")).toBeHidden();
  await page.emulateMedia({ reducedMotion: "reduce" });
  const live = await stub<components["schemas"]["LandingLiveResource"]>(request, "landing/live", "ru");
  const expected = live.latest.slice(0, 4).reverse();
  expect(expected.length).toBeGreaterThan(0);
  for (const [query, display] of [["?v=1", "static"], ["?v=2", "v2"]]) {
    await page.goto("/" + query);
    await expect(page.locator("html")).toHaveAttribute("data-display", display);
    const section = page.locator("#live");
    await expect(section).toBeVisible();
    await section.scrollIntoViewIfNeeded();
    const links = section.locator(".live-push");
    await expect(links).toHaveCount(expected.length);
    for (const [index, { number }] of expected.entries()) {
      await expect(links.nth(index)).toHaveAttribute("href", `https://t.me/homi_ci_bot?startapp=l_${number}-web`);
    }
  }
});
