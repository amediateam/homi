import type { RefObject } from "react";

/** A map's layout effect owns this element until cleanup, even when Activity keeps the hidden DOM connected. */
export function createMapRun(container: RefObject<HTMLElement | null>, element: HTMLElement) {
  let active = true;
  return {
    isCurrent: () => active && container.current === element && element.isConnected,
    end() {
      active = false;
    },
  };
}

/** Cleanup of a partially initialized renderer must leave its failure handler reachable. */
export function removePartialMap(remove: (() => void) | undefined): void {
  try {
    remove?.();
  } catch {
    // The original construction error still determines the fallback.
  }
}
