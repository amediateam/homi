import { encodeLaunchFilter, type LaunchFilter } from "@homi/search";

import { isVisitId } from "../analytics/visit";
import { devFlags } from "../flags";
import { canonicalDistrict } from "../landing/districts";

const MAX_START_LENGTH = 59;
const MAX_TAG_LENGTH = 40;
const LISTING_LINK = /^https:\/\/t\.me\/[A-Za-z][A-Za-z0-9_]{4,31}\?startapp=l_[1-9][0-9]{0,18}-web$/;

/** Read the raw tag once and pass it to a link builder for normalization. */
export function readSourceTag(query: Pick<URLSearchParams, "get">): string {
  return query.get("s") || query.get("utm_source") || "";
}

function normalizeTag(value: string): string {
  if (typeof value !== "string") return "";
  const tag = value.toLowerCase().replace(/[^a-z0-9_-]+/g, "-").replace(/^-+|-+$/g, "").slice(0, MAX_TAG_LENGTH);
  return /[0-9]{9}/.test(tag.replace(/[-_]/g, "")) ? "" : tag;
}

/** Link builders take the username already validated by the landing brand. */
export function botStartUrl(botUsername: string, tag = "", visit?: string): string {
  const cleanTag = normalizeTag(tag);
  const suffix = isVisitId(visit) ? `--v${visit}` : "";
  const payload = `s_web${cleanTag ? `_${cleanTag}` : ""}${suffix}`;
  const start = payload.length <= MAX_START_LENGTH ? payload : `s_web${suffix}`;
  return `https://t.me/${botUsername}?start=${start}`;
}

export function listingUrl(link: string | null | undefined): string | null {
  return typeof link === "string" && LISTING_LINK.test(link) ? link : null;
}

export function qrUrl(botUsername: string): string {
  return devFlags.dev040AttributedQr ? botStartUrl(botUsername, "qr") : `https://t.me/${botUsername}`;
}

type ShowcaseFilter = Omit<LaunchFilter, "city" | "source">;

export function showcaseUrl(botUsername: string, filter: ShowcaseFilter, tag?: string): string {
  const fallback = botStartUrl(botUsername, tag);
  try {
    const { deal, district, rooms, priceMax, ownersOnly } = filter;
    const code = district === undefined ? undefined : canonicalDistrict(district);
    if (code === null) return fallback;
    const payload = encodeLaunchFilter({
      deal,
      city: "tashkent",
      district: code,
      rooms,
      priceMax,
      ownersOnly,
      source: "web",
    });
    return `https://t.me/${botUsername}?startapp=${payload}`;
  } catch {
    return fallback;
  }
}
