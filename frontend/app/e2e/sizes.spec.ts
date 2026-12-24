import { expect, launchApp, setScenario, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

import { DRAFT, OWN_LISTING, RADAR, SHOWS_TIMEOUT_MS } from "./support/pages";

/**
 * The exact sizes of the interface (KI-33): one spacing step is 4 px although the root font is 15 px, and what grew
 * with it still fits a narrow phone — the four buttons of the owner's footer in one row, the filter sheet and the owner
 * form without a sideways overflow at 320 px in every locale.
 *
 * Sizes do not depend on the session mode, so each test names cookie mode and runs once (the stub user's API limit).
 */

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });

/**
 * What of `selector`'s content is drawn past an edge of the screen: the boxes, and the texts, whose lines may be wider
 * than their box. The layers cut their content (`overflow-x: hidden`), so no scroll width tells. Left out: what
 * lies in a part that clips or scrolls by itself (a strip, a truncated line) and the visually hidden inputs.
 */
const pastTheEdges = (page: Page, selector: string) =>
  visible(page, selector)
    .first()
    .evaluate((root) => {
      const width = document.documentElement.clientWidth;
      const clipped = (element: Element | null) => {
        for (let node = element; node !== null && node !== root; node = node.parentElement) {
          if (getComputedStyle(node).overflowX !== "visible") {
            return true;
          }
        }
        return false;
      };
      const past = (box: DOMRect) => box.width > 1 && box.height > 0 && (box.left < -0.5 || box.right > width + 0.5);
      const found: string[] = [];
      for (const element of [root, ...root.querySelectorAll("*")]) {
        if (element !== root && clipped(element.parentElement)) {
          continue;
        }
        if (past(element.getBoundingClientRect())) {
          found.push(`<${element.tagName.toLowerCase()}> ${(element.textContent ?? "").slice(0, 40)}`);
        }
        if (element !== root && clipped(element)) {
          continue;
        }
        for (const node of element.childNodes) {
          if (node.nodeType !== Node.TEXT_NODE) {
            continue;
          }
          const range = document.createRange();
          range.selectNodeContents(node);
          if ([...range.getClientRects()].some(past)) {
            found.push(`text «${(node.textContent ?? "").slice(0, 40)}»`);
          }
        }
      }
      return found;
    });

test.describe("exact sizes (cookie mode)", () => {
  test("one spacing step is 4 px: the heights of the scale's controls", async ({ page }) => {
    await launchApp(page, { mode: "cookie", path: "/ru/dev/ui" });
    const height = (id: string) => visible(page, `[data-testid="${id}"]`).evaluate((element) => getComputedStyle(element).height);
    await expect(visible(page, '[data-testid="gallery-glass-button"]')).toBeVisible();

    // The reason for a scale in px: a step in rem would follow this.
    expect(await page.evaluate(() => getComputedStyle(document.documentElement).fontSize)).toBe("15px");
    // 12, 10 and 9 steps (`h-12`, `h-10`, `h-9`).
    expect(await height("gallery-glass-button")).toBe("48px");
    expect(await height("gallery-open-sheet-full")).toBe("40px");
    expect(await height("gallery-filter-chip-apartment")).toBe("36px");
  });

  for (const [path, action, screen] of [
    ["/filters", "apply", "SCR-014"],
    ["/radars/new", "subscribe", "SCR-029"],
    [`/radars/${RADAR}/edit`, "save", "SCR-030"],
  ] as const) {
    test(`the main button of ${path} is 48 px high`, { annotation: [{ type: "screen", description: screen }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode: "cookie", path: `/ru${path}` });
      const button = visible(page, `[data-slot="filters-footer"] [data-action="${action}"]`);
      await expect(button).toBeVisible({ timeout: SHOWS_TIMEOUT_MS });
      expect(await button.evaluate((element) => getComputedStyle(element).height)).toBe("48px");
    });
  }

  for (const width of [375, 390]) {
    test(`the owner's footer at ${width} px: «Отклики» across the bar, the four other buttons in one row under it`, { annotation: [{ type: "screen", description: "SCR-059" }] }, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 });
      await stubMedia(page);
      await launchApp(page, { mode: "cookie", path: `/ru/listing/${OWN_LISTING}` });
      const buttons = visible(page, '[data-owner-footer] [data-owner-actions="panel"] [data-action]');
      await expect(buttons).toHaveText([/^Отклики/, "Изменить", "Пауза", "Сдано", "Снять"], { timeout: SHOWS_TIMEOUT_MS });

      const boxes = await buttons.evaluateAll((elements) =>
        elements.map((element) => {
          const { left, right, top, bottom } = element.getBoundingClientRect();
          return { left, right, top, bottom, cut: element.scrollWidth > element.clientWidth };
        }),
      );
      const [requests, ...row] = boxes;
      expect(new Set(row.map((box) => Math.round(box.top))).size, "rows under «Отклики»").toBe(1);
      expect(row[0].top).toBeGreaterThanOrEqual(requests.bottom);
      // The bar's own 16 px padding on both sides.
      expect(Math.min(...boxes.map((box) => box.left))).toBeGreaterThanOrEqual(15.5);
      expect(Math.max(...boxes.map((box) => box.right))).toBeLessThanOrEqual(width - 15.5);
      expect(boxes.filter((box) => box.cut), "buttons whose label does not fit").toEqual([]);
    });
  }
});

test.describe("a 320 px phone (cookie mode)", () => {
  test.use({ viewport: { width: 320, height: 640 } });

  for (const locale of ["ru", "uz", "en"] as const) {
    test(`${locale}: nothing of the filter sheet and of the owner form is drawn past the screen's edges`, { annotation: [{ type: "screen", description: "SCR-014" }, { type: "screen", description: "SCR-050" }] }, async ({ page }) => {
      await stubMedia(page);
      // `uz` and `en` are stub profiles of their own: the saved language decides the address (the locale guard).
      await setScenario(page, locale === "ru" ? null : locale);
      await launchApp(page, { mode: "cookie", locale, path: `/${locale}/filters` });
      await expect(page.locator("html")).toHaveAttribute("data-session", "ready");
      await expect(visible(page, '[data-route="filters"] [data-section="deal"]')).toBeVisible({ timeout: SHOWS_TIMEOUT_MS });
      await expect(page).toHaveURL(new RegExp(`/${locale}/filters`));
      expect(await page.evaluate(() => document.documentElement.clientWidth)).toBe(320);
      // The sheet cuts what its body scrolls, so the body is a root of its own beside the header and the footer.
      for (const part of ['[data-slot="bottom-sheet"]', '[data-slot="bottom-sheet-body"]']) {
        await expect.poll(() => pastTheEdges(page, part), `${locale}: ${part}`).toEqual([]);
      }

      await page.goto(`/${locale}/owner/${DRAFT}`);
      await expect(visible(page, "[data-owner-questionnaire] [data-owner-footer]")).toBeVisible({ timeout: SHOWS_TIMEOUT_MS });
      await expect(page).toHaveURL(new RegExp(`/${locale}/owner/${DRAFT}$`));
      expect(await page.evaluate(() => document.documentElement.clientWidth)).toBe(320);
      await expect.poll(() => pastTheEdges(page, "[data-owner-questionnaire]"), `${locale}: the owner form`).toEqual([]);
    });
  }
});
