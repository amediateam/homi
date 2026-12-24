"use client";

import { type RefObject, useLayoutEffect } from "react";

import { coverBelow, uncover } from "./coveringLayers";

/**
 * Everything below the full-screen layer `ref` is `inert` while the layer is shown and `active` (KI-41, the rules in
 * `coveringLayers.ts`). A layout effect, so a layer hidden with its cached route (`<Activity>`), closed by a swipe or
 * unmounted by a navigation lets go in the same commit.
 */
export function useCoveringLayer(ref: RefObject<HTMLElement | null>, active = true): void {
  useLayoutEffect(() => {
    const layer = ref.current;
    return layer === null || !active ? undefined : coverBelow(layer);
  }, [ref, active]);
}

/**
 * The focus rule of a full-screen layer (D-12, KI-41): each showing — a mount, a cached route shown again, a new
 * `opening` — moves the focus to the layer's root `ref` without scrolling, unless a child layer already took it, and
 * closing gives it back to the element that had it, when that is still in the document. The root needs `tabIndex={-1}`
 * and no visible ring. Not for a sheet: Radix owns the focus there.
 */
export function useLayerFocus(ref: RefObject<HTMLElement | null>, opening = 0): void {
  useLayoutEffect(() => {
    const root = ref.current;
    if (root === null) {
      return undefined;
    }
    const before = document.activeElement;
    if (root.contains(before)) {
      return undefined;
    }
    root.focus({ preventScroll: true });
    return () => {
      if (before instanceof HTMLElement && before !== document.body && document.contains(before)) {
        // It lies below the closing layer, and an inert element takes no focus.
        uncover();
        before.focus({ preventScroll: true });
      }
    };
  }, [ref, opening]);
}
