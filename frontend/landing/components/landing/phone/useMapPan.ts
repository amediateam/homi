import { type MouseEvent, type PointerEvent, type RefObject, useMemo } from "react";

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
    handlers: {
      onPointerDown({ currentTarget, pointerId, clientX, clientY, isPrimary, button }: PointerEvent<HTMLElement>) {
        if (!isPrimary || button !== 0) return;
        dragged = false;
        const scale = currentTarget.getBoundingClientRect().width / mapSize.width;
        drag = { id: pointerId, x: clientX, y: clientY, from: at, scale: scale || 1 };
      },
      onPointerMove({ currentTarget, pointerId, pointerType, clientX, clientY }: PointerEvent<HTMLElement>) {
        if (drag?.id !== pointerId) return;
        const way = { x: clientX - drag.x, y: clientY - drag.y };
        if (!dragged && Math.hypot(way.x, way.y) <= CLICK_SLOP) return;
        if (!dragged) currentTarget.setPointerCapture?.(pointerId);
        dragged = true;
        // A finger moves the map sideways only: up and down it scrolls the page (`touch-action`).
        moveBy({ x: way.x / drag.scale, y: pointerType === "touch" ? 0 : way.y / drag.scale }, drag.from);
      },
      onPointerUp() {
        drag = null;
      },
      onPointerCancel() {
        drag = null;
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
export function useMapPan(plane: RefObject<HTMLElement | null>): MapPan {
  return useMemo(() => createPan(plane), [plane]);
}
