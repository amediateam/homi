import "server-only";

import type { Locale } from "@homi/config";
import { cacheLife } from "next/cache";

import type { LandingDeal } from "./landing-data";
import * as landingData from "./landing-data";

export async function getLive(locale: Locale) {
  "use cache";
  cacheLife("landing");
  return landingData.getLive(locale);
}

/**
 * A failure is cached too, so that an outage does not turn every visitor into an API call, but only for seconds: it
 * must not hide the pins for a minute after the API is back. Next.js leaves an entry this short out of a prerender, so
 * the prerendered home uses the full profile even for a failed read.
 */
export async function getPins(locale: Locale, deal: LandingDeal, forRender: "route" | "page" = "route") {
  "use cache";
  const pins = await landingData.getPins(locale, deal);
  if (pins || forRender === "page") cacheLife("landing");
  else cacheLife({ stale: 0, revalidate: 10, expire: 60 });
  return pins;
}

export async function getOwnerEnabled(locale: Locale) {
  "use cache";
  cacheLife("landing");
  return landingData.getOwnerEnabled(locale);
}
