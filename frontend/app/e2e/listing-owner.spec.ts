import { expect, launchApp, stubMedia, test } from "@homi/testing/playwright";
import type { Page } from "@playwright/test";

/**
 * The owner tiers on a listing end to end on stubs (WP-83, BR-APP-100 … BR-APP-102, SCR-062), in cookie and header
 * mode: the native self-placed `10000001` shows the chip «Опубликовано на HOMI», whose tap opens the sheet with HOMI's
 * paragraphs; it has no «Источник» and its single history entry names HOMI. The legacy self-placed `100024` says who
 * placed it without naming HOMI (WP-94). The claimed `100025` shows its section and no chip.
 */

const visible = (page: Page, selector: string) => page.locator(selector).filter({ visible: true });

for (const mode of ["cookie", "header"] as const) {
  test.describe(`listing owner tiers (${mode} mode)`, { annotation: [{ type: "screen", description: "SCR-018" }] }, () => {
    test("a self-placed listing: the chip opens the info sheet; no source section", { annotation: [{ type: "screen", description: "SCR-062" }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: "/listing/10000001" });
      await expect(page.locator("[data-listing-state='loaded']").first()).toBeVisible();
      const chip = visible(page, "[data-owner-chip] > button");
      await expect(chip).toHaveText("Опубликовано на HOMI");
      await expect(visible(page, '[data-section="sources"]')).toHaveCount(0);

      await chip.click();
      await expect(page).toHaveURL(/\/ru\/listing\/10000001\/owner$/);
      const sheet = visible(page, '[data-route="listing/owner"]');
      await expect(page.getByRole("dialog", { name: "Опубликовано на HOMI" })).toBeVisible();
      await expect(sheet.locator('[data-owner-text="owner.info.selfText"]')).toContainText("Автор сам разместил это объявление на HOMI");
      await expect(sheet.locator('[data-owner-text="owner.info.checked"]')).toBeVisible();
      await sheet.locator('[data-action="ok"]').click();
      await expect(page).toHaveURL(/\/ru\/listing\/10000001$/);
    });

    test("a listing its owner placed on the source: the chip and the sheet do not name HOMI (WP-94)", { annotation: [{ type: "screen", description: "SCR-062" }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: "/listing/100024" });
      await expect(page.locator("[data-listing-state='loaded']").first()).toBeVisible();
      const chip = visible(page, "[data-owner-chip] > button");
      await expect(chip).toHaveText("Разместил хозяин");

      await chip.click();
      const texts = visible(page, '[data-route="listing/owner"] [data-owner-text]');
      await expect(texts).toHaveCount(1);
      await expect(texts).toContainText("в сервисе, из которого мы его получили");
    });

    test("a claimed owner: its section, no chip", async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: "/listing/100025" });
      await expect(visible(page, '[data-section="claimed-owner"]')).toContainText("Хозяин — со слов объявления");
      await expect(page.locator("[data-owner-chip]")).toHaveCount(0);
    });
  });
}
