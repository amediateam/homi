"use client";

import { useStory } from "./StoryStage";

/** «Листайте дальше» (LND-010): shown on the finished map of v1, leads into the lock phase. */
export function ScrollCue({ label }: { label: string }) {
  const { scene, scrollToLock } = useStory();
  return (
    <button type="button" className="story-cue" hidden={scene?.step !== "map" || scene.beat === 0} onClick={scrollToLock}>
      {label}
    </button>
  );
}
