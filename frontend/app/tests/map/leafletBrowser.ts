import { afterAll, beforeAll, beforeEach, vi } from "vitest";

/** Give markercluster the browser APIs that jsdom lacks so its real zoom and cleanup handlers can run. */
export function stubLeafletBrowserApis(): void {
  const methods = {
    animate: () => undefined,
    getAnimations: () => [],
  };
  const originals = Object.entries(methods).map(([name, value]) => ({
    name,
    value,
    descriptor: Object.getOwnPropertyDescriptor(Element.prototype, name),
  }));

  // `unstubGlobals` (vitest.config.mts) restores globals after every test, so the stub is set before each one.
  beforeEach(() => {
    vi.stubGlobal("matchMedia", () => ({ matches: false }));
  });

  beforeAll(() => {
    for (const { name, value } of originals) {
      Object.defineProperty(Element.prototype, name, { configurable: true, writable: true, value });
    }
  });

  afterAll(() => {
    for (const { name, descriptor } of originals) {
      if (descriptor === undefined) {
        Reflect.deleteProperty(Element.prototype, name);
      } else {
        Object.defineProperty(Element.prototype, name, descriptor);
      }
    }
  });
}
