import { type RefObject, useEffect, useState } from "react";

import type { Flat } from "../../../lib/landing/pins";
import { nextTimed, type Scene } from "../../../lib/motion/scene";
import type { MapPan } from "./useMapPan";

type Tap = { x: number; y: number; down: boolean; fading?: boolean };

/** The middle of an element in points of the phone's screen; `null` when it is not drawn. */
function middleOf(screen: HTMLElement, selector: string): { x: number; y: number } | null {
  const box = screen.querySelector(selector)?.getBoundingClientRect();
  const frame = screen.getBoundingClientRect();
  if (!box?.width || !frame.width) return null;
  const scale = frame.width / screen.offsetWidth;
  return { x: (box.left + box.width / 2 - frame.left) / scale, y: (box.top + box.height / 2 - frame.top) / scale };
}

/** A new dot fades in where it is wanted; one that stays glides to its next place. */
function TapDot({ tap }: { tap: Tap | null }) {
  return tap && (
    <span
      className="phone-tap"
      aria-hidden="true"
      data-down={tap.down || undefined}
      data-fading={tap.fading || undefined}
      style={{ translate: `${tap.x}px ${tap.y}px` }}
    />
  );
}

/** What is pressed to come to a moment of the show; the other moments are scrolls. */
const pressed: Record<string, string> = {
  "filters 0": "filters",
  "filters 1": "rooms-2",
  "filters 3": "district-chilonzor",
  "filters 4": "district-mirobod",
  "filters 5": "noAgents",
  "map 0": "show",
  "map 1": "example",
};
const GLIDE_MS = 750;
const PRESS_MS = 130;
const FADE_MS = 250;

/** The cursor of the timed show (LND-009): it glides to the next button and presses it just before the change. */
export function ScriptCursor({ screen, scene }: { screen: RefObject<HTMLElement | null>; scene: Scene }) {
  const [tap, setTap] = useState<Tap | null>(null);
  useEffect(() => {
    const next = nextTimed(scene);
    const target = next && pressed[`${next.step} ${next.beat}`];
    const timers = [window.setTimeout(() => {
      setTap((shown) => shown && { ...shown, down: false, fading: !target });
    }, PRESS_MS)];
    if (next && target) {
      timers.push(
        window.setTimeout(() => {
          const at = screen.current && middleOf(screen.current, `[data-tap="${target}"]`);
          setTap(at && { ...at, down: false });
        }, Math.max(PRESS_MS, next.delay - GLIDE_MS)),
        window.setTimeout(() => setTap((shown) => shown && { ...shown, down: true }), next.delay - PRESS_MS),
      );
    } else timers.push(window.setTimeout(() => setTap(null), PRESS_MS + FADE_MS));
    return () => timers.forEach((timer) => window.clearTimeout(timer));
  }, [screen, scene]);
  return <TapDot tap={tap} />;
}

const CYCLE_MS = 5000;
const CYCLES = 4;
const DRAG = { x: -80, y: 22 };

/**
 * The demo finger of the live map (LND-009): it presses a price near the middle, then drags the map. The parent takes
 * it away for good at the visitor's first touch; it also ends by itself, since nothing may move for ever beside text.
 */
export function DemoFinger({ screen, plane, pan, pins, choose }: {
  screen: RefObject<HTMLElement | null>;
  plane: RefObject<HTMLElement | null>;
  pan: MapPan;
  pins: readonly Flat[];
  choose: (flat: Flat) => void;
}) {
  const [tap, setTap] = useState<Tap | null>(null);
  useEffect(() => {
    const timers: number[] = [];
    const later = (run: () => void, delay: number) => timers.push(window.setTimeout(run, delay));
    const shown = new Set<number>();

    function cycle() {
      const frame = screen.current;
      const map = plane.current;
      if (!frame || !map) return;
      const middle = { x: frame.offsetWidth / 2, y: 400 };
      let best: { flat: Flat; at: { x: number; y: number }; far: number } | null = null;
      for (const flat of pins) {
        const at = shown.has(flat.number) ? null : middleOf(frame, `[data-number="${flat.number}"]:not([data-chosen])`);
        const far = at ? Math.hypot(at.x - middle.x, at.y - middle.y) : Infinity;
        // Within the free part of the map: under the chips, over the card.
        if (at && at.x > 40 && at.x < frame.offsetWidth - 40 && at.y > 190 && at.y < 600 && (!best || far < best.far)) best = { flat, at, far };
      }
      if (!best) return;
      const { flat, at } = best;
      shown.add(flat.number);
      setTap({ ...at, down: false });
      later(() => setTap({ ...at, down: true }), 900);
      later(() => choose(flat), 1050);
      later(() => setTap({ ...at, down: false }), 1250);
      later(() => setTap({ ...at, down: true }), 2200);
      later(() => {
        const way = pan.moveBy(DRAG, undefined, 900);
        setTap({ x: at.x + way.x, y: at.y + way.y, down: true });
      }, 2350);
      later(() => setTap(null), 3500);
    }

    for (let index = 0; index < CYCLES; index += 1) later(cycle, 700 + index * CYCLE_MS);
    return () => {
      timers.forEach((timer) => window.clearTimeout(timer));
      pan.freeze();
    };
  }, [screen, plane, pan, pins, choose]);
  return <TapDot tap={tap} />;
}
