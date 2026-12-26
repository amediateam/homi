import type { Locale } from "@homi/config";

import { formatNumber } from "./format";

/** The phone's words reach these rules as a translate function, so the server and the browser share them. */
export type Words = (key: string, values?: Record<string, string | number>) => string;

const MINUS = "−";

export type MarketMark = { text: string; kind: "good" | "high" | "plain" };

/** BR-LND-012. A push leaves the mark out for `same`; a card and the map show «≈ рынок». */
export function marketMark(tone: string | null, deltaPct: number | null, words: Words): MarketMark | null {
  if (tone === null) return null;
  if (tone === "same" || tone === "mixed") return { text: words("marketSame"), kind: "plain" };
  if (deltaPct === null) return null;
  const delta = `${deltaPct < 0 ? MINUS : "+"}${Math.abs(Math.round(deltaPct))}%`;
  return { text: words("marketDelta", { delta }), kind: tone === "good" || tone === "high" ? tone : "plain" };
}

/** Below the market comes before the owner (BR-LND-012). */
export function cardTag(flat: { tone: string | null; is_owner: boolean | null }, words: Words): string | null {
  if (flat.tone === "good") return words("belowMarket");
  return flat.is_owner === true ? words("owner") : null;
}

/** BR-LND-013: four rooms and more share one title. */
export function flatTitle(rooms: number, words: Words): string {
  return words("flat", { n: Math.min(rooms, 4) });
}

export function flatFacts(
  flat: { rooms: number; area: number | null; floor: number | null; floors_total: number | null },
  locale: Locale,
  words: Words,
): string {
  const facts = [flatTitle(flat.rooms, words)];
  if (flat.area !== null) facts.push(words("area", { area: formatNumber(flat.area, locale) }));
  if (flat.floor !== null) {
    facts.push(flat.floors_total === null
      ? words("floor", { floor: flat.floor })
      : words("floorOf", { floor: flat.floor, total: flat.floors_total }));
  }
  return facts.join(" · ");
}

/** BR-LND-015: the radar line and the number on the sheet's button. A zero says nothing: the plain button, no line. */
export function sheetFooter(counts: { count: number; per_day: number }, locale: Locale, words: Words) {
  const week = Math.round(counts.per_day * 7);
  const flow = week === 0 ? null : words("flowWeek", { n: formatNumber(week, locale) });
  return {
    radar: counts.per_day >= 1 ? words("flowDay", { n: formatNumber(Math.round(counts.per_day), locale) }) : flow,
    show: counts.count === 0 ? words("show") : words("showN", { n: formatNumber(counts.count, locale) }),
  };
}
