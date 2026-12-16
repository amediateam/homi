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

export async function getPins(locale: Locale, deal: LandingDeal) {
  "use cache";
  cacheLife("landing");
  return landingData.getPins(locale, deal);
}

export async function getOwnerEnabled(locale: Locale) {
  "use cache";
  cacheLife("landing");
  return landingData.getOwnerEnabled(locale);
}
