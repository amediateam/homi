import { displayTimeZone, type Locale } from "@homi/config";
import type { SourceDriver } from "@homi/types";
import { createTranslator } from "next-intl";

import type { LandingDeal, LandingLiveData, LandingPinsData } from "../landing-data";
import { botStartUrl, showcaseUrl } from "../links/telegram";
import { canonicalDistrict, type TashkentDistrict } from "./districts";
import { formatAge, formatMoney } from "./format";
import { cardTag, flatFacts } from "./market";
import { phoneMessages } from "./phoneMessages";

export const budgets: Record<LandingDeal, readonly number[]> = {
  rent: [300, 500, 700, 1000, 1500],
  sale: [50_000, 80_000, 100_000, 150_000, 250_000],
};

/** The plain GET form accepts the same choices as the interactive form. Only the configured bot can be a target. */
export function searchRedirect(bot: string, query: URLSearchParams): string {
  const deal = query.get("deal");
  const rooms = query.get("rooms");
  const max = query.get("max");
  const owners = query.get("owners");
  if ((deal !== "rent" && deal !== "sale") || (rooms && !/^[1-4]$/.test(rooms))
    || (max && !budgets[deal].some((value) => String(value) === max)) || (owners && owners !== "1")) {
    return botStartUrl(bot);
  }
  return showcaseUrl(bot, {
    deal, district: query.get("d") || undefined, rooms: rooms ? Number(rooms) : undefined,
    priceMax: max ? Number(max) : undefined, ownersOnly: owners === "1",
  });
}

export type DistrictCounts = Partial<Record<TashkentDistrict, number>>;

/** The live reader has already combined aliases and dropped unknown codes. Zero is unlabelled too. */
export function districtCounts(rows: LandingLiveData["showcase"]["rent"] = []): DistrictCounts {
  return Object.fromEntries(rows.filter(({ count }) => count > 0).map(({ district_code, count }) => [district_code, count]));
}

export type ShowcaseCard = {
  number: number;
  photo: string;
  tag: string | null;
  price: string;
  period: string;
  facts: string;
  place: string;
  age: string | null;
};
export type ShowcaseRows = { source: SourceDriver; cards: ShowcaseCard[] };

/** Both server renders use the pins' own clock (LB-LND-018). Only text, a listing number and a permitted photo leave. */
export function showcaseRows(
  answer: { source: SourceDriver; data: LandingPinsData },
  locale: Locale,
  deal: LandingDeal,
  renderedAt: number,
  media: string | undefined,
): ShowcaseRows {
  const { source, data } = answer;
  if (!media) return { source, cards: [] };
  const fresh = data.pins
    .filter((pin): pin is typeof pin & { photo_url: string } =>
      pin.photo_url !== null && URL.parse(pin.photo_url)?.origin === media)
    .sort((a, b) => a.age_min - b.age_min)
    .slice(0, 10);
  if (!fresh.length) return { source, cards: [] };

  const { phone, district } = phoneMessages(locale);
  const messages: Record<string, string> = { ...phone, flat: phone.roomsShort };
  const words = createTranslator({ locale, messages, timeZone: displayTimeZone });
  const ages = { now: "ageNow", minute: "ageMinute", hour: "ageHour", day: "ageDay" };
  const elapsed = Math.max(0, Math.floor((renderedAt - Date.parse(data.generated_at)) / 60_000));
  const cards = fresh.map((pin) => {
    const code = pin.district?.code && canonicalDistrict(pin.district.code);
    return {
      number: pin.number,
      photo: pin.photo_url,
      tag: cardTag(pin, words),
      price: formatMoney(pin.price_usd, locale),
      period: deal === "rent" ? words("perMonth") : "",
      facts: flatFacts(pin, locale, words),
      place: code ? district[code] : pin.district?.name ?? "",
      age: formatAge(0, (pin.age_min + elapsed) * 60_000, (unit, values) => words(ages[unit], values)),
    };
  });
  return { source, cards };
}
