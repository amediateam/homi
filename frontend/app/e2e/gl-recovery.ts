import type { Page } from "@playwright/test";

export async function failLiveGl(page: Page): Promise<void> {
  await page.evaluate(() => {
    window.dispatchEvent(new ErrorEvent("error", { message: "WebGL: CONTEXT_LOST_WEBGL" }));
  });
}

/** Counts canvases even if the renderer is removed before the next locator assertion. */
export async function watchGlCanvases(page: Page): Promise<() => Promise<number>> {
  await page.addInitScript(() => {
    const seen = new WeakSet<Element>();
    const state = { count: 0 };
    const selector = "canvas.maplibregl-canvas";
    Object.assign(window, { __glCanvases: state });
    const record = (canvas: Element) => {
      if (!seen.has(canvas)) {
        seen.add(canvas);
        state.count += 1;
      }
    };
    new MutationObserver((changes) => {
      for (const change of changes) {
        for (const node of change.addedNodes) {
          if (node instanceof Element) {
            if (node.matches(selector)) {
              record(node);
            }
            node.querySelectorAll(selector).forEach(record);
          }
        }
      }
    }).observe(document, { childList: true, subtree: true });
  });
  return () => page.evaluate(() => (window as unknown as { __glCanvases: { count: number } }).__glCanvases.count);
}
