"use client";

import { createContext, type ReactNode, use, useEffect, useRef, useState } from "react";

import type { Display } from "../../../lib/motion/display";
import { pushesAt, type Scene, sceneOfStep, type ShownStep } from "../../../lib/motion/scene";
import { followThemeColor } from "../../../lib/motion/themeColor";
import { followScroll, lockScrollOffset, stepScrollOffset, storyGeometry } from "../../../lib/motion/v1Scroll";
import { playShow } from "../../../lib/motion/v2Show";

type Story = {
  /** `null` until a display version has started: the phone then shows the feed, as the server drew it. */
  scene: Scene | null;
  pushes: number;
  showStep: (step: ShownStep) => void;
  scrollToLock: () => void;
};

const StoryContext = createContext<Story>({
  scene: null,
  pushes: 0,
  showStep: () => {},
  scrollToLock: () => {},
});

export const useStory = () => use(StoryContext);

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

  useEffect(() => {
    const story = root.current;
    if (!story) return;
    const onScene = (next: Scene) => setScene((shown) => sameScene(shown, next) ? shown : next);
    const { display, simple } = document.documentElement.dataset as { display?: Display; simple?: string };
    const unfollow = followThemeColor(story, darkColor);

    if (display === "v1") {
      const scrollTo = (offset: number) =>
        window.scrollTo({ top: window.scrollY + storyGeometry(story).top + offset, behavior: "smooth" });
      playFrom.current = (step) => scrollTo(stepScrollOffset(step, storyGeometry(story)));
      const stop = followScroll(story, ({ step, beat, lockPhase }) => {
        onScene({ step, beat });
        setPushes(step === "lock" ? pushesAt(lockPhase, pushTotal) : 0);
      });
      return () => {
        stop();
        unfollow();
      };
    }

    if (display === "v2") {
      const show = playShow(story, simple !== undefined, onScene);
      playFrom.current = show.playFrom;
      return () => {
        show.stop();
        unfollow();
      };
    }

    playFrom.current = (step) => onScene(sceneOfStep(step));
    return unfollow;
  }, [darkColor, pushTotal]);

  const story: Story = {
    scene,
    pushes,
    showStep: (step) => playFrom.current?.(step),
    scrollToLock: () => {
      if (!root.current) return;
      const geometry = storyGeometry(root.current);
      // The cue hides on the way. Losing a focused element would stop the smooth scroll, so the scene takes the focus.
      root.current.focus({ preventScroll: true });
      window.scrollTo({ top: window.scrollY + geometry.top + lockScrollOffset(geometry), behavior: "smooth" });
    },
  };

  return (
    <section ref={root} id="landing-story" className="story" tabIndex={-1} data-step={scene?.step} data-beat={scene?.beat}>
      <div className="story-timeline" data-story-timeline="" aria-hidden="true" />
      <div className="story-stage">
        <StoryContext value={story}>{children}</StoryContext>
      </div>
    </section>
  );
}
