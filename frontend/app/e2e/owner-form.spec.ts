import { expect, launchApp, setScenario, stubMedia, test } from "@homi/testing/playwright";
import type { Page, Request } from "@playwright/test";

import { failLiveGl } from "./gl-recovery";

/**
 * The owner form end to end on stubs (WP-81, SCR-050 … SCR-053), with the cabinet on (`OWNER_CABINET_ENABLED=true` of
 * the default run's API), in cookie and header mode: a new draft starts at step «where» and «Указать вручную» leads to
 * the questionnaire; the complete stub draft (`01JF…04`, WP-80) opens on the questionnaire, an edit is autosaved by a
 * Server Action within the 600 ms wait, and «Дальше» opens the phone step; Back from the phone step finds the
 * questionnaire again, and Back from the questionnaire closes the form.
 */

const UNTOUCHED = "01JF0000000000000000000001";
const COMPLETE = "01JF0000000000000000000004";

const isServerAction = (request: Request) => request.method() === "POST" && request.headers()["next-action"] !== undefined;

function actions(page: Page): Request[] {
  const sent: Request[] = [];
  page.on("request", (request) => {
    if (isServerAction(request)) {
      sent.push(request);
    }
  });
  return sent;
}

const back = (page: Page) => page.evaluate(() => (window as unknown as { __homiFakeTelegram: { emit(type: string): void } }).__homiFakeTelegram.emit("backButtonClicked"));

for (const mode of ["cookie", "header"] as const) {
  test.describe(`owner form (${mode} mode)`, { annotation: [{ type: "screen", description: "SCR-050" }, { type: "screen", description: "SCR-052" }] }, () => {
    test("gl-crash-picker: a live picker recovers and can confirm on Leaflet", { annotation: [{ type: "screen", description: "SCR-051" }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: "/owner/new?map=gl" });
      const picker = page.locator("[data-owner-picker]");
      const canvas = picker.locator("canvas.maplibregl-canvas");
      const done = picker.locator('[data-action="pick-done"]');
      await expect(canvas).toBeVisible({ timeout: 15_000 });
      await expect(done).toBeEnabled();
      const opened = await page.evaluate(() => performance.timeOrigin);

      await failLiveGl(page);

      await expect(picker.locator(".leaflet-container")).toBeVisible({ timeout: 15_000 });
      await expect(canvas).toHaveCount(0);
      await expect(done).toBeEnabled();
      const sent = actions(page);
      await done.click();

      await expect(page).toHaveURL(new RegExp(`/ru/owner/${UNTOUCHED}$`));
      await expect(page.locator("[data-owner-questionnaire]").filter({ visible: true })).toHaveCount(1);
      // The replacement opens at the stub draft's city centre, which confirmation sends to autosave.
      await expect.poll(() => sent.map((request) => request.postData() ?? "")).toContainEqual(
        expect.stringMatching(/"lat":41\.3111,"lon":69\.2797[,}]/),
      );
      expect(await page.evaluate(() => performance.timeOrigin)).toBe(opened);
    });

    for (const [name, src] of [["the bot's greeting button (WP-93)", "greeting"], ["a piece of news (WP-94)", "news"]] as const) {
      test(`${name} opens the form, reports owner_entry once and leaves no mark in the address`, async ({ page }) => {
        await stubMedia(page);
        const entries: unknown[] = [];
        page.on("request", (request) => {
          if (request.method() === "POST" && new URL(request.url()).pathname === "/bff/events") {
            const event = JSON.parse(request.postData() ?? "{}") as { name?: string; props?: unknown };
            if (event.name === "owner_entry") {
              entries.push(event.props);
            }
          }
        });
        await launchApp(page, { mode, path: `/?owner=new&from=${src}` });

        await expect(page).toHaveURL(new RegExp(`/ru/owner/${UNTOUCHED}/place\\?first=1$`));
        await expect.poll(() => entries).toEqual([{ src }]);
        await back(page);
        await expect(page).not.toHaveURL(/from=/);
        await back(page);
        await expect(page).toHaveURL(/\/ru\/?$/);
        expect(entries).toHaveLength(1);
      });
    }

    test("a publish that goes to review: «На проверке» with the code and «Открыть бот»; a direct load shows it again (WP-94)", { annotation: [{ type: "screen", description: "SCR-056" }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: `/owner/${COMPLETE}/mode` });
      const publish = page.locator('[data-action="publish"]').filter({ visible: true });
      await expect(publish).toBeEnabled();
      await expect(page.getByText("После публикации квартиру увидят и на открытом сайте HOMI:", { exact: false })).toBeVisible();
      // The answer of the publish, and the listing as every later read shows it.
      await setScenario(page, "review");
      await publish.click();

      await expect(page).toHaveURL(new RegExp(`/ru/owner/${COMPLETE}/done$`));
      const done = page.locator('[data-owner-step="done"]').filter({ visible: true });
      await expect(done.locator("[data-owner-title]")).toHaveText("На проверке");
      await expect(done.locator("[data-review-code]")).toContainText("4821");
      await expect(done.locator("[data-confetti-piece]")).toHaveCount(0);
      await expect(done.locator('[data-action="mine"]')).toHaveText("Мои объявления");
      await expect(done.locator('[data-action="open-bot"]')).toHaveText("Открыть бот");

      await setScenario(page, "review_no_code");
      await launchApp(page, { mode, path: `/owner/${COMPLETE}/done` });
      await expect(done.locator('[data-done="review"]')).toContainText("Перед публикацией объявление проходит обычную проверку.");
      await expect(done.locator("[data-review-got]")).toHaveText("Кружок получили — проверяем.");
      await expect(done.locator("[data-review-code]")).toHaveCount(0);
      await setScenario(page, null);
    });

    test("a publish the review refused: «Не опубликовано» and «Мои объявления» alone (WP-95)", { annotation: [{ type: "screen", description: "SCR-056" }] }, async ({ page }) => {
      await stubMedia(page);
      await launchApp(page, { mode, path: `/owner/${COMPLETE}/mode` });
      const publish = page.locator('[data-action="publish"]').filter({ visible: true });
      await expect(publish).toBeEnabled();
      await setScenario(page, "refused");
      await publish.click();

      await expect(page).toHaveURL(new RegExp(`/ru/owner/${COMPLETE}/done$`));
      const done = page.locator('[data-owner-step="done"]').filter({ visible: true });
      await expect(done.locator("[data-owner-title]")).toHaveText("Не опубликовано");
      await expect(done.locator('[data-done="refused"]')).toContainText("Объявление не прошло проверку");
      await expect(done.locator("[data-confetti-piece]")).toHaveCount(0);
      await expect(done.locator("[data-owner-footer] [data-action]")).toHaveText(["Мои объявления"]);
      // The only button fills the bar (the phone project is 390 px wide).
      expect((await done.locator('[data-action="mine"]').boundingBox())!.width).toBeGreaterThan(340);

      await done.locator('[data-action="mine"]').click();
      await expect(page.locator('[data-owner-status="refused"]').filter({ visible: true })).toHaveText("Не опубликовано");
      await setScenario(page, null);
    });

    test("a new draft starts at step «where»; «Указать вручную» opens the questionnaire", { annotation: [{ type: "screen", description: "SCR-051" }] }, async ({ page }) => {
      await stubMedia(page);
      const sent = actions(page);
      await launchApp(page, { mode, path: "/owner/new" });

      await expect(page).toHaveURL(new RegExp(`/ru/owner/${UNTOUCHED}/place\\?first=1$`));
      expect(sent.length).toBeGreaterThan(0);
      // The picker's map is ready: «Готово» is enabled only then (a failed map shows a line in its place).
      await expect(page.locator('[data-owner-picker] [data-action="pick-done"]')).toBeEnabled({ timeout: 15_000 });
      await page.locator('[data-action="pick-manual"]').click();

      await expect(page).toHaveURL(new RegExp(`/ru/owner/${UNTOUCHED}$`));
      await expect(page.locator("[data-owner-questionnaire]").filter({ visible: true })).toHaveCount(1);
      await expect(page.locator("[data-owner-title]").first()).toHaveText("Сдать квартиру");
    });

    test("the complete draft: an edit is autosaved, «Дальше» opens the phone step, Back returns, Back closes", { annotation: [{ type: "screen", description: "SCR-053" }] }, async ({ page }) => {
      await stubMedia(page);
      const sent = actions(page);
      await launchApp(page, { mode, path: `/owner/${COMPLETE}` });
      // A step pushed from the form loaded directly shows the form's overlay copy over it: the visible one counts.
      const form = page.locator("[data-owner-questionnaire]").filter({ visible: true });
      await expect(form).toBeVisible();

      await page.locator('[data-rooms="3"]').click();
      await expect.poll(() => sent.length, { timeout: 5000 }).toBeGreaterThan(0);

      await page.locator('[data-action="next"]').click();
      await expect(page).toHaveURL(new RegExp(`/ru/owner/${COMPLETE}/phone$`));
      await expect(page.locator('[data-owner-step="phone"]')).toBeVisible();
      await expect(page.locator('[data-action="share-phone"]')).toBeEnabled();

      await back(page);
      await expect(page).toHaveURL(new RegExp(`/ru/owner/${COMPLETE}$`));
      await expect(form).toBeVisible();

      // Loaded directly: nothing of this launch is below the form, so closing it goes to its parent.
      await back(page);
      await expect(page).toHaveURL(/\/ru\/settings$/);
    });
  });
}
