"use client";

import Image from "next/image";
import { useState } from "react";

import type { QrLink } from "./FinalBlock";
import { useLandingVisibility } from "./useLandingVisibility";

export function FloatingQr({ qr, label, title, closeLabel }: {
  qr: QrLink;
  label: string;
  title: string;
  closeLabel: string;
}) {
  const [dismissed, setDismissed] = useState(false);
  const heroPassed = useLandingVisibility("landing-hero-scene", "passed");
  const finalVisible = useLandingVisibility("landing-final", "half");

  return (
    <aside aria-label={label} className="landing-floating-qr" hidden={dismissed || !heroPassed || finalVisible}>
      <button type="button" className="landing-qr-close" aria-label={closeLabel} onClick={() => setDismissed(true)}>
        ×
      </button>
      <a href={qr.href} aria-label={label}>
        <Image src={qr.src} width={92} height={92} alt="" unoptimized />
        <span>{title}</span>
      </a>
    </aside>
  );
}
