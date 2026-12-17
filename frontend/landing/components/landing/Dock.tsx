"use client";

import { useLandingVisibility } from "./useLandingVisibility";
import { BotLink } from "../BotLink";

export function Dock({ botUsername, label }: { botUsername: string; label: string }) {
  // BR-LND-022: never over the phone. The first scene holds the hero button too, so its end covers both conditions.
  const storyPassed = useLandingVisibility("landing-story", "passed");
  const finalVisible = useLandingVisibility("landing-final-cta", "visible");
  const finalQrVisible = useLandingVisibility("landing-final-qr", "visible");

  return (
    <div className="landing-dock" hidden={!storyPassed || finalVisible || finalQrVisible}>
      <BotLink className="landing-cta" botUsername={botUsername} tagFromLocation>{label}</BotLink>
    </div>
  );
}
