"use client";

import type { ShownStep } from "../../../lib/motion/scene";
import { useStory } from "./StoryStage";

/** «Как приложение» (LND-007): the list follows the scene, and a step shows its screen on the phone. */
export function Steps({ title, tryIt, steps }: {
  title: string;
  /** «Попробуйте сами» (LND-010), shown while the map is live; narrow screens have room for the short text only. */
  tryIt: { title: string; text: string; short: string };
  steps: readonly { id: ShownStep; name: string; text: string }[];
}) {
  const { scene, live, plays, showStep, phone: { view } } = useStory();
  const showHint = live && view.tab === "search" && view.map && !view.sheet;
  const current = scene?.step === "filters" || scene?.step === "map" ? scene.step : "feed";

  return (
    <div className="steps">
      <h2 className="steps-title">{title}</h2>
      <ol className="steps-list">
        {steps.map(({ id, name, text }) => (
          <li key={id}>
            <button
              type="button"
              className="step"
              data-step-id={id}
              aria-current={id === current ? "step" : undefined}
              onClick={(event) => showStep(id, event.currentTarget)}
            >
              {scene?.step === id && <span key={plays} className="step-bar" />}
              <span className="step-name">{name}</span>
              <span className="step-text">{text}</span>
            </button>
          </li>
        ))}
      </ol>
      <p className="steps-try" data-shown={showHint || undefined}>
        <span className="steps-try-long"><b>{tryIt.title}</b> {tryIt.text}</span>
        <span className="steps-try-short">{tryIt.short}</span>
      </p>
    </div>
  );
}
