import { expect, type Locator } from "@playwright/test";

/** Waits until React has taken the element over: a click before that does only what the plain HTML does. */
export async function hydrated(element: Locator) {
  await expect.poll(() => element.evaluate((node) => Object.keys(node).some((key) => key.startsWith("__reactProps$")))).toBe(true);
}
