"use client";

import type { ShownStep } from "../../../lib/motion/scene";
import { useStory } from "./StoryStage";

/** «Как приложение» (LND-007): the list follows the scene, and a step shows its screen on the phone. */
export function Steps({ title, steps }: {
  title: string;
  steps: readonly { id: ShownStep; name: string; text: string }[];
}) {
  const { scene, plays, showStep } = useStory();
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
              onClick={() => showStep(id)}
            >
              {scene?.step === id && <span key={plays} className="step-bar" />}
              <span className="step-name">{name}</span>
              <span className="step-text">{text}</span>
            </button>
          </li>
        ))}
      </ol>
    </div>
  );
}
