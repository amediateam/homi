"use client";

import { useSearchParams } from "next/navigation";
import { type RefObject, useEffect, useRef } from "react";

import { usePathname } from "@/i18n/navigation";
import { reportError } from "@/lib/errors/report";
import { isRootTab, matchRoute, parentOf } from "@/lib/navigation/routes";
import { tg } from "@/lib/telegram";
import { onRefreshKick, refreshHandlerFor, useRefreshHandler } from "@/lib/ui/shellState";

/** The indicator offset, in px, past which a release refreshes (`03` §3.4). */
export const PULL_TRIGGER_PX = 72;
/** The largest indicator offset, in px. */
export const PULL_MAX_PX = 110;
/** Where the indicator stands while the spinner turns, in px. */
export const PULL_SPINNER_PX = 64;
/** The settle into the spinner, and the way back to rest short of the trigger (WP-90, BR-APP-124). */
export const PULL_SETTLE_MS = 340;
/** The spinner turns at least this long after the settle, so a quick answer does not make it flash. */
export const PULL_MIN_SPIN_MS = 450;
/** The spinner's exit: it shrinks and fades. */
export const PULL_EXIT_MS = 260;
/** The indicator moves at half the finger's distance. */
const PULL_RATIO = 0.5;
/** The indicator rests this far above its top edge, hidden under the top bar. */
const REST_OFFSET_PX = 60;

/** Legacy's spring of the settle: CSS `linear()` with a light overshoot at the end (27 stops). */
export const SPRING_EASING =
  "linear(0 0%, 0.021 4%, 0.075 8%, 0.145 12%, 0.225 15%, 0.308 19%, 0.389 23%, 0.465 27%, 0.537 31%, 0.602 35%, " +
  "0.660 38%, 0.712 42%, 0.757 46%, 0.797 50%, 0.830 54%, 0.860 58%, 0.885 62%, 0.907 65%, 0.925 69%, 0.942 73%, " +
  "0.955 77%, 0.966 81%, 0.975 85%, 0.984 88%, 0.990 92%, 0.995 96%, 1 100%)";

/** The settle's curve: the spring where the engine takes `linear()`, else the app's `--ease-out`. */
export function settleEasing(): string {
  return typeof CSS !== "undefined" && typeof CSS.supports === "function" && CSS.supports("transition-timing-function", "linear(0, 1)")
    ? SPRING_EASING
    : "var(--ease-out)";
}

/** An open sheet, a full sheet holding the page and an open listing (WP-23, WP-26) each put a class on `body`. */
const BLOCKING_CLASSES = ["locked", "sheet-open", "listing-open"] as const;

/** Whether a sheet, a full sheet or a listing covers the page (a class on `body`). */
export function layerOpen(): boolean {
  return BLOCKING_CLASSES.some((name) => document.body.classList.contains(name));
}

/** The indicator's state, written to its `data-ptr` attribute; `PullToRefresh` styles the spinner from it. */
export type PullPhase = "idle" | "pulling" | "armed" | "refreshing";

/** Where the indicator stands: its offset, its turn in degrees, its scale and its opacity (by default shown past 4 px). */
export interface PullPose {
  px: number;
  rot?: number;
  scale?: number;
  opacity?: number;
}

/** The pose at a pull of `px`: the arrow turns and grows as the pull nears the trigger. */
export function pullPose(px: number): PullPose {
  const progress = Math.min(px / PULL_TRIGGER_PX, 1);
  return { px, rot: progress * 180, scale: 0.6 + 0.4 * progress };
}

const HIDDEN_POSE: PullPose = { px: 0, opacity: 0 };

/** Writes `pose` on the indicator with `transition`, or with none. */
export function applyPose(element: HTMLElement, { px, rot = 0, scale = 1, opacity = px > 4 ? 1 : 0 }: PullPose, transition: string | null): void {
  element.style.transition = transition ?? "none";
  element.style.transform = `translate(-50%, ${px - REST_OFFSET_PX}px) rotate(${rot}deg) scale(${scale})`;
  element.style.opacity = String(opacity);
}

/** The indicator's current turn, read from its inline transform: the spinner goes on from where the arrow was let go. */
function readRotation(element: HTMLElement): number {
  return Number(/rotate\(([-\d.]+)deg\)/.exec(element.style.transform)?.[1] ?? 0);
}

/**
 * Whether an address takes the pull (BR-APP-058, D-SH-5): a root tab other than the map and settings, with no layer
 * parameter open over it — `parentOf` of a root tab is not `null` only then.
 */
export function pullAllowedAt(pathname: string, searchParams: URLSearchParams): boolean {
  const { route } = matchRoute(pathname);
  return isRootTab(pathname) && route !== "map" && route !== "settings" && parentOf(pathname, searchParams) === null;
}

/**
 * Whether a tap on the active tab may refresh the address (WP-90, BR-APP-123): the rule of `pullAllowedAt` without
 * its settings exclusion — a root tab other than the map, with no layer parameter over it. «Мои объявления» is a
 * pushed screen, not a root tab. The tab bar adds the scroll and the body classes at the tap.
 */
export function kickAllowedAt(pathname: string, searchParams: URLSearchParams): boolean {
  return isRootTab(pathname) && matchRoute(pathname).route !== "map" && parentOf(pathname, searchParams) === null;
}

/**
 * Pull-to-refresh on the window (WP-23, SCR-010; the motion of legacy release `index-BWBs2Kjq`, WP-90): `indicator`
 * follows a downward pull at the top of the page and spins while the handler that the page registered for its address
 * (`registerRefresh` of `lib/ui/shellState.ts`) runs. Nothing is attached without a handler for the address; a handler
 * that registers late attaches the listeners then (`useRefreshHandler`), and the one called is the address's handler
 * at that moment, so a page that registers a new function does not interrupt a pull.
 *
 * The touch listeners need the address to allow the pull (`pullAllowedAt`). A pull starts on a one-finger touch at
 * `scrollY = 0` while `body` has none of the classes of an open sheet or listing. The indicator follows at half the
 * finger's distance, at most 110 px, in the pose of `pullPose` (turning up to 180° and growing from 0.6 to 1); at
 * 72 px the pull arms with one light impact (TMA-025), below it disarms, and arming again plays again. Released short
 * of the trigger, the indicator goes back to rest in `PULL_SETTLE_MS` on the spring (`settleEasing`), keeping its turn
 * and scale. A second finger, or a pull that turns back into an upward scroll, resets it without refreshing; pulls
 * during a refresh are ignored. `touchcancel` ends a pull as a release does, as in legacy. The browser sends a touch's
 * moves and release to the element it started on even after that element leaves the page (a card photo that fails to
 * load is replaced by its placeholder under the finger), and from there they no longer reach `window`; so a pull also
 * listens on that element until it ends, and an event that reaches both is handled once.
 *
 * Released past the trigger, the indicator settles to the spinner position from the arrow's angle in `PULL_SETTLE_MS`,
 * the spinner turns, and the handler starts two animation frames later, so the settle begins before the list's heavy
 * render. The spinner holds while the handler runs and at least `PULL_SETTLE_MS + PULL_MIN_SPIN_MS` from the release,
 * then shrinks out in `PULL_EXIT_MS`; a rejection is reported and ends the same way.
 *
 * A kick (`kickRefresh()`, a tap on the active tab, WP-90) is listened to whenever a handler is registered, even where
 * the pull is not allowed («Настройки», legacy `kickAlways`): the indicator comes in from under the top bar, small and
 * transparent, and spins as after a released pull. A kick during a refresh is ignored.
 *
 * The listeners are passive and never cancel the scroll (D-SH-5): Telegram's own vertical swipe is off (TMA-015). They
 * live in an effect, so a hidden route (`preserving-ui-state.md`) and a change of address remove them, and a refresh
 * cut short puts the indicator away; its pose and transition are written on its own element only. A handler still
 * running when the effect re-runs (the address changed under it) is remembered outside the effect, so no pull or kick
 * starts a second one beside it, and a pull cut short in its two frames calls none. Under
 * `prefers-reduced-motion` motion.css drops the transitions; in lite graphics the motion plays, as in legacy.
 */
export function usePullToRefresh(indicator: RefObject<HTMLElement | null>): void {
  const searchParams = useSearchParams();
  const path = usePathname();
  const registered = useRefreshHandler(path) !== undefined;
  const pullable = registered && pullAllowedAt(path, new URLSearchParams(searchParams?.toString() ?? ""));
  /** A refresh handler is running: it outlives an effect cut short by a change of address. */
  const running = useRef(false);

  useEffect(() => {
    const element = indicator.current;
    if (!element || !registered) {
      return undefined;
    }

    /** `clientY` where the pull started; `null` while no pull is followed. */
    let startY: number | null = null;
    let pull = 0;
    let armed = false;
    let refreshing = false;
    let disposed = false;
    /** The element the pull's finger went down on, listened to until the pull ends. */
    let touchTarget: GlobalEventHandlers | null = null;
    /** The touch event handled last: one that reaches both `touchTarget` and `window` is handled once. */
    let handled: Event | null = null;
    const timers = new Set<ReturnType<typeof setTimeout>>();
    const frames = new Set<number>();

    const settle = () => `transform ${PULL_SETTLE_MS}ms ${settleEasing()}, opacity ${Math.round(PULL_SETTLE_MS * 0.6)}ms ease`;
    const exit = `transform ${PULL_EXIT_MS}ms ease, opacity ${PULL_EXIT_MS}ms ease`;
    const sleep = (ms: number) =>
      disposed
        ? Promise.resolve()
        : new Promise<void>((resolve) => {
            const timer = setTimeout(() => {
              timers.delete(timer);
              resolve();
            }, ms);
            timers.add(timer);
          });
    const nextFrame = () =>
      new Promise<void>((resolve) => {
        const frame = requestAnimationFrame(() => {
          frames.delete(frame);
          resolve();
        });
        frames.add(frame);
      });
    const underTopBar = () => {
      // The indicator comes out from under the top bar, whatever its height is now.
      element.style.top = `${document.querySelector("[data-topbar]")?.getBoundingClientRect().bottom ?? 0}px`;
    };

    const spin = async (rot: number) => {
      refreshing = true;
      const startedAt = Date.now();
      element.dataset.ptr = "refreshing";
      applyPose(element, { px: PULL_SPINNER_PX, rot }, settle());
      await nextFrame();
      await nextFrame();
      if (disposed) {
        return;
      }
      running.current = true;
      try {
        await refreshHandlerFor(path)?.();
      } catch (error) {
        reportError(error, { kind: "rejection", source: "pull-to-refresh" });
      } finally {
        running.current = false;
      }
      await sleep(Math.max(0, PULL_SETTLE_MS + PULL_MIN_SPIN_MS - (Date.now() - startedAt)));
      if (disposed) {
        return;
      }
      applyPose(element, { px: PULL_SPINNER_PX - 8, rot, scale: 0.5, opacity: 0 }, exit);
      await sleep(PULL_EXIT_MS);
      if (disposed) {
        return;
      }
      element.dataset.ptr = "idle";
      applyPose(element, HIDDEN_POSE, null);
      refreshing = false;
    };

    const onKick = () => {
      if (refreshing || running.current) {
        return;
      }
      startY = null;
      underTopBar();
      applyPose(element, { px: PULL_SPINNER_PX - 24, scale: 0.5, opacity: 0 }, null);
      // A forced layout, so the start pose is in place before the settle's transition.
      void element.offsetWidth;
      void spin(0);
    };

    const reset = () => {
      follow(null);
      startY = null;
      pull = 0;
      armed = false;
      element.dataset.ptr = "idle";
      applyPose(element, HIDDEN_POSE, settle());
    };

    const onTouchStart = (event: TouchEvent) => {
      if (refreshing || running.current) {
        return;
      }
      if (event.touches.length !== 1) {
        if (startY !== null) {
          reset();
        }
        return;
      }
      if (window.scrollY > 0 || layerOpen()) {
        return;
      }
      startY = event.touches[0].clientY;
      pull = 0;
      armed = false;
      follow(event.target);
      underTopBar();
    };

    const onTouchMove = (event: TouchEvent) => {
      if (startY === null || event === handled) {
        return;
      }
      handled = event;
      if (event.touches.length !== 1) {
        reset();
        return;
      }
      const dy = event.touches[0].clientY - startY;
      if (dy <= 0 || window.scrollY > 0) {
        // The pull turned into a scroll: back to rest, and a release now refreshes nothing.
        if (pull > 0) {
          element.dataset.ptr = "idle";
          applyPose(element, HIDDEN_POSE, null);
        }
        pull = 0;
        armed = false;
        return;
      }
      pull = Math.min(PULL_MAX_PX, dy * PULL_RATIO);
      if (pull >= PULL_TRIGGER_PX && !armed) {
        armed = true;
        tg.haptic.impact();
      } else if (pull < PULL_TRIGGER_PX) {
        armed = false;
      }
      element.dataset.ptr = armed ? "armed" : "pulling";
      applyPose(element, pullPose(pull), null);
    };

    const onTouchEnd = (event: TouchEvent) => {
      if (startY === null || event === handled) {
        return;
      }
      handled = event;
      follow(null);
      startY = null;
      if (armed) {
        armed = false;
        void spin(readRotation(element));
        return;
      }
      // Short of the trigger: back to rest, keeping the turn and the scale.
      element.dataset.ptr = "idle";
      applyPose(element, { ...pullPose(pull), px: 0, opacity: 0 }, settle());
      pull = 0;
    };

    /** Moves the move, release and cancel listeners of a pull to `target`, or takes them off with `null`. */
    const follow = (target: EventTarget | null) => {
      touchTarget?.removeEventListener("touchmove", onTouchMove);
      touchTarget?.removeEventListener("touchend", onTouchEnd);
      touchTarget?.removeEventListener("touchcancel", onTouchEnd);
      // `window` has its own listeners: adding the same ones again would be a no-op, and taking them off would end them.
      touchTarget = target instanceof HTMLElement || target instanceof SVGElement ? target : null;
      touchTarget?.addEventListener("touchmove", onTouchMove, { passive: true });
      touchTarget?.addEventListener("touchend", onTouchEnd, { passive: true });
      touchTarget?.addEventListener("touchcancel", onTouchEnd, { passive: true });
    };

    const stopKick = onRefreshKick(onKick);
    if (pullable) {
      window.addEventListener("touchstart", onTouchStart, { passive: true });
      window.addEventListener("touchmove", onTouchMove, { passive: true });
      window.addEventListener("touchend", onTouchEnd, { passive: true });
      window.addEventListener("touchcancel", onTouchEnd, { passive: true });
    }
    return () => {
      disposed = true;
      stopKick();
      follow(null);
      for (const timer of timers) {
        clearTimeout(timer);
      }
      for (const frame of frames) {
        cancelAnimationFrame(frame);
      }
      if (pullable) {
        window.removeEventListener("touchstart", onTouchStart);
        window.removeEventListener("touchmove", onTouchMove);
        window.removeEventListener("touchend", onTouchEnd);
        window.removeEventListener("touchcancel", onTouchEnd);
      }
      element.dataset.ptr = "idle";
      applyPose(element, HIDDEN_POSE, null);
    };
  }, [indicator, registered, pullable, path]);
}
