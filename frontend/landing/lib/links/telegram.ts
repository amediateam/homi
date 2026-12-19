import { encodeLaunchFilter, type LaunchFilter } from "@homi/search";

import { isVisitId } from "../analytics/visit";
import { devFlags } from "../flags";
import { canonicalDistrict } from "../landing/districts";

const MAX_START_LENGTH = 59;
const MAX_TAG_LENGTH = 40;

/** Read the raw tag once and pass it to a link builder for normalization. */
export function readSourceTag(query: Pick<URLSearchParams, "get">): string {
  return query.get("s") || query.get("utm_source") || "";
}

function normalizeTag(value: string): string {
  if (typeof value !== "string") return "";
  const tag = value.toLowerCase()
    .replace(/[^a-z0-9_-]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .replace(/-{2,}/g, "-")
    .slice(0, MAX_TAG_LENGTH)
    .replace(/-+$/, "");
  return /[0-9]{9}/.test(tag.replace(/[-_]/g, "")) ? "" : tag;
}

/** Keep the original case for analytics only if the bot would accept the whole tag unchanged apart from case. */
export function isSourceTag(value: string): boolean {
  return /^[a-z0-9_-]+$/i.test(value) && normalizeTag(value) === value.toLowerCase();
}

/** Link builders take the username already validated by the landing brand. */
export function botStartUrl(botUsername: string, tag = "", visit?: string): string {
  const cleanTag = normalizeTag(tag);
  const suffix = isVisitId(visit) ? `--v${visit}` : "";
  const payload = `s_web${cleanTag ? `_${cleanTag}` : ""}${suffix}`;
  const start = payload.length <= MAX_START_LENGTH ? payload : `s_web${suffix}`;
  return `https://t.me/${botUsername}?start=${start}`;
}

export function listingUrl(botUsername: string, number: number): string | null {
  if (!Number.isSafeInteger(number) || number <= 0) return null;
  return `https://t.me/${botUsername}?startapp=l_${number}-web`;
}

// Both entry points match owner_new exactly. Neither accepts a source or visit suffix.
export function ownerAppUrl(botUsername: string): string {
  return `https://t.me/${botUsername}?startapp=owner_new`;
}

export function ownerBotUrl(botUsername: string): string {
  return `https://t.me/${botUsername}?start=owner_new`;
}

export function supportUrl(username: string): string {
  return `https://t.me/${username}`;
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
