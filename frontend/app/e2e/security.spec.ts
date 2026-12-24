import { allowConsoleErrors, allowCspViolations, expect, launchApp, projectSessionMode, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

/**
 * The security pass over the Mini App (WP-70, SEC-REQ-003, SEC-REQ-007, SEC-REQ-031), in cookie and in header mode.
 *
 * One launch goes through the feed, a filter sheet, the map, a listing with its contact, the saved list, the radars and
 * the settings. Afterwards the launch data was sent to the session exchange alone, no address or referrer of any request
 * holds it or the token, and neither is in a storage or a cookie a script can read. The page itself sends the token
 * only in header mode (ADR-0018), to its own origin: as the bearer of a `/bff` read and in the body of a Server Action
 * (`lib/actions/useAction.ts`). The check after every test
 * (`@homi/testing` `modes.ts`) adds that the whole pass raised no policy violation and no console error.
 *
 * Each secret is looked for by a part that no encoding changes: the 64 hex digits of the launch's `hash`, and the
 * letters and digits of the token after its `|`.
 */

interface Sent {
  method: string;
  url: string;
  referrer: string;
  authorization: string;
  action: boolean;
  body: string;
}

const LISTING = 100001;

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });
const route = (page: Page, name: string) => visible(page, `[data-route="${name}"]`);
const tab = (page: Page, key: "search" | "saved" | "radars" | "settings") => visible(page, `[data-tab="${key}"]`);
const back = (page: Page) =>
  page.evaluate(() => (window as unknown as { __homiFakeTelegram: { emit(type: string): void } }).__homiFakeTelegram.emit("backButtonClicked"));

/** Silences the nudges before the launch (`homi-nudge`, WP-30), so none of them takes a tap of the pass. */
async function silenceNudges(page: Page): Promise<void> {
  await page.addInitScript(() => {
    const far = Date.now() + 30 * 24 * 3_600_000;
    try {
      localStorage.setItem("homi-nudge", JSON.stringify({ asked: [], closed: 0, quietUntil: far, lastShown: 0, back: {}, feedOff: far }));
    } catch {
      // No storage on this document (about:blank): nothing to silence there.
    }
  });
}

/** Every request the page sends from now on. */
function recordSent(page: Page): Sent[] {
  const sent: Sent[] = [];
  page.on("request", (request) => {
    const headers = request.headers();
    sent.push({
      method: request.method(),
      url: request.url(),
      referrer: headers.referer ?? "",
      authorization: headers.authorization ?? "",
      action: headers["next-action"] !== undefined,
      body: request.postData() ?? "",
    });
  });
  return sent;
}

/** Everything a script of the page can read back later: both storages, its cookies, every IndexedDB record, the address. */
const readable = (page: Page): Promise<string> =>
  page.evaluate(async () => {
    const records: unknown[] = [];
    for (const { name, version } of await indexedDB.databases()) {
      const database = await new Promise<IDBDatabase>((resolve, reject) => {
        const opening = indexedDB.open(name ?? "", version);
        opening.onsuccess = () => resolve(opening.result);
        opening.onerror = () => reject(opening.error);
      });
      for (const store of Array.from(database.objectStoreNames)) {
        records.push(
          await new Promise((resolve, reject) => {
            const reading = database.transaction(store).objectStore(store).getAll();
            reading.onsuccess = () => resolve(reading.result);
            reading.onerror = () => reject(reading.error);
          }),
        );
      }
      database.close();
    }
    return JSON.stringify({ local: { ...localStorage }, session: { ...sessionStorage }, cookie: document.cookie, address: location.href, state: history.state, records });
  });

test.describe("security pass", () => {
  test.describe.configure({ timeout: 90_000 });
  // A tap that something covers fails after 10 s and names its cover, instead of using up the test's time.
  test.use({ actionTimeout: 10_000 });

  test("launch data and the token stay out of every address, referrer and storage through the whole app", async ({ page }) => {
    await stubMedia(page);
    await silenceNudges(page);
    const sent = recordSent(page);
    const signIn = page.waitForResponse((response) => new URL(response.url()).pathname === "/bff/session" && response.request().method() === "POST" && response.status() === 200);
    const app = await launchApp(page);
    const { token } = (await (await signIn).json()) as { token: string };
    const secret = token.split("|")[1] ?? "";
    const hash = new URLSearchParams(app.initData).get("hash") ?? "";
    expect(hash).toMatch(/^[0-9a-f]{64}$/);
    expect(secret.length).toBeGreaterThanOrEqual(40);
    await expect(page.locator("html")).toHaveAttribute("data-session", "ready");

    await expect(visible(page, "article[data-listing]").first()).toBeVisible({ timeout: 15_000 });
    await visible(page, '[data-topbar="search-list"] [data-chip="rooms"]').click();
    await expect(route(page, "filters/rooms")).toBeVisible();
    await back(page);
    await expect(route(page, "filters/rooms")).toHaveCount(0);

    await visible(page, "[data-view-toggle]").click();
    await expect(visible(page, "[data-map-view]")).toBeVisible({ timeout: 15_000 });
    await visible(page, "[data-view-toggle]").click();
    await expect(visible(page, "article[data-listing]").first()).toBeVisible({ timeout: 15_000 });

    await visible(page, `article[data-listing="${LISTING}"] a`).first().click();
    const listing = visible(page, `[data-route="listing"][data-listing-number="${LISTING}"]`);
    await expect(listing.locator("[data-listing-state]")).toHaveAttribute("data-listing-state", "loaded", { timeout: 15_000 });
    await listing.locator('button[data-phone="reveal"]').click();
    await expect(listing.locator('[data-section="author"]')).toContainText("+998 00 000-00-67");
    await back(page);
    await expect(route(page, "listing")).toHaveCount(0);

    // The feed was scrolled to the card, which folds the tab bar away (`chrome-mini`); at the top it is back.
    await page.evaluate(() => window.scrollTo(0, 0));
    await expect(page.locator("html")).not.toHaveClass(/(^|\s)chrome-mini(\s|$)/);
    await tab(page, "saved").click();
    await expect(route(page, "saved")).toBeVisible({ timeout: 15_000 });
    await tab(page, "radars").click();
    await expect(route(page, "radars")).toBeVisible({ timeout: 15_000 });
    await tab(page, "settings").click();
    await expect(route(page, "settings")).toBeVisible({ timeout: 15_000 });

    const exchanges = sent.filter((request) => request.body.includes(hash));
    expect(exchanges.length).toBeGreaterThan(0);
    expect([...new Set(exchanges.map((request) => `${request.method} ${new URL(request.url).pathname}`))]).toEqual(["POST /bff/session"]);
    expect(sent.length).toBeGreaterThan(20);
    const own = new URL(page.url()).origin;
    const carriers = new Set<string>();
    for (const { method, url, referrer, authorization, action, body } of sent) {
      const place = `${method} ${new URL(url).origin}${new URL(url).pathname}`;
      for (const text of [url, referrer]) {
        expect(text.includes(hash) || text.includes("tgWebAppData"), `launch data in an address of ${place}`).toBe(false);
        expect(text.includes(secret), `the token in an address of ${place}`).toBe(false);
      }
      if (authorization.includes(secret)) {
        expect(url.startsWith(`${own}/bff/`), `the token as the bearer of ${place}`).toBe(true);
        carriers.add("bearer");
      }
      if (body.includes(secret)) {
        expect(action && new URL(url).origin === own, `the token in the body of ${place}`).toBe(true);
        carriers.add("action");
      }
    }
    expect([...carriers].sort()).toEqual(projectSessionMode(test.info()) === "header" ? ["action", "bearer"] : []);

    const left = await readable(page);
    expect(left.includes(hash) || left.includes("tgWebAppData"), "launch data in a storage, a cookie or the address").toBe(false);
    expect(left.includes(secret), "the token in a storage, a cookie or the address").toBe(false);
  });

  test("a foreign image and a foreign request are refused by the policy before they leave the page", async ({ page }) => {
    allowCspViolations(test.info());
    // Chromium's own lines about the two refusals; their wording differs from version to version.
    allowConsoleErrors(test.info(), /violates the following Content Security Policy directive|violates the document's Content Security Policy/);
    await stubMedia(page);
    await launchApp(page);
    await expect(page.locator("html")).toHaveAttribute("data-session", "ready");

    const refused = await page.evaluate(async () => {
      const seen: string[] = [];
      document.addEventListener("securitypolicyviolation", (event) => seen.push(`${event.effectiveDirective} ${event.blockedURI}`));
      const image = new Image();
      const drawn = new Promise<string>((resolve) => {
        image.onload = () => resolve("loaded");
        image.onerror = () => resolve("refused");
      });
      image.src = "https://foreign.example.invalid/pixel.png";
      document.body.append(image);
      const asked = await fetch("https://foreign.example.invalid/collect", { method: "POST", body: "x" }).then(
        () => "sent",
        () => "refused",
      );
      return { drawn: await drawn, asked, seen };
    });

    expect(refused.drawn).toBe("refused");
    expect(refused.asked).toBe("refused");
    expect(refused.seen).toContain("img-src https://foreign.example.invalid/pixel.png");
    expect(refused.seen).toContain("connect-src https://foreign.example.invalid/collect");
  });
});
