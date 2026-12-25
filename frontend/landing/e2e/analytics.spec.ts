import { gunzipSync } from "node:zlib";

import { expect, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { postHogOrigin } from "../lib/analytics/posthog-config";

test("without a PostHog key the landing sends no analytics requests and sets no cookies", async ({ page }) => {
  const requests: { url: URL; type: string }[] = [];
  page.on("request", (request) => requests.push({ url: new URL(request.url()), type: request.resourceType() }));

  await page.goto("/", { waitUntil: "load" });
  await page.waitForTimeout(3_000);

  const origin = new URL(page.url()).origin;
  const configuredOrigin = postHogOrigin("e2e", process.env.NEXT_PUBLIC_POSTHOG_HOST);
  const analyticsRequests = requests.filter(({ url, type }) =>
    /(^|\.)posthog\.com$/iu.test(url.hostname) ||
    url.origin === configuredOrigin ||
    (url.origin !== origin && ["fetch", "xhr", "ping"].includes(type)),
  );
  expect(analyticsRequests.map(({ url }) => url.href)).toEqual([]);
  expect(await page.context().cookies()).toEqual([]);

  const { localKeys, sessionKeys } = await page.evaluate(() => ({
    localKeys: Object.keys(localStorage),
    sessionKeys: Object.keys(sessionStorage),
  }));
  expect(localKeys.filter((key) => key !== "homi-landing-lang")).toEqual([]);
  expect(sessionKeys).toEqual(["homi-visit"]);
});

/** The key's unroutable host (`ANALYTICS_HOST` of `frontend/playwright.config.ts`), answered here. */
const HOST = "https://posthog.e2e.invalid";
/** Stands in every place of the entry address and the referrer that must not leave the page. */
const MARK = "leakmark";
const ENTRY = `utm_source=${MARK}&utm_medium=${MARK}&utm_campaign=${MARK}&utm_term=${MARK}&gclid=${MARK}&fbclid=${MARK}#${MARK}`;
const SEARCH = `https://www.google.com/search?q=${MARK}`;
/** The SDK sends its queue every 3 s: a second pageview would have left by the end of one more window. */
const FLUSH_MS = 3_500;

type Captured = { event: string; properties: Record<string, unknown> };
type Watched = { cookies: string[]; keys: string[]; violations: string[] };

/** Answers the PostHog host and keeps every address and decoded body the page sends to it. */
async function postHog(page: Page) {
  const urls: string[] = [];
  const bodies: string[] = [];
  await page.route((url) => url.origin === HOST, async (route) => {
    const request = route.request();
    urls.push(request.url());
    const body = request.postDataBuffer();
    if (body?.length) bodies.push((body[0] === 0x1f && body[1] === 0x8b ? gunzipSync(body) : body).toString("utf8"));
    await route.fulfill({ json: {}, headers: { "access-control-allow-origin": "*" } });
  });
  // A body that is not JSON throws: an unread payload must not pass as a clean one.
  const events = () => bodies.flatMap((body) => {
    const parsed = JSON.parse(body) as Captured | Captured[] | { batch: Captured[] };
    return Array.isArray(parsed) ? parsed : "batch" in parsed ? parsed.batch : [parsed];
  });
  return { urls, bodies, events };
}

/** Records cookie and storage writes, also those undone at once, and what the policy stops. */
async function watch(page: Page) {
  await page.addInitScript(() => {
    // PostHog sends nothing for an automated browser. Headless Chrome also names itself in the client hints.
    Object.defineProperty(Navigator.prototype, "webdriver", { get: () => false });
    Object.defineProperty(Navigator.prototype, "userAgentData", { get: () => undefined });

    const watched: Watched = { cookies: [], keys: [], violations: [] };
    Object.assign(window, { landingWatched: watched });
    document.addEventListener("securitypolicyviolation", ({ violatedDirective, blockedURI }) => {
      watched.violations.push(`${violatedDirective}: ${blockedURI}`);
    });
    const { setItem } = Storage.prototype;
    Storage.prototype.setItem = function (key: string, value: string) {
      watched.keys.push(key);
      setItem.call(this, key, value);
    };
    const cookie = Object.getOwnPropertyDescriptor(Document.prototype, "cookie")!;
    Object.defineProperty(Document.prototype, "cookie", {
      ...cookie,
      set(value: string) {
        watched.cookies.push(value);
        cookie.set!.call(this, value);
      },
    });
    // A click is recorded, but the page stays: the bot's links lead outside.
    document.addEventListener("click", (event) => {
      if ((event.target as Element).closest("a")) event.preventDefault();
    }, true);
  });
}

/** The visitor's promise of the privacy page (D54), in a browser with a key (WP-61). */
test.describe("with a PostHog key @analytics", () => {
  // Headless Chrome's own user agent is a bot for PostHog.
  test.use({ userAgent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36" });

  for (const { name, path, sent, status, link } of [
    { name: "the home page", path: "/", sent: "/", status: 200, link: "#landing-hero-cta" },
    { name: "the privacy page", path: "/en/privacy/", sent: "/en/privacy/", status: 200, link: "main > a" },
    { name: "an unknown path", path: `/en/${MARK}/`, sent: "/404", status: 404, link: 'main a[href="/en/privacy/"]' },
  ]) {
    test(`${name} sends one pageview and a click as ${sent}, without cookies, storage or the visitor's search`, async ({ page }) => {
      const analytics = await postHog(page);
      await watch(page);
      const response = await page.goto(`${path}?${ENTRY}`, { referer: SEARCH });
      expect(response?.status()).toBe(status);
      const connect = response!.headers()["content-security-policy"].split("; ").find((directive) => directive.startsWith("connect-src"));
      expect(connect, "the landing was built with the key").toBe(`connect-src 'self' ${HOST}`);
      expect(await page.evaluate(() => document.referrer), "the page itself sees the search").toBe(SEARCH);

      const names = () => analytics.events().map(({ event }) => event);
      await expect.poll(names, { timeout: 15_000 }).toContain("$pageview");
      await page.locator(link).click();
      await expect.poll(names, { timeout: 15_000 }).toContain("$autocapture");
      await page.waitForTimeout(FLUSH_MS);

      expect(names()).toEqual(["$pageview", "$autocapture"]);
      const { origin } = new URL(page.url());
      for (const { properties } of analytics.events()) {
        expect(properties).toMatchObject({ $current_url: origin + sent, $pathname: sent, $referrer: "https://www.google.com" });
      }
      for (const text of [...analytics.urls, ...analytics.bodies]) {
        expect(text).not.toMatch(new RegExp(`${MARK}|ph_keyword|search_keyword|utm_|gclid|fbclid`, "iu"));
      }
      for (const url of analytics.bodies.flatMap((body) => body.match(/https?:\/\/[^"\\\s]+/gu) ?? [])) {
        expect(url).not.toMatch(/[?#]/u);
      }

      const watched = await page.evaluate(() => Reflect.get(window, "landingWatched") as Watched);
      expect(watched).toEqual({ cookies: [], keys: ["homi-visit"], violations: [] });
      expect(await page.context().cookies()).toEqual([]);
      expect(await page.evaluate(() => [Object.keys(localStorage), Object.keys(sessionStorage)])).toEqual([[], ["homi-visit"]]);
    });
  }

  test("the owners' source tag is the one part of a query that stays, on the pageview alone", async ({ page }) => {
    const analytics = await postHog(page);
    await watch(page);
    await page.goto(`/?s=Insta_1&${ENTRY}`);
    const addresses = () => analytics.events().map(({ event, properties }) => [event, properties.$current_url]);
    const { origin } = new URL(page.url());
    await expect.poll(addresses, { timeout: 15_000 }).toEqual([["$pageview", `${origin}/?s=Insta_1`]]);
    await page.locator("#landing-hero-cta").click();
    await expect.poll(addresses, { timeout: 15_000 }).toEqual([["$pageview", `${origin}/?s=Insta_1`], ["$autocapture", `${origin}/`]]);
    expect(analytics.bodies.join("\n")).not.toContain(MARK);
  });
});
