import { expect, launchApp, setScenario, stubMedia, test } from "@homi/testing/playwright";
import type { Locator, Page } from "@playwright/test";

/**
 * What only a browser shows of the shell's full-screen layers and of `<html>` (KI-41, KI-44, KI-66):
 *
 * - a listing over the feed and a settings sub-page take the focus of the row that opened them, the Tab key reaches
 *   nothing below them in either direction, and Back gives the focus to that row (jsdom sets `inert` and does not
 *   enforce it; the rules of who is marked are in `tests/shell/covering-layers.test.tsx`);
 * - the photo viewer and the fullscreen map over a listing, and the owner's place picker over the form, do the same;
 *   the viewer and the picker are portalled to `body` and leave the whole shell inert;
 * - Back closes the layer on top: a listing over a sub-page, and the city picker of a directly loaded `/filters`;
 * - the first locale change renders `<html>` anew in the same document: a dark, fullscreen Telegram with lite graphics
 *   stays all three, and the safe areas still reach the styles.
 *
 * None of it depends on the session mode, so each test names cookie mode and runs once (the stub user's API limit).
 */

interface Fake {
  emit(eventType: string): void;
}

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });
const html = (page: Page) => page.locator("html");
const pressBack = (page: Page) =>
  page.evaluate(() => (window as unknown as { __homiFakeTelegram: Fake }).__homiFakeTelegram.emit("backButtonClicked"));
const listingLayer = (page: Page) => visible(page, '[data-route="listing"][data-layer="overlay"]');

async function open(page: Page, path: string): Promise<void> {
  await stubMedia(page);
  await launchApp(page, { mode: "cookie", path });
  await expect(html(page)).toHaveAttribute("data-session", "ready");
}

/** Where the focus is: in `layer`, in the rest of the shell (the page below), or outside the shell. */
const focusPlace = (layer: Locator) =>
  layer.evaluate((root) => {
    const active = document.activeElement;
    if (root.contains(active)) {
      return "layer";
    }
    return active !== null && active.closest("[data-shell]") !== null ? "below" : "outside";
  });

/** `layer` has just taken the focus: Tab from its root goes into it, and neither direction reaches the page below. */
async function expectFocusKept(page: Page, layer: Locator): Promise<void> {
  await page.keyboard.press("Tab");
  expect(await focusPlace(layer)).toBe("layer");
  // The first Shift+Tab may return to the root's start; the next ones leave towards what stands before the layer.
  for (const key of ["Shift+Tab", "Shift+Tab", "Shift+Tab", "Tab", "Tab", "Tab"]) {
    await page.keyboard.press(key);
    expect(await focusPlace(layer), key).not.toBe("below");
  }
}

/** The layers are gone: nothing of the shell is left out of reach. */
const expectNothingInert = (page: Page) => expect(page.locator("[data-shell][inert], [data-shell] [inert]")).toHaveCount(0);

test.describe("full-screen layers (cookie mode)", () => {
  test("a listing opened from its card by the keyboard keeps the focus; Back gives it to the card", { annotation: [{ type: "screen", description: "SCR-018" }] }, async ({ page }) => {
    await open(page, "/");
    const card = visible(page, "article[data-listing]").first().locator("a").first();
    await expect(card).toBeVisible();
    await card.focus();
    await page.keyboard.press("Enter");

    const layer = listingLayer(page);
    await expect(layer).toBeFocused();
    await expect(layer.locator('[data-listing-state="loaded"]')).toBeVisible();
    await expectFocusKept(page, layer);

    await pressBack(page);
    await expect(layer).toHaveCount(0);
    await expect(card).toBeFocused();
    await expectNothingInert(page);
  });

  test("a settings sub-page opened from its row by the keyboard keeps the focus; Back gives it to the row", { annotation: [{ type: "screen", description: "SCR-032" }, { type: "screen", description: "SCR-033" }] }, async ({ page }) => {
    await open(page, "/settings");
    const row = visible(page, '[data-settings-row="theme"]');
    await expect(row).toBeVisible();
    await row.focus();
    await page.keyboard.press("Enter");

    const layer = visible(page, '[data-route="settings/theme"]');
    await expect(layer).toBeFocused();
    await expectFocusKept(page, layer);

    await pressBack(page);
    await expect(layer).toHaveCount(0);
    await expect(row).toBeFocused();
    await expectNothingInert(page);
  });

  test("a listing over a sub-page: Back closes the listing, then the sub-page, each usable once it is on top", { annotation: [{ type: "screen", description: "SCR-018" }, { type: "screen", description: "SCR-039" }] }, async ({ page }) => {
    await open(page, "/settings");
    const row = visible(page, '[data-settings-row="hidden"]');
    await row.focus();
    await page.keyboard.press("Enter");
    const subPage = visible(page, '[data-route="settings/hidden"]');
    const opener = subPage.locator("[data-hidden-open]").first();
    await expect(opener).toBeVisible();
    await opener.focus();
    await page.keyboard.press("Enter");
    await expect(listingLayer(page)).toBeFocused();
    await expect(listingLayer(page).locator('[data-listing-state="loaded"]')).toBeVisible();
    await expectFocusKept(page, listingLayer(page));

    await pressBack(page);
    await expect(listingLayer(page)).toHaveCount(0);
    await expect(page).toHaveURL(/\/ru\/settings\/hidden$/);
    await expect(opener).toBeFocused();
    // The sub-page still covers the settings: only the listing's marks are gone.
    await expectFocusKept(page, subPage);

    await pressBack(page);
    await expect(subPage).toHaveCount(0);
    await expect(page).toHaveURL(/\/ru\/settings$/);
    await expect(row).toBeFocused();
    await expectNothingInert(page);
  });

  test("the photo viewer and the fullscreen map over a listing keep the focus; Back gives it to the photo and to the mini map", { annotation: [{ type: "screen", description: "SCR-020" }, { type: "screen", description: "SCR-021" }] }, async ({ page }) => {
    await open(page, "/");
    const card = visible(page, 'article[data-listing="100001"]').first().locator("a").first();
    await card.focus();
    await page.keyboard.press("Enter");
    const listing = listingLayer(page);
    await expect(listing.locator('[data-listing-state="loaded"]')).toBeVisible();
    const shell = page.locator("[data-shell]");

    const photo = listing.locator('[data-hero] [data-slide="0"]');
    await photo.focus();
    await page.keyboard.press("Enter");
    const viewer = page.getByRole("dialog", { name: "Фото" });
    await expect(viewer).toBeFocused();
    await expect(shell).toHaveAttribute("inert", "");
    await expectFocusKept(page, viewer);

    await pressBack(page);
    await expect(viewer).toHaveCount(0);
    await expect(shell).not.toHaveAttribute("inert");
    await expect(photo).toBeFocused();
    // The listing still covers the feed.
    await expectFocusKept(page, listing);

    const mini = listing.locator("button[data-spot-map]");
    await mini.focus();
    await page.keyboard.press("Enter");
    const map = visible(page, "[data-spot-fullscreen]");
    await expect(map).toBeFocused();
    await expectFocusKept(page, map);

    await pressBack(page);
    await expect(map).toHaveCount(0);
    await expect(mini).toBeFocused();
  });

  test("the fullscreen map over a directly loaded listing takes the focus on every opening, so Escape closes it each time", { annotation: [{ type: "screen", description: "SCR-021" }] }, async ({ page }) => {
    await open(page, "/listing/100001");
    const map = visible(page, "[data-spot-fullscreen]");
    for (const opening of ["first", "second", "third"]) {
      const mini = visible(page, "button[data-spot-map]");
      await mini.focus();
      await page.keyboard.press("Enter");
      await expect(map, opening).toBeFocused();

      await page.keyboard.press("Escape");
      await expect(map, opening).toHaveCount(0);
      await expect(page).toHaveURL(/\/ru\/listing\/100001$/);
    }
  });

  test("the owner's place picker is a dialog that keeps the focus, at step «where» and from the form, and gives it back into the form", { annotation: [{ type: "screen", description: "SCR-050" }, { type: "screen", description: "SCR-051" }] }, async ({ page }) => {
    await open(page, "/owner/new");
    const picker = page.getByRole("dialog", { name: "Где квартира?" });
    const form = visible(page, '[data-route="owner"][data-layer="overlay"]');
    const shell = page.locator("[data-shell]");
    await expect(picker).toBeFocused();
    await expect(shell).toHaveAttribute("inert", "");
    await expectFocusKept(page, picker);

    // Step «where» opened with the form in one go: the form itself takes the focus over.
    await picker.locator('[data-action="pick-manual"]').click();
    await expect(picker).toHaveCount(0);
    await expect(shell).not.toHaveAttribute("inert");
    await expect(form).toBeFocused();

    const opener = form.locator('[data-action="map"]');
    await opener.focus();
    await page.keyboard.press("Enter");
    await expect(picker).toBeFocused();
    await expectFocusKept(page, picker);

    await picker.focus();
    await page.keyboard.press("Escape");
    await expect(picker).toHaveCount(0);
    await expect(opener).toBeFocused();
    await expectFocusKept(page, form);
  });

  test("/filters?pick=city loaded directly: Back closes the picker and leaves one sheet, the next Back the sheet (KI-66)", { annotation: [{ type: "screen", description: "SCR-014" }, { type: "screen", description: "SCR-017" }] }, async ({ page }) => {
    await open(page, "/filters?pick=city");
    const picker = visible(page, '[data-slot="city-picker-nested"]');
    await expect(picker).toBeVisible();

    await pressBack(page);
    await expect(picker).toHaveCount(0);
    await expect(page).not.toHaveURL(/[?&]pick=/);
    await expect(visible(page, '[data-route="filters"]')).toHaveCount(1);
    await expect(visible(page, '[data-slot="bottom-sheet"]')).toHaveCount(1);

    await pressBack(page);
    await expect(visible(page, '[data-route="filters"]')).toHaveCount(0);
    await expect(visible(page, '[data-slot="bottom-sheet"]')).toHaveCount(0);
    await expect(visible(page, '[data-route="feed"]')).toBeVisible();
  });
});

test.describe("<html> after the first locale change (cookie mode)", () => {
  test("the dark theme, fullscreen, lite graphics and the safe areas stay (KI-44)", { annotation: [{ type: "screen", description: "SCR-004" }, { type: "screen", description: "SCR-005" }] }, async ({ page }) => {
    /** The height `--top-inset` gives an element: the variable itself computes to an unresolved sum. */
    const topInset = () =>
      page.evaluate(() => {
        const probe = document.createElement("div");
        probe.style.setProperty("padding-top", "var(--top-inset)");
        document.body.append(probe);
        const { paddingTop } = getComputedStyle(probe);
        probe.remove();
        return paddingTop;
      });
    const expectLaunchLook = async () => {
      await expect(html(page)).toHaveAttribute("data-scheme", "dark");
      await expect(html(page)).toHaveClass(/(^|\s)fullscreen(\s|$)/);
      await expect(html(page)).toHaveClass(/(^|\s)lite(\s|$)/);
      await expect(page.locator("body")).toHaveCSS("background-color", "rgb(0, 0, 0)");
      expect(await topInset()).toBe("93px");
    };

    await setScenario(page, "first_launch");
    await page.addInitScript(() => window.localStorage.setItem("homi-graphics", "lite"));
    await launchApp(page, {
      mode: "cookie",
      locale: "en",
      platform: "android",
      colorScheme: "dark",
      safeArea: { top: 47, bottom: 34 },
      contentSafeArea: { top: 46 },
    });
    const english = visible(page, '[data-locale="en"]');
    await expect(english).toBeVisible();
    await expect(page).toHaveURL(/\/ru\/welcome\/language$/);
    await expectLaunchLook();
    await page.evaluate(() => Object.assign(window, { __sameDocument: true }));

    await english.click();

    await expect(page).toHaveURL(/\/en\/welcome\/city$/);
    await expect(html(page)).toHaveAttribute("lang", "en");
    await expect(visible(page, '[data-route="welcome/city"]')).toBeVisible();
    await expectLaunchLook();
    // A reload would run the boot script again and prove nothing.
    expect(await page.evaluate(() => "__sameDocument" in window)).toBe(true);
  });
});
