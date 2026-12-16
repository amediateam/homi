"use client";

import { useEffect, useState } from "react";

export function useLandingVisibility(id: string, rule: "passed" | "visible" | "half"): boolean {
  const [matches, setMatches] = useState(false);

  useEffect(() => {
    const target = document.getElementById(id);
    if (!target || typeof IntersectionObserver === "undefined") return;
    const observer = new IntersectionObserver(([entry]) => {
      if (rule === "passed") {
        setMatches(!entry.isIntersecting && entry.boundingClientRect.bottom < 0);
      } else {
        setMatches(entry.isIntersecting && (rule !== "half" || entry.intersectionRatio >= 0.5));
      }
    }, { threshold: rule === "half" ? 0.5 : 0 });
    observer.observe(target);
    return () => observer.disconnect();
  }, [id, rule]);

  return matches;
}
