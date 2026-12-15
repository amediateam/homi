import { defaultFilters } from "./defaults";
import { normalizeFilters } from "./normalize";
import { pickRooms } from "./rooms";
import type { SearchFilters } from "./types";

export interface LaunchFilter {
  deal: "rent" | "sale";
  city: string;
  district?: string;
  rooms?: number;
  priceMax?: number;
  ownersOnly?: boolean;
  source?: "web";
}

const MAX_LENGTH = 64;
const INVALID_CHAR = /[^A-Za-z0-9_-]/;
const CODE = "[a-z][a-z0-9_]{1,30}";
const CITY = new RegExp(`^c(${CODE})$`);
const DISTRICT = new RegExp(`^d(${CODE})$`);
const ROOMS = /^r([1-4])$/;
const PRICE = /^m([1-9][0-9]{0,6})$/;

/** Encodes a showcase search as a Telegram `startapp` parameter. Throws on fields outside the grammar. */
export function encodeLaunchFilter({ deal, city, district, rooms, priceMax, ownersOnly, source }: LaunchFilter): string {
  if (deal !== "rent" && deal !== "sale") throw new RangeError("Invalid launch deal");
  if (typeof city !== "string" || !CITY.test(`c${city}`)) throw new RangeError("Invalid launch city");
  if (district !== undefined && (typeof district !== "string" || !DISTRICT.test(`d${district}`))) throw new RangeError("Invalid launch district");
  if (rooms !== undefined && (typeof rooms !== "number" || !ROOMS.test(`r${rooms}`))) throw new RangeError("Invalid launch rooms");
  if (priceMax !== undefined && (typeof priceMax !== "number" || !PRICE.test(`m${priceMax}`))) throw new RangeError("Invalid launch price");
  if (ownersOnly !== undefined && typeof ownersOnly !== "boolean") throw new RangeError("Invalid launch owner filter");
  if (source !== undefined && source !== "web") throw new RangeError("Invalid launch source");

  const parts = [`f_${deal}`, `c${city}`];
  if (district !== undefined) parts.push(`d${district}`);
  if (rooms !== undefined) parts.push(`r${rooms}`);
  if (priceMax !== undefined) parts.push(`m${priceMax}`);
  if (ownersOnly) parts.push("o");
  if (source !== undefined) parts.push(source);
  const param = parts.join("-");
  if (param.length > MAX_LENGTH || INVALID_CHAR.test(param)) throw new RangeError("Invalid launch parameter");
  return param;
}

/** Reads the required fields, then the ordered prefix of valid optional fields. */
export function decodeLaunchFilter(param: string): LaunchFilter | null {
  if (param.length > MAX_LENGTH || INVALID_CHAR.test(param) || !param.startsWith("f_")) {
    return null;
  }
  const [deal, citySegment, ...segments] = param.slice(2).split("-");
  const city = CITY.exec(citySegment ?? "")?.[1];
  if ((deal !== "rent" && deal !== "sale") || city === undefined) {
    return null;
  }

  const take = (pattern: RegExp): string | undefined => {
    const match = pattern.exec(segments[0] ?? "");
    if (match !== null) segments.shift();
    return match?.[1];
  };
  const filter: LaunchFilter = { deal, city };
  const district = take(DISTRICT);
  if (district !== undefined) filter.district = district;
  const rooms = take(ROOMS);
  if (rooms !== undefined) filter.rooms = Number(rooms);
  const price = take(PRICE);
  if (price !== undefined) filter.priceMax = Number(price);
  if (segments[0] === "o") {
    filter.ownersOnly = true;
    segments.shift();
  }
  if (segments[0] === "web") filter.source = "web";
  return filter;
}

export function filtersFromLaunch(
  filter: LaunchFilter,
  city: { code: string; districts: readonly { code: string }[] } | null,
): SearchFilters | null {
  if (city?.code !== filter.city) {
    return null;
  }
  const defaults = defaultFilters(filter.deal === "rent" ? "rent_long" : "sale", city.code);
  const filters = filter.rooms === undefined ? defaults : pickRooms(defaults, filter.rooms);
  return normalizeFilters({
    ...filters,
    districts: filter.district !== undefined && city.districts.some(({ code }) => code === filter.district) ? [filter.district] : [],
    price_max: filter.priceMax ?? null,
    owner: filter.ownersOnly ? "owners" : defaults.owner,
  });
}
