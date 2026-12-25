"use client";

import { type RefObject, useLayoutEffect } from "react";

import { coverBelow, outsideShell, uncover } from "./coveringLayers";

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

/** What had the focus before a layer took it, and the layer that element lies in (or is the root of), if any. */
interface Opener {
  element: Element | null;
  layer: HTMLElement | null;
}

/** The roots of the layers shown now that hold the focus rule. */
const openers = new Map<HTMLElement, Opener>();

/** The innermost of those layers around `element`. */
function layerAround(element: Element | null): HTMLElement | null {
  let inner: HTMLElement | null = null;
  for (const layer of openers.keys()) {
    if (layer.contains(element) && (inner === null || inner.contains(layer))) {
      inner = layer;
    }
  }
  return inner;
}

/** `layer` lies over `root`: inside it, or portalled out of the shell that holds `root` (the viewer, the place picker). */
function liesOver(layer: HTMLElement, root: HTMLElement): boolean {
  return layer !== root && (root.contains(layer) || (outsideShell(layer) && !outsideShell(root)));
}

/** The layer over `root` that took the focus first, when a layer over `root` has it: the one opened from below `root`. */
function childWithFocus(root: HTMLElement): HTMLElement | null {
  let child = layerAround(document.activeElement);
  if (child === null || !liesOver(child, root)) {
    return null;
  }
  for (let below = openers.get(child)?.layer ?? null; below !== null && liesOver(below, root); below = openers.get(child)?.layer ?? null) {
    child = below;
  }
  return child;
}

/**
 * The focus rule of a full-screen layer (D-12, KI-41): each showing — a mount, a cached route shown again, a new
 * `opening` — moves the focus to the layer's root `ref` without scrolling, unless a child layer already took it, and
 * closing gives it back to the element that had it, when that is still in the document. The root needs `tabIndex={-1}`
 * and no visible ring. Not for a sheet: Radix owns the focus there.
 *
 * A child layer mounted in the same commit (a listing pushed with its photos, the owner form at step «where») runs its
 * effect first. This layer then goes between the two: the child will give the focus back to this root, and this layer
 * to what had it before both. When both close in one commit React cleans up the parent first, so a layer whose opener
 * lay in a layer that is already closed leaves the focus where that one put it.
 */
export function useLayerFocus(ref: RefObject<HTMLElement | null>, opening = 0): void {
  useLayoutEffect(() => {
    const root = ref.current;
    if (root === null) {
      return undefined;
    }
    const active = document.activeElement;
    const child = childWithFocus(root);
    if (child !== null) {
      openers.set(root, openers.get(child)!);
      openers.set(child, { element: root, layer: root });
    } else if (root.contains(active)) {
      return undefined;
    } else {
      openers.set(root, { element: active, layer: layerAround(active) });
      // A cached copy shown again may still carry the mark of the layer below it: this effect can run before the one
      // that registers its own `RouteOverlay` (the fullscreen map, whose content holds the focus rule).
      uncover();
      root.focus({ preventScroll: true });
    }
    return () => {
      const before = openers.get(root);
      openers.delete(root);
      if (before === undefined || (before.layer !== null && !openers.has(before.layer))) {
        return;
      }
      const { element } = before;
      if (element instanceof HTMLElement && element !== document.body && document.contains(element)) {
        // It lies below the closing layer, and an inert element takes no focus.
        uncover();
        element.focus({ preventScroll: true });
      }
    };
  }, [ref, opening]);
}
