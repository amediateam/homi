"use client";

import type { Locale } from "@homi/config";
import { useEffect, useState } from "react";

import { COUNT_MS, countAt } from "../../lib/landing/counter";
import { formatNumber } from "../../lib/landing/format";

type Props = { count: number; locale: Locale } & (
  | { animate: boolean; whenVisible?: never }
  | { whenVisible: string; animate?: never }
);

export function CountUp({ count, locale, animate, whenVisible }: Props) {
  const [value, setValue] = useState<number | null>(null);

  useEffect(() => {
    if (!animate && !whenVisible) return;

    const motion = whenVisible ? window.matchMedia?.("(prefers-reduced-motion: reduce)") : undefined;
    let frame: number | undefined;
    let observer: IntersectionObserver | undefined;

    function start() {
      const from = performance.now();
      function step(at: number) {
        const elapsed = motion?.matches ? COUNT_MS : at - from;
        setValue(countAt(count, elapsed));
        frame = elapsed < COUNT_MS ? requestAnimationFrame(step) : undefined;
      }
      frame = requestAnimationFrame(step);
    }

    if (whenVisible) {
      const target = document.getElementById(whenVisible);
      if (!target || typeof IntersectionObserver === "undefined") return;
      const once = new IntersectionObserver((entries) => {
        if (!entries.some((entry) => entry.isIntersecting)) return;
        once.disconnect();
        if (motion?.matches) return;
        setValue(0);
        start();
      });
      once.observe(target);
      observer = once;
    } else {
      start();
    }

    return () => {
      observer?.disconnect();
      if (frame !== undefined) cancelAnimationFrame(frame);
    };
  }, [animate, count, whenVisible]);

  if (whenVisible) return <span data-live-count="">{formatNumber(value ?? count, locale)}</span>;
  return <b>{formatNumber(animate ? value ?? 0 : count, locale)}</b>;
}
