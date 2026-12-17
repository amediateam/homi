"use client";

import { createContext, type FocusEvent, type ReactNode, use, useEffect, useRef, useState } from "react";

import type { Display } from "../../../lib/motion/display";
import { pushesAt, type Scene, sceneOfStep, type ShownStep } from "../../../lib/motion/scene";
import { followThemeColor } from "../../../lib/motion/themeColor";
import { followScroll, lockScrollOffset, stepScrollOffset, storyGeometry } from "../../../lib/motion/v1Scroll";
import { playShow } from "../../../lib/motion/v2Show";

type Story = {
  /** `null` until a display version has started: the phone then shows the feed, as the server drew it. */
  scene: Scene | null;
  pushes: number;
  /** Counts the steps the visitor has chosen, so that a step chosen again starts its bar again. */
  plays: number;
  showStep: (step: ShownStep) => void;
  scrollToLock: () => void;
};

const StoryContext = createContext<Story>({
  scene: null,
  pushes: 0,
  plays: 0,
  showStep: () => {},
  scrollToLock: () => {},
});

export const useStory = () => use(StoryContext);

/** v1 keeps its faded layers for screen readers and the Tab key; this tells whether one can be seen. */
function isFaded(element: Element, root: Element): boolean {
  let opacity = 1;
  for (let node: Element | null = element; node && node !== root; node = node.parentElement) {
    opacity *= Number(getComputedStyle(node).opacity);
  }
  return opacity < 0.5;
}

const sameScene = (a: Scene | null, b: Scene) => a?.step === b.step && a.beat === b.beat;

export function StoryStage({ darkColor, pushTotal, children }: {
  darkColor: string;
  pushTotal: number;
  children: ReactNode;
}) {
  const root = useRef<HTMLElement>(null);
  const playFrom = useRef<(step: ShownStep) => void>(undefined);
  const [scene, setScene] = useState<Scene | null>(null);
  const [pushes, setPushes] = useState(0);
  const [plays, setPlays] = useState(0);
  const [display, setDisplay] = useState<Display>();

  useEffect(() => {
    const story = root.current;
    if (!story) return;
    const onScene = (next: Scene) => setScene((shown) => sameScene(shown, next) ? shown : next);
    const html = document.documentElement;
    const { display, simple } = html.dataset as { display?: Display; simple?: string };
    const unfollow = followThemeColor(story.querySelector("[data-story-end]")!, darkColor);

    if (display === "v1") {
      const scrollTo = (offset: number) =>
        window.scrollTo({ top: window.scrollY + storyGeometry(story).top + offset, behavior: "smooth" });
      playFrom.current = (step) => scrollTo(stepScrollOffset(step, storyGeometry(story)));
      const stop = followScroll(story, ({ step, beat, lockPhase }) => {
        onScene({ step, beat });
        setPushes(step === "lock" ? pushesAt(lockPhase, pushTotal) : 0);
      });
      // Zooming in, or a window made small: the version was chosen for another height.
      const short = window.matchMedia("(max-height: 499px)");
      const toStatic = () => {
        html.dataset.display = "static";
        setDisplay("static");
      };
      short.addEventListener("change", toStatic);
      return () => {
        short.removeEventListener("change", toStatic);
        stop();
        unfollow();
      };
    }

    if (display === "v2") {
      const show = playShow(story, {
        simple: simple !== undefined,
        forced: new URLSearchParams(window.location.search).get("anim") === "on",
      }, onScene);
      playFrom.current = show.playFrom;
      return () => {
        show.stop();
        unfollow();
      };
    }

    playFrom.current = (step) => onScene(sceneOfStep(step));
    return unfollow;
  }, [darkColor, pushTotal, display]);

  const story: Story = {
    scene,
    pushes,
    plays,
    showStep: (step) => {
      setPlays((count) => count + 1);
      playFrom.current?.(step);
    },
    scrollToLock: () => {
      if (!root.current) return;
      const geometry = storyGeometry(root.current);
      // The cue hides on the way. Losing a focused element would stop the smooth scroll, so the scene takes the focus.
      root.current.focus({ preventScroll: true });
      window.scrollTo({ top: window.scrollY + geometry.top + lockScrollOffset(geometry), behavior: "smooth" });
    },
  };

  /** The Tab key can reach a layer that the scroll has faded: show it. */
  function revealFocused({ target }: FocusEvent) {
    const section = root.current;
    if (!section || document.documentElement.dataset.display !== "v1" || target === section || !isFaded(target, section)) return;
    const step = target.closest<HTMLElement>("[data-step-id]")?.dataset.stepId as ShownStep | undefined;
    const geometry = storyGeometry(section);
    window.scrollTo({
      top: window.scrollY + geometry.top + (step ? stepScrollOffset(step, geometry) : 0),
      behavior: "instant",
    });
  }

  return (
    <section
      ref={root}
      id="landing-story"
      className="story"
      tabIndex={-1}
      data-step={scene?.step}
      data-beat={scene?.beat}
      onFocus={revealFocused}
    >
      <div className="story-rail" aria-hidden="true">
        <div className="story-timeline" data-story-timeline="" />
        <div className="story-end" data-story-end="" />
      </div>
      <div className="story-stage">
        <StoryContext value={story}>{children}</StoryContext>
      </div>
    </section>
  );
}
