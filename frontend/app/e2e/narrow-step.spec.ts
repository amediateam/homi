import { defaultFilters, toSearchParams } from "@homi/search";
import { expect as baseExpect, launchApp, type LaunchedApp, setScenario, shownText, stubMedia, test as base } from "@homi/testing/playwright";
import type { Locator, Page, Request } from "@playwright/test";

/**
 * The noisy radar's step «Уточним радар» of WP-65 (SCR-030, SCR-040, SCR-047; BR-APP-129 … BR-APP-131, DEC-130 …
 * DEC-134) against the API on stubs with radars switched on, in the project's session mode: the 14 scenarios of legacy
 * release `index-BUU2_cHg.js` (WP-33). The stub scenario `flow_noisy` answers `GET /listings/flow` with 140 over 7 days
 * (20 a day, legacy's `narrowApi` mock); every other method ignores it. Without it the stub catalogue gives at most
 * 45 over 7 days, so a radar is quiet (row 1).
 *
 * The radar card of the feed is the way in for the sheet: on a default search it opens «Новый радар» without the step
 * (its first «Включить радар» checks the flow), on a custom one (`rooms 2–2`, which no fixture radar covers) it reads
 * the flow itself and opens the sheet directly on the step. The fixture radars of WP-13 cover every Tashkent default
 * search, so the cases on a default search answer the radar list with an empty one. The follow nudge (row 13, 14)
 * decides with the flow it was shown with. The journal is read from `POST /bff/events`, the creates from their Server
 * Actions, both in the order the page sent them. `homi-nudge` is seeded so the nudges stay away where they are not
 * the subject. Every photo is answered by `stubMedia`.
 */

const expect = baseExpect.configure({ timeout: 20_000 });
const test = base.extend<{ photos: readonly string[] }>({
  /** The stub photos answered so far: every test answers them itself, as CI has no `cdn.homi.loc`. */
  photos: [async ({ page }, use) => use(await stubMedia(page)), { auto: true }],
});
test.describe.configure({ timeout: 120_000 });

interface Fake {
  emit(eventType: string): void;
}

const DAY_MS = 24 * 60 * 60 * 1000;
/** The nudges' silence, far ahead: no follow nudge or return banner over the screens these tests tap. */
const QUIET = { quietUntil: Date.now() + 365 * DAY_MS };
/** A custom search that no fixture radar covers (33 listings on stubs). */
const CUSTOM = "rooms_min=2&rooms_max=2";

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });
const html = (page: Page) => page.locator("html");
const cards = (page: Page) => visible(page, "article[data-listing]");
const radarCard = (page: Page) => visible(page, '[data-feed="feed"] [data-slot="feed-radar"]');
const chip = (page: Page, key: string) => visible(page, `[data-topbar="search-list"] [data-chip="${key}"]`);
const quickSheet = (page: Page, name: string) => visible(page, `[data-slot="bottom-sheet"] [data-route="${name}"][data-layer="sheet"]`);
/** The new-radar sheet's content (the step's body or the sections). */
const form = (page: Page) => visible(page, '[data-slot="bottom-sheet"] [data-route="radars/new"][data-layer="sheet"]');
const footer = (page: Page) => visible(page, '[data-slot="bottom-sheet"] [data-slot="filters-footer"]');
const subscribe = (page: Page) => visible(page, '[data-slot="bottom-sheet"] [data-action="subscribe"]');
const backArrow = (page: Page) => visible(page, '[data-slot="bottom-sheet"] [data-sheet-back]');
/** The step's body, in the intercepted sheet or in the standalone copy of a direct load (which has no `data-layer`). */
const narrowStep = (page: Page) => visible(page, '[data-route="radars/new"] [data-slot="narrow-step"]');
const nudge = (page: Page) => visible(page, '[data-nudge="follow"]');
const roomButton = (scope: Locator, label: string) => scope.getByRole("button", { name: label, exact: true });
const appToast = (page: Page) => visible(page, '[data-toast-host="app"] [data-toast]');
const searchOf = (page: Page) => Object.fromEntries(new URL(page.url()).searchParams);
const press = (page: Page, eventType: "backButtonClicked") =>
  page.evaluate((type) => (window as unknown as { __homiFakeTelegram: Fake }).__homiFakeTelegram.emit(type), eventType);

const isRadarList = (url: URL) => url.pathname === "/bff/radars";
const isFlow = (request: Request) => new URL(request.url()).pathname === "/bff/listings/flow";
const isEvent = (request: Request) => new URL(request.url()).pathname === "/bff/events" && request.method() === "POST";
/** A Server Action call: a POST to the page's address carrying the `Next-Action` header. */
const isServerAction = (request: Request) => request.method() === "POST" && request.headers()["next-action"] !== undefined;

/**
 * What the page sent from now on, in order: `event:<name>` for each journal event of the step (`narrow_step_*`) and
 * `create:<body>` for each Server Action. Other events and actions are not of these tests.
 */
function traffic(page: Page): string[] {
  const seen: string[] = [];
  page.on("request", (request) => {
    if (isEvent(request)) {
      const name = (JSON.parse(request.postData() ?? "{}") as { name?: string }).name ?? "";
      if (name.startsWith("narrow_step_")) {
        seen.push(`event:${name}`);
      }
    } else if (isServerAction(request)) {
      seen.push(`create:${request.postData() ?? ""}`);
    }
  });
  return seen;
}

const kinds = (seen: string[]) => seen.map((entry) => (entry.startsWith("create:") ? "create" : entry));

/** Collects the page's requests that `match` from now on. */
function recordRequests(page: Page, match: (request: Request) => boolean): Request[] {
  const seen: Request[] = [];
  page.on("request", (request) => {
    if (match(request)) {
      seen.push(request);
    }
  });
  return seen;
}

async function impacts(app: LaunchedApp, style: "light" | "medium"): Promise<number> {
  return (await app.calls()).filter((call) => call.member === "HapticFeedback.impactOccurred" && call.args[0] === style).length;
}

/** Writes `homi-nudge` before the app's first script, once per tab. */
async function seedNudge(page: Page, state: Record<string, unknown>): Promise<void> {
  const value = JSON.stringify({ asked: [], closed: 0, quietUntil: 0, lastShown: 0, back: {}, feedOff: 0, ...state });
  await page.addInitScript((raw) => {
    try {
      if (sessionStorage.getItem("e2e-seeded-nudge") === null) {
        sessionStorage.setItem("e2e-seeded-nudge", "1");
        localStorage.setItem("homi-nudge", raw);
      }
    } catch {
      // about:blank has no storage.
    }
  }, value);
}

/** No radar for any search: the radar list answers `[]` in the API's envelope. */
const noRadars = (page: Page) =>
  page.route(
    (url) => isRadarList(url),
    (route) => route.fulfill({ status: 200, contentType: "application/json", body: JSON.stringify({ success: true, data: [], meta: { source: "stub" } }) }),
  );

/** Launches the app as the bot does and waits for the session and the first cards. */
async function open(page: Page, path = "/"): Promise<LaunchedApp> {
  const app = await launchApp(page, { path });
  await expect(html(page)).toHaveAttribute("data-session", "ready");
  await expect(cards(page).first()).toBeVisible();
  return app;
}

/** Scrolls the feed's radar card into view and taps its button. */
async function tapCard(page: Page): Promise<void> {
  await expect(radarCard(page)).toHaveCount(1);
  await radarCard(page).evaluate((node) => node.scrollIntoView({ block: "center" }));
  await radarCard(page).locator('[data-action="enable"]').click();
}

/** The new-radar sheet on a default search, from the card's «Настроить радар»: the full sheet, no step. */
async function sheetFromDefault(page: Page): Promise<void> {
  await tapCard(page);
  await expect(page.getByRole("dialog", { name: "Новый радар" })).toBeVisible();
  expect(searchOf(page)).toMatchObject({ entry: "feed" });
  expect(searchOf(page).step).toBeUndefined();
}

/** The step «Уточним радар» on screen: title, ‹ instead of ×, no «Сбросить», the budget and the rooms. */
async function onStep(page: Page, budget = "Бюджет в месяц"): Promise<void> {
  await expect(page.getByRole("dialog", { name: "Уточним радар" })).toBeVisible();
  await expect(narrowStep(page)).toBeVisible();
  await expect(backArrow(page)).toHaveAccessibleName("Назад");
  await expect(visible(page, '[data-slot="bottom-sheet"] [data-slot="bottom-sheet-close"]')).toHaveCount(0);
  await expect(visible(page, '[data-slot="bottom-sheet"] [data-action="reset"]')).toHaveCount(0);
  await expect(narrowStep(page).locator('[data-section="narrow-price"] h2')).toHaveText(budget);
  await expect(footer(page).locator('[data-slot="matching-now"]')).toHaveCount(0);
}

/** The first line of the button (its label), without the rate under it. */
const label = (page: Page) => subscribe(page).evaluate((node) => node.querySelector('[data-slot="save-two"]')?.firstChild?.textContent ?? "");

test.describe("the noisy radar's step «Уточним радар»", { annotation: [{ type: "screen", description: "SCR-030" }] }, () => {
  test("row 1 narrow-sheet: a quiet radar from the card on a default search — the wide button with «≈N в день», the count above it, no flow line", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await noRadars(page);
    await open(page);
    const flowAnswer = page.waitForResponse((response) => isFlow(response.request()));

    await sheetFromDefault(page);
    const flow = ((await (await flowAnswer).json()) as { data: { week: number; days: number } }).data;
    const perDay = flow.week / flow.days;
    expect(perDay).toBeGreaterThanOrEqual(1);
    expect(perDay).toBeLessThan(15);
    await expect.poll(() => shownText(subscribe(page).locator('[data-slot="save-rate"]'))).toBe(`≈${Math.round(perDay)} в день`);
    expect(await label(page)).toBe("Включить радар");
    await expect(footer(page).locator('[data-slot="flow-line"]')).toHaveCount(0);
    await expect(footer(page).locator('[data-slot="matching-now"]')).toBeVisible();
    const [count, button, foot] = await Promise.all([
      footer(page).locator('[data-slot="matching-now"]').boundingBox(),
      subscribe(page).boundingBox(),
      footer(page).boundingBox(),
    ]);
    expect(count!.y).toBeLessThan(button!.y);
    expect(button!.width).toBeGreaterThan(foot!.width - 2);
  });

  test("rows 2 – 5 narrow-setup, -chip, -chip-save: the first «Включить радар» reads the flow and shows the step; a chip toggles the label; the narrowed create sends no skipped event", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await noRadars(page);
    await setScenario(page, "flow_noisy");
    const app = await open(page);
    await sheetFromDefault(page);
    await expect.poll(() => shownText(subscribe(page).locator('[data-slot="save-rate"]'))).toBe("≈20 в день");
    await expect(footer(page).locator('[data-slot="flow-line"]')).toHaveCount(0);

    const flows = recordRequests(page, isFlow);
    const seen = traffic(page);
    const light = await impacts(app, "light");
    await subscribe(page).click();
    await onStep(page);
    expect(flows.length).toBeGreaterThanOrEqual(1);
    expect(searchOf(page)).toMatchObject({ entry: "feed", step: "narrow" });
    expect(await impacts(app, "light")).toBe(light + 1);
    await expect(narrowStep(page).locator('[data-slot="narrow-sub"]')).toHaveText(
      "≈20 объявлений в день — много. Советуем указать бюджет и комнаты, но можно и без этого",
    );
    await expect.poll(() => label(page)).toBe("Включить как есть");
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown"]);

    // Row 4: a chip makes it «Включить радар», taking it back «Включить как есть» again; the subtitle keeps its number.
    const rooms = narrowStep(page).locator('[data-section="narrow-rooms"]');
    await roomButton(rooms, "2").click();
    await expect.poll(() => label(page)).toBe("Включить радар");
    await roomButton(rooms, "Любые").click();
    await expect.poll(() => label(page)).toBe("Включить как есть");
    const preset = narrowStep(page).locator('[data-section="narrow-price"] [data-preset]').first();
    await expect(preset).toContainText("до ");
    const usd = Number(await preset.getAttribute("data-preset"));
    await preset.click();
    await expect(preset).toHaveAttribute("aria-pressed", "true");
    await roomButton(rooms, "2").click();
    await expect.poll(() => label(page)).toBe("Включить радар");
    await expect(narrowStep(page).locator('[data-slot="narrow-sub"]')).toContainText("≈20 ");

    // Row 5: the create with the budget and the rooms, no skipped event, no second step.
    await subscribe(page).click();
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown", "create"]);
    const body = seen[1];
    expect(body).toContain('"entry":"feed"');
    expect(body).toContain(`"price_max":${usd}`);
    expect(body).toContain('"rooms_min":2');
    await expect(appToast(page)).toBeVisible();
  });

  test("row 3 narrow-setup-asis: «Включить как есть» sends narrow_step_skipped, then the create with entry feed and the step's filters", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await noRadars(page);
    await setScenario(page, "flow_noisy");
    await open(page);
    await sheetFromDefault(page);
    const seen = traffic(page);
    await subscribe(page).click();
    await onStep(page);

    await expect.poll(() => label(page)).toBe("Включить как есть");
    await subscribe(page).click();
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown", "event:narrow_step_skipped", "create"]);
    expect(seen[2]).toContain('"entry":"feed"');
    expect(seen[2]).toContain('"deal":"rent_long"');
    expect(seen[2]).not.toContain('"rooms_min":2');
  });

  for (const [row, scenario, how] of [
    ["6, 7", "narrow-setup-back, -back-save", "the header arrow"],
    ["8", "narrow-setup-tgback", "Telegram's Back"],
  ] as const) {
    test(`rows ${row} ${scenario}: ${how} on a tapped step returns to the full sheet; the next «Включить радар» creates at once`, { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
      await seedNudge(page, QUIET);
      await noRadars(page);
      await setScenario(page, "flow_noisy");
      await open(page);
      await sheetFromDefault(page);
      const seen = traffic(page);
      await subscribe(page).click();
      await onStep(page);

      if (how === "the header arrow") {
        await backArrow(page).click();
      } else {
        await press(page, "backButtonClicked");
      }
      await expect(page.getByRole("dialog", { name: "Новый радар" })).toBeVisible();
      await expect(narrowStep(page)).toHaveCount(0);
      await expect(form(page).locator('[data-section="deal"]')).toBeVisible();
      expect(searchOf(page).step).toBeUndefined();
      expect(searchOf(page)).toMatchObject({ entry: "feed" });

      await subscribe(page).click();
      await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown", "create"]);
      await expect(page.getByRole("dialog", { name: "Уточним радар" })).toHaveCount(0);
      await expect(appToast(page)).toBeVisible();
    });
  }

  test("row 9 narrow-setup-sale: for sale the step's budget is «Бюджет» with the sale presets", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await noRadars(page);
    await setScenario(page, "flow_noisy");
    // The stub's sale feed is too short for the card: the sheet is loaded directly, as «+» of the radar tab opens it.
    await launchApp(page, { path: `/radars/new?${toSearchParams(defaultFilters("sale", "tashkent")).toString()}` });
    await expect(html(page)).toHaveAttribute("data-session", "ready");
    await expect(page.getByRole("dialog", { name: "Новый радар" })).toBeVisible();
    expect(searchOf(page).step).toBeUndefined();

    await subscribe(page).click();
    await onStep(page, "Бюджет");
    const presets = narrowStep(page).locator('[data-section="narrow-price"] [data-preset]');
    await expect(presets.first()).toContainText("до ");
  });

  test("rows 10, 11 narrow-custom, -custom-tgback: the card on a noisy custom search opens the sheet on the step; Back closes it whole; «Включить как есть» creates with entry feed", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await setScenario(page, "flow_noisy");
    await open(page, `/?${CUSTOM}`);
    const feedSearch = searchOf(page);
    const seen = traffic(page);
    const flows = recordRequests(page, isFlow);

    await tapCard(page);
    await expect(page).toHaveURL(/\/ru\/radars\/new\?/);
    expect(searchOf(page)).toMatchObject({ rooms_min: "2", rooms_max: "2", entry: "feed", step: "narrow" });
    await onStep(page);
    expect(flows.length).toBeGreaterThanOrEqual(1);
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown"]);

    // Row 11 (DEC-131): Telegram's Back on a sheet opened on the step closes the whole sheet.
    await press(page, "backButtonClicked");
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await expect.poll(() => new URL(page.url()).pathname).toBe("/ru");
    expect(searchOf(page)).toEqual(feedSearch);

    await tapCard(page);
    await onStep(page);
    await expect.poll(() => label(page)).toBe("Включить как есть");
    await subscribe(page).click();
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown", "event:narrow_step_shown", "event:narrow_step_skipped", "create"]);
    expect(seen[3]).toContain('"entry":"feed"');
    expect(seen[3]).toContain('"rooms_min":2');
    expect(seen[3]).toContain('"rooms_max":2');
  });

  test("the arrow on a step opened by the card leaves the full sheet in place; Telegram's Back then closes the sheet to the feed (DEC-131)", { annotation: [{ type: "screen", description: "SCR-047" }] }, async ({ page }) => {
    await seedNudge(page, QUIET);
    await setScenario(page, "flow_noisy");
    await open(page, `/?${CUSTOM}`);
    const feedAddress = new URL(page.url());

    await tapCard(page);
    await onStep(page);
    await backArrow(page).click();
    await expect(page.getByRole("dialog", { name: "Новый радар" })).toBeVisible();
    await expect(form(page).locator('[data-section="deal"]')).toBeVisible();
    expect(searchOf(page)).toMatchObject({ rooms_min: "2", rooms_max: "2", entry: "feed" });
    expect(searchOf(page).step).toBeUndefined();

    await press(page, "backButtonClicked");
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await expect.poll(() => new URL(page.url()).pathname).toBe(feedAddress.pathname);
    expect(searchOf(page)).toEqual(Object.fromEntries(feedAddress.searchParams));
    await expect(cards(page).first()).toBeVisible();
  });

  test("rows 13, 14 narrow-follow, -follow-asis: the follow nudge on a noisy flow opens the sheet on the step; «Включить как есть» creates with entry prompt", { annotation: [{ type: "screen", description: "SCR-040" }] }, async ({ page }) => {
    await setScenario(page, "flow_noisy");
    await open(page);
    const seen = traffic(page);

    await chip(page, "rooms").click();
    const rooms = quickSheet(page, "filters/rooms");
    await expect(rooms).toBeVisible();
    await roomButton(rooms, "2").click();
    await visible(page, '[data-slot="bottom-sheet"] [data-action="apply"]').click();
    await expect(nudge(page)).toBeVisible();
    await expect(nudge(page).locator('[data-slot="nudge-flow"]')).toHaveText("≈20 в день");

    await nudge(page).locator('[data-action="enable"]').click();
    await expect(page).toHaveURL(/\/ru\/radars\/new\?/);
    expect(searchOf(page)).toEqual({ city: "tashkent", rooms_min: "2", rooms_max: "2", entry: "prompt", step: "narrow" });
    await onStep(page);
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown"]);

    await expect.poll(() => label(page)).toBe("Включить как есть");
    await subscribe(page).click();
    await expect.poll(() => kinds(seen)).toEqual(["event:narrow_step_shown", "event:narrow_step_skipped", "create"]);
    expect(seen[2]).toContain('"entry":"prompt"');
    expect(seen[2]).toContain('"rooms_min":2');
  });
});
