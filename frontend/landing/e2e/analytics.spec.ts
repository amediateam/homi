import { expect, test } from "@homi/testing/playwright";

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
