"use client";

import { useEffect } from "react";

import { schedulePostHog } from "@/lib/analytics/posthog";
import { getVisitId } from "@/lib/analytics/visit";

export function SiteAnalytics() {
  useEffect(() => schedulePostHog(getVisitId()), []);
  return null;
}
