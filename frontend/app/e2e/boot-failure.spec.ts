import { allowConsoleErrors, expect, playwrightTelegram, stubMedia, syntheticInitData, TELEGRAM_SDK_URL, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { type FakeTelegramWindow, installFakeTelegram, resolveFakeTelegramConfig } from "../../packages/testing/src/fakeTelegram";

/** The update screen of the boot script (SCR-001, TMA-003, WP-21). */

interface Boot {
  ok: boolean;
  sdk: string | null;
}

const updateScreen = (page: Page) => page.locator("[data-boot-screen]");
const boot = (page: Page) => page.evaluate(() => (window as unknown as { __homiBoot?: Boot }).__homiBoot ?? null);

function sessionRequests(page: Page): string[] {
  const requests: string[] = [];
  page.on("request", (request) => {
    if (new URL(request.url()).pathname === "/bff/session") {
      requests.push(request.method());
    }
  });
  return requests;
}

async function expectEarlyCallbackAndOutside(page: Page, requests: string[]): Promise<void> {
  expect(
    await page.evaluate(() => {
      const host = window as Window & FakeTelegramWindow & { __earlyWebView?: unknown };
      const { Telegram } = host;
      const view = Telegram!.WebView!;
      view.receiveEvent("viewport_changed", {});
      host.__earlyWebView = view;
      return "WebApp" in Telegram!;
    }),
  ).toBe(false);
  await expect(page.locator("html")).toHaveAttribute("data-session", "outside");
  await expect(page).toHaveURL(/\/ru\/outside$/);
  await expect(updateScreen(page)).toHaveCount(0);
  expect(requests).toEqual([]);
}

test.describe("boot failure", { annotation: [{ type: "screen", description: "SCR-001" }] }, () => {
  test("the boot script and the stubs run before the SDK tag", async ({ page }) => {
    await playwrightTelegram(page, { answers: { shareSent: "stuck" } });
    await page.goto("/ru");

    const order = await page.evaluate(() => [...document.querySelectorAll("script")].map((script) => script.id).filter(Boolean));
    expect(order.indexOf("homi-boot")).toBeGreaterThanOrEqual(0);
    expect(order.indexOf("homi-boot")).toBeLessThan(order.indexOf("tg-sdk"));
    expect(await page.evaluate(() => typeof (window as unknown as { __tg__postBackgroundChange?: unknown }).__tg__postBackgroundChange)).toBe("function");
    expect(
      await page.evaluate(() => {
        const { Telegram } = window as Window & FakeTelegramWindow;
        let sent: boolean | undefined;
        Telegram!.WebApp.shareMessage("fixture", (answer) => (sent = answer));
        Telegram!.WebView!.receiveEvent("prepared_message_failed", {});
        return sent;
      }),
    ).toBe(false);
    await expect.poll(async () => (await boot(page))?.ok).toBe(true);
    await expect(updateScreen(page)).toHaveCount(0);
  });

  test("an engine below the floor sees «Telegramni yangilang» with both buttons working", async ({ page }) => {
    const telegram = await playwrightTelegram(page);
    await page.addInitScript(() => {
      const supports = CSS.supports.bind(CSS);
      CSS.supports = ((...args: [string, string?]) => (String(args[1]).startsWith("color-mix(") ? false : supports(...(args as [string, string])))) as typeof CSS.supports;
    });
    await page.goto("/uz");

    await expect(updateScreen(page)).toBeVisible();
    await expect(updateScreen(page).locator("h1")).toHaveText("Telegramni yangilang");
    await expect(page.locator("[data-boot-action=bot]")).toHaveText("Botga qaytish");

    await page.locator("[data-boot-action=bot]").click();
    expect((await telegram.calls()).map((call) => call.member)).toContain("close");

    const reloaded = page.waitForEvent("framenavigated");
    await page.locator("[data-boot-action=retry]").click();
    await reloaded;
    await expect(updateScreen(page)).toBeVisible();
  });

  test("a blocked app chunk shows the update screen in the launch language", async ({ page }) => {
    await playwrightTelegram(page);
    await page.route("**/_next/static/chunks/**", (route) => route.abort());
    await page.goto("/en");

    await expect(updateScreen(page)).toBeVisible();
    await expect(updateScreen(page).locator("h1")).toHaveText("Update Telegram");
  });

  test("an error before React mounts shows the screen, and it stays after the app mounts", async ({ page }) => {
    allowConsoleErrors(test.info(), /^uncaught: early crash$/);
    await playwrightTelegram(page);
    // Hold the app's chunks so that React cannot mount before the error.
    await page.route("**/_next/static/chunks/**", async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1000));
      await route.continue();
    });
    await page.addInitScript(() => {
      document.addEventListener("DOMContentLoaded", () =>
        setTimeout(() => {
          throw new Error("early crash");
        }, 0),
      );
    });
    await page.goto("/ru", { waitUntil: "domcontentloaded" });

    await expect(updateScreen(page)).toBeVisible();
    await expect.poll(async () => (await boot(page))?.ok, { timeout: 10_000 }).toBe(true);
    await expect(updateScreen(page)).toBeVisible();
  });

  test("a blocked telegram.org shows no screen: the app starts without the SDK", async ({ page }) => {
    const requests = sessionRequests(page);
    await page.route("https://telegram.org/**", (route) => route.abort("blockedbyclient"));
    await page.goto("/ru");

    await expect.poll(async () => (await boot(page))?.sdk).toBe("error");
    await expect.poll(async () => (await boot(page))?.ok, { timeout: 3_500 }).toBe(true);
    await expectEarlyCallbackAndOutside(page, requests);
  });

  test("the nonce-bearing callback is available before a delayed SDK starts the session", async ({ page }) => {
    await stubMedia(page);
    const requests = sessionRequests(page);
    await page.addInitScript(() => {
      const violations: string[] = [];
      Object.assign(window, { __bootViolations: violations });
      document.addEventListener("securitypolicyviolation", (event) => violations.push(`${event.violatedDirective} ${event.blockedURI}`));
    });
    const release = Promise.withResolvers<void>();
    const config = resolveFakeTelegramConfig({ platform: "android", initData: syntheticInitData({ language_code: "ru" }) });
    await page.route(TELEGRAM_SDK_URL, async (route) => {
      await release.promise;
      await route.fulfill({
        contentType: "text/javascript",
        headers: { "access-control-allow-origin": "*" },
        body: `(${installFakeTelegram.toString()})(${JSON.stringify(config)});`,
      });
    });

    try {
      const requested = page.waitForRequest(TELEGRAM_SDK_URL);
      const response = await page.goto("/ru", { waitUntil: "domcontentloaded" });
      await requested;
      const nonce = await page.locator("head script").evaluateAll((scripts) =>
        scripts.find((script) => script.textContent.includes("window.Telegram.WebView ="))?.nonce,
      );
      expect(nonce).toBeTruthy();
      expect(response?.headers()["content-security-policy"]).toContain(`'nonce-${nonce}'`);
      await expectEarlyCallbackAndOutside(page, requests);
    } finally {
      release.resolve();
    }

    await expect(page.locator("html")).toHaveAttribute("data-session", "ready", { timeout: 15_000 });
    expect(requests).toContain("POST");
    expect(
      await page.evaluate(() => {
        const host = window as FakeTelegramWindow & { __earlyWebView?: unknown; __bootViolations?: string[] };
        host.Telegram!.WebView!.receiveEvent("viewport_changed", {});
        return {
          replaced: host.__earlyWebView !== undefined && host.Telegram!.WebView !== host.__earlyWebView,
          violations: host.__bootViolations,
        };
      }),
    ).toEqual({ replaced: true, violations: [] });
    await expect(updateScreen(page)).toHaveCount(0);
  });

  test("a hanging telegram.org shows no screen either", async ({ page }) => {
    await page.route("https://telegram.org/**", () => undefined);
    await page.goto("/ru", { waitUntil: "domcontentloaded" });

    await expect.poll(async () => (await boot(page))?.ok, { timeout: 3_500 }).toBe(true);
    await expect(updateScreen(page)).toHaveCount(0);
  });
});
