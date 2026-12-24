import type { Locale } from "@homi/config";

import { brand } from "@/lib/brand";

/**
 * The only place a Telegram link is built (TMA-013). A builder answers `null` when a part is missing or invalid, and
 * the caller hides its button.
 */

const USERNAME = /^[A-Za-z0-9_]{4,32}$/;
const PAYLOAD = /^[A-Za-z0-9_-]{1,64}$/;

const isUsername = (value: string): boolean => USERNAME.test(value);
const isPositive = (value: number): boolean => Number.isSafeInteger(value) && value > 0;

function bot(): string | null {
  return isUsername(brand.botUsername) ? `https://t.me/${brand.botUsername}` : null;
}

export function botUrl(): string | null {
  return bot();
}

/** `?start=<payload>`; without a payload the bare `?start` (the bot's start button). */
export function botStartUrl(payload?: string): string | null {
  const base = bot();
  if (base === null) {
    return null;
  }
  if (payload === undefined) {
    return `${base}?start`;
  }
  return PAYLOAD.test(payload) ? `${base}?start=${payload}` : null;
}

/** The listing inside the Mini App: `?startapp=l_<number>` (the share fallback text). */
export function botStartAppUrl(number: number): string | null {
  const base = bot();
  return base !== null && isPositive(number) ? `${base}?startapp=l_${number}` : null;
}

/**
 * «Перейти в бота» of the no-access screen: `?start=s_<source>[--l<number>]`. The source `seo` carries the interface
 * language — `seo_en` in `en`, `seo_uz` in `uz`, `seo` in `ru` — so the bot can tell the SEO pages apart (BR-API-194,
 * legacy since `index-CIa0Ldj2.js`); other sources are passed as they are.
 */
export function noAccessStartUrl(source: string, number?: number, locale?: Locale): string | null {
  if (number !== undefined && !isPositive(number)) {
    return null;
  }
  const tagged = source === "seo" && (locale === "en" || locale === "uz") ? `seo_${locale}` : source;
  return botStartUrl(`s_${tagged}${number !== undefined ? `--l${number}` : ""}`);
}

/**
 * The support chat. A bot's username always ends in "bot" and a bot takes the listing as its start parameter; an
 * ordinary account ignores that one, so there the listing's number stands as the draft of the first message.
 */
export function supportUrl(username: string, number?: number): string | null {
  if (!isUsername(username) || (number !== undefined && !isPositive(number))) {
    return null;
  }
  if (number === undefined) {
    return `https://t.me/${username}`;
  }
  return /bot$/i.test(username)
    ? `https://t.me/${username}?start=l_${number}`
    : `https://t.me/${username}?text=${encodeURIComponent(`№ ${number}`)}`;
}

export function channelPostUrl(channel: string, post: number): string | null {
  return isUsername(channel) && isPositive(post) && post < 1e12 ? `https://t.me/${channel}/${post}` : null;
}
