import { expect, test } from "@homi/testing/playwright";

import { homes, metadataRoutes, missingPages, pages, permanentRedirects } from "./addresses";

function assertPolicy(headers: { name: string; value: string }[]) {
  const values = (key: string) => headers.filter(({ name }) => name.toLowerCase() === key).map(({ value }) => value);
  const policies = values("content-security-policy");
  expect(policies).toHaveLength(1);
  const policy = policies[0];
  expect(policy).not.toMatch(/,|unsafe-eval|nonce-/);
  expect(policy.split("; ")).toContain("script-src 'self' 'unsafe-inline'");
  expect(policy).toContain("frame-ancestors 'none'");
  expect(values("referrer-policy")).toEqual(["no-referrer"]);
  expect(values("x-content-type-options")).toEqual(["nosniff"]);
}

for (const path of [...homes.map(([path]) => path), ...Object.values(pages.privacy),
  ...Object.values(pages.owners), ...missingPages.map(([path]) => path)]) {
  test(`${path} runs without CSP violations under one policy`, async ({ page }) => {
    await page.addInitScript(() => {
      const violations: string[] = [];
      Object.assign(window, { landingCspViolations: violations });
      document.addEventListener("securitypolicyviolation", (event) => {
        violations.push(`${event.violatedDirective}: ${event.blockedURI}`);
      });
    });

    const logged: string[] = [];
    page.on("console", (message) => {
      if (/content security policy|violates.*csp/i.test(message.text())) logged.push(message.text());
    });
    const response = await page.goto(path, { waitUntil: "load" });
    expect(response).not.toBeNull();
    assertPolicy(await response!.headersArray());
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    expect(logged).toEqual([]);
    expect(await page.evaluate(() => Reflect.get(window, "landingCspViolations"))).toEqual([]);
  });
}

test("redirects and metadata responses also get one policy", async ({ request }) => {
  const redirects = permanentRedirects.map(([path]) => path);
  for (const path of [...redirects, "/?lang=uz", ...metadataRoutes]) {
    const response = await request.get(path, { maxRedirects: 0 });
    assertPolicy(response.headersArray());
  }
});
