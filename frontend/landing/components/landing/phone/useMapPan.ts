import { type MouseEvent, type PointerEvent as ReactPointerEvent, type RefObject, useLayoutEffect, useMemo } from "react";

import { mapSize, type Place } from "../../../lib/landing/pins";

/** A longer way in px is a drag, not a click (BR-LND-017). */
const CLICK_SLOP = 4;

export type MapPan = ReturnType<typeof createPan>;

/** The place nearest to `to` at which the map still covers the phone. */
export function clampPan(to: Place, plane: { left: number; top: number }, viewport: { width: number; height: number }): Place {
  return {
    x: Math.max(viewport.width - mapSize.width - plane.left, Math.min(-plane.left, to.x)),
    y: Math.max(viewport.height - mapSize.height - plane.top, Math.min(-plane.top, to.y)),
  };
}

function createPan(plane: RefObject<HTMLElement | null>) {
  let at: Place = { x: 0, y: 0 };
  let drag: { id: number; x: number; y: number; from: Place; scale: number } | null = null;
  let dragged = false;

  // The demo's destination is already in `at` during the CSS transition. Take over at the painted position.
  function freeze() {
    const element = plane.current;
    if (!element?.style.transition.startsWith("translate")) return;
    // Before the first animation frame the map can still be at its initial CSS value.
    const painted = getComputedStyle(element).translate;
    const [x, y = 0] = painted === "none" ? [0] : painted.split(/\s+/).map(parseFloat);
    at = { x, y };
    element.style.transition = "none";
    element.style.translate = `${x}px ${y}px`;
  }

  function cancelDrag() {
    drag = null;
    window.removeEventListener("pointerup", finish, true);
    window.removeEventListener("pointercancel", finish, true);
    window.removeEventListener("blur", cancelDrag);
  }

  function finish(event: PointerEvent) {
    if (!drag || drag.id !== event.pointerId) return;
    dragged ||= event.type === "pointercancel" || Math.hypot(event.clientX - drag.x, event.clientY - drag.y) > CLICK_SLOP;
    cancelDrag();
  }

  /** Moves the map by `by` points from `from`; gives the way it really went. */
  function moveBy(by: Place, from = at, ms = 0): Place {
    const element = plane.current;
    const viewport = element?.offsetParent;
    if (!element || !viewport) return { x: 0, y: 0 };
    at = clampPan(
      { x: from.x + by.x, y: from.y + by.y },
      { left: element.offsetLeft, top: element.offsetTop },
      { width: viewport.clientWidth, height: viewport.clientHeight },
    );
    element.style.transition = ms ? `translate ${ms}ms ease-in-out` : "none";
    element.style.translate = `${at.x}px ${at.y}px`;
    return { x: at.x - from.x, y: at.y - from.y };
  }

  return {
    moveBy,
    freeze,
    cancelDrag,
    reset() {
      cancelDrag();
      dragged = false;
      at = { x: 0, y: 0 };
      plane.current?.style.removeProperty("transition");
      plane.current?.style.removeProperty("translate");
    },
    /** Tab can reach a price outside the clipped viewport, or beneath the card. */
    reveal(pin: HTMLElement) {
      const element = plane.current;
      const viewport = element?.offsetParent;
      if (!element || !viewport || drag) return;
      freeze();
      const x = element.offsetLeft + at.x + pin.offsetLeft;
      const y = element.offsetTop + at.y + pin.offsetTop;
      const half = pin.offsetWidth / 2 + 6;
      const card = viewport.querySelector<HTMLElement>(".phone-map-card[data-open]");
      const bottom = card?.offsetTop ?? viewport.clientHeight;
      if (x < half || x > viewport.clientWidth - half || y < 56 || y > bottom - 24) {
        moveBy({ x: viewport.clientWidth / 2 - x, y: bottom / 2 - y });
      }
    },
    handlers: {
      onPointerDown({ currentTarget, pointerId, clientX, clientY, isPrimary, button }: ReactPointerEvent<HTMLElement>) {
        if (!isPrimary || button !== 0 || drag) return;
        freeze();
        dragged = false;
        const scale = currentTarget.getBoundingClientRect().width / mapSize.width;
        drag = { id: pointerId, x: clientX, y: clientY, from: at, scale: scale || 1 };
        // Capture only after crossing the threshold so a tap still targets the original button.
        window.addEventListener("pointerup", finish, true);
        window.addEventListener("pointercancel", finish, true);
        window.addEventListener("blur", cancelDrag);
      },
      onPointerMove({ currentTarget, pointerId, pointerType, clientX, clientY }: ReactPointerEvent<HTMLElement>) {
        if (!drag || drag.id !== pointerId) return;
        const way = { x: clientX - drag.x, y: clientY - drag.y };
        if (!dragged && Math.hypot(way.x, way.y) <= CLICK_SLOP) return;
        if (!dragged) currentTarget.setPointerCapture?.(pointerId);
        dragged = true;
        // A finger moves the map sideways only: up and down it scrolls the page (`touch-action`).
        moveBy({ x: way.x / drag.scale, y: pointerType === "touch" ? 0 : way.y / drag.scale }, drag.from);
      },
      onKeyDownCapture() {
        dragged = false;
      },
      onClickCapture(event: MouseEvent) {
        if (!dragged) return;
        dragged = false;
        event.stopPropagation();
      },
    },
  };
}

/** Drags the map inside the phone (LND-008). The place lives in the element, so a drag draws nothing again. */
export function useMapPan(plane: RefObject<HTMLElement | null>, live: boolean): MapPan {
  const pan = useMemo(() => createPan(plane), [plane]);
  useLayoutEffect(() => {
    if (!live) pan.reset();
    return pan.cancelDrag;
  }, [pan, live]);
  return pan;
}
