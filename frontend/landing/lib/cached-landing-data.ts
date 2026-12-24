import "server-only";

import { locales, type Locale } from "@homi/config";
import { cacheLife } from "next/cache";
import { cache } from "react";

import type { LandingDeal } from "./landing-data";
import * as landingData from "./landing-data";
import { showcaseRows } from "./landing/showcase";
import { mediaOrigin } from "./security-headers";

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

/** Read the clock after the pins, inside LandingHome's explicit cache for rent and at route time for sale. */
export async function getShowcase(locale: Locale, deal: LandingDeal, forRender: "route" | "page" = "route") {
  const pins = await getPins(locale, deal, forRender);
  if (!pins) return null;
  return showcaseRows(pins, locale, deal, Date.now(), mediaOrigin(process.env.NEXT_PUBLIC_CDN_URL));
}

export async function getOwnerEnabled(locale: Locale) {
  "use cache";
  cacheLife("landing");
  return landingData.getOwnerEnabled(locale);
}

/** The privacy page needs both switches: one read instead of two. */
export async function getReferenceSwitches(locale: Locale) {
  "use cache";
  cacheLife("landing");
  return landingData.getReferenceSwitches(locale);
}

/** Share one view of the per-locale switches between the route and its metadata. */
export const getOwnerLocales = cache(async () => {
  const enabled = await Promise.all(locales.map((locale) => getOwnerEnabled(locale)));
  return locales.filter((_, index) => enabled[index]);
});
