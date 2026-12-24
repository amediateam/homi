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

/**
 * What the static policy stops (WP-70, SEC-REQ-031). It allows inline scripts by decision (ADR-0023: the pages are
 * prerendered, so there is no nonce), which is why an injected inline script is not a case here: a script, an image and a
 * request of a foreign host are.
 */
test("a foreign script, image and request are refused by the policy", async ({ page }) => {
  await page.route("**/", async (route) => {
    if (route.request().resourceType() !== "document") {
      await route.fallback();
      return;
    }
    const response = await route.fetch();
    const html = (await response.text()).replace(/<head[^>]*>/, (head) => `${head}<script>
      window.refusals = [];
      document.addEventListener("securitypolicyviolation", (event) => window.refusals.push(event.effectiveDirective + " " + event.blockedURI));
    </script><script src="https://foreign.example.invalid/injected.js"></script>`);
    expect(html).toContain("injected.js");
    await route.fulfill({ response, body: html });
  });
  await page.goto("/", { waitUntil: "load" });

  const answers = await page.evaluate(async () => {
    const image = new Image();
    const drawn = new Promise<string>((resolve) => {
      image.onload = () => resolve("loaded");
      image.onerror = () => resolve("refused");
    });
    image.src = "https://foreign.example.invalid/pixel.png";
    document.body.append(image);
    const asked = await fetch("https://foreign.example.invalid/collect").then(() => "sent", () => "refused");
    return { drawn: await drawn, asked, refusals: Reflect.get(window, "refusals") as string[] };
  });

  expect(answers.drawn).toBe("refused");
  expect(answers.asked).toBe("refused");
  expect(answers.refusals).toContain("script-src-elem https://foreign.example.invalid/injected.js");
  expect(answers.refusals).toContain("img-src https://foreign.example.invalid/pixel.png");
  expect(answers.refusals).toContain("connect-src https://foreign.example.invalid/collect");
});
