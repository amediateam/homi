"use client";

import { useLandingVisibility } from "./useLandingVisibility";
import { BotLink } from "../BotLink";

export function Dock({ botUsername, label }: { botUsername: string; label: string }) {
  const heroPassed = useLandingVisibility("landing-hero-cta", "passed");
  const finalVisible = useLandingVisibility("landing-final-cta", "visible");
  const finalQrVisible = useLandingVisibility("landing-final-qr", "visible");

  return (
    <div className="landing-dock" hidden={!heroPassed || finalVisible || finalQrVisible}>
      <BotLink className="landing-cta" botUsername={botUsername} tagFromLocation>{label}</BotLink>
    </div>
  );
}
