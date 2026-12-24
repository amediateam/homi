import "server-only";

import { createApiClient, createTypedClient, type TypedClient } from "@homi/api-client";
import type { Locale } from "@homi/config";
import type { ApiSuccess, components, SourceDriver } from "@homi/types";

import { canonicalDistrict, type TashkentDistrict } from "./landing/districts";

type Schemas = components["schemas"];
type Live = Schemas["LandingLiveResource"];
type Latest = Omit<Schemas["LandingLatestResource"], "link">;
type Pins = Schemas["LandingPinsResource"];
type Pin = Omit<Schemas["LandingPinResource"], "link">;
type IncomingPin = Omit<Pin, "photo_url"> & { photo_url?: unknown };
type Median = Schemas["LandingMedianResource"];
type DistrictCount = Schemas["LandingShowcaseDistrictResource"];
type ApiDistrict = NonNullable<Pin["district"]>;
type District = { code: TashkentDistrict | null; name: string };

type WithCanonicalDistrict<T> = Omit<T, "district"> & { district: District | null };
type WithCanonicalCode<T> = Omit<T, "district_code"> & { district_code: TashkentDistrict };

export type LandingLiveData = Omit<Live, "latest" | "showcase"> & {
  latest: WithCanonicalDistrict<Latest>[];
  showcase: Record<LandingDeal, WithCanonicalCode<DistrictCount>[]>;
};
export type LandingPinsData = Omit<Pins, "pins" | "medians"> & {
  pins: WithCanonicalDistrict<Pin>[];
  medians: WithCanonicalCode<Median>[];
};
export type LandingDeal = "rent" | "sale";

type LandingResult<T> = { data: T; source: SourceDriver };
const TIMEOUT_MS = 3000;

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function isNumber(value: unknown): value is number {
  return typeof value === "number" && Number.isFinite(value);
}

function isCount(value: unknown): value is number {
  return typeof value === "number" && Number.isSafeInteger(value) && value >= 0;
}

function isNullableNumber(value: unknown): value is number | null {
  return value === null || isNumber(value);
}

function isNullableString(value: unknown): value is string | null {
  return value === null || typeof value === "string";
}

function isTimestamp(value: unknown): value is string {
  if (typeof value !== "string" || !Number.isFinite(Date.parse(value))) return false;
  const match = /^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/.exec(value);
  if (!match) return false;

  // Check the local calendar day independently of the timestamp's offset.
  const day = new Date(match[1]);
  return Number.isFinite(day.getTime()) && day.toISOString().slice(0, 10) === match[1];
}

function isPercentage(value: unknown): value is number {
  return isNumber(value) && value >= 0 && value <= 100;
}

const PUBLIC_TONES = new Set(["good", "high", "same", "mixed", "no_repair"]);

/** SEC-REQ-045: a label that casts doubt on a listing (`suspicious`) never reaches a public page. */
function publicTone(tone: string | null): string | null {
  return tone !== null && PUBLIC_TONES.has(tone) ? tone : null;
}

/** One decimal is about 25 m on the ground: enough for the map, and no finer than the page needs. */
function publicPercentage(value: number): number {
  return Math.round(value * 10) / 10;
}

function photoUrl(value: unknown): string | null {
  return typeof value === "string" && /^https:\/\/[^/\\?#\s]/i.test(value) && URL.canParse(value) ? value : null;
}

function isDistrict(value: unknown): value is ApiDistrict | null {
  return value === null || (isRecord(value) && typeof value.code === "string" && typeof value.name === "string");
}

function isLatest(value: unknown): value is Latest {
  return isRecord(value)
    && isNumber(value.number)
    && isNumber(value.rooms)
    && isNumber(value.price_usd)
    && isNullableNumber(value.delta_pct)
    && isNullableString(value.tone)
    && isDistrict(value.district)
    && isNullableNumber(value.area)
    && isTimestamp(value.seen_at);
}

function isSheetCount(value: unknown): boolean {
  return isRecord(value) && isCount(value.count) && isNumber(value.per_day);
}

function isDistrictCount(value: unknown): value is DistrictCount {
  return isRecord(value) && typeof value.district_code === "string" && isCount(value.count);
}

function isLive(value: unknown): value is Omit<Live, "latest"> & { latest: Latest[] } {
  return isRecord(value)
    && isTimestamp(value.now)
    && isTimestamp(value.generated_at)
    && isCount(value.day)
    && isCount(value.week)
    && Array.isArray(value.latest) && value.latest.every(isLatest)
    && isRecord(value.sheet) && isSheetCount(value.sheet.all) && isSheetCount(value.sheet.demo)
    && isRecord(value.showcase)
    && Array.isArray(value.showcase.rent) && value.showcase.rent.every(isDistrictCount)
    && Array.isArray(value.showcase.sale) && value.showcase.sale.every(isDistrictCount);
}

function isPin(value: unknown): value is IncomingPin {
  return isRecord(value)
    && isNumber(value.number)
    && isPercentage(value.x)
    && isPercentage(value.y)
    && isNumber(value.rooms)
    && isNumber(value.price_usd)
    && isNullableNumber(value.delta_pct)
    && isNullableString(value.tone)
    && isNullableNumber(value.area)
    && isNullableNumber(value.floor)
    && isNullableNumber(value.floors_total)
    && isDistrict(value.district)
    && isNullableString(value.point)
    && isNumber(value.age_min)
    && (value.is_owner === null || typeof value.is_owner === "boolean")
    && typeof value.in_all === "boolean"
    && typeof value.in_rooms === "boolean";
}

function isMedian(value: unknown): value is Median {
  return isRecord(value)
    && typeof value.district_code === "string"
    && isNumber(value.rooms)
    && isNumber(value.median_usd)
    && isCount(value.n);
}

function isPins(value: unknown): value is Omit<Pins, "pins"> & { pins: IncomingPin[] } {
  return isRecord(value)
    && isTimestamp(value.generated_at)
    && (value.bargains_week === null || isCount(value.bargains_week))
    && Array.isArray(value.pins) && value.pins.every(isPin)
    && Array.isArray(value.medians) && value.medians.every(isMedian);
}

function canonicalizeDistrict<T extends { district: ApiDistrict | null }>(
  row: T & { link?: unknown },
): WithCanonicalDistrict<T> {
  const { district } = row;
  const card = {
    ...row,
    district: district === null ? null : { ...district, code: canonicalDistrict(district.code) },
  };
  delete card.link;
  return card;
}

function canonicalizeRows<T extends { district_code: string }>(rows: readonly T[]): WithCanonicalCode<T>[] {
  return rows.flatMap((row) => {
    const code = canonicalDistrict(row.district_code);
    return code === null ? [] : [{ ...row, district_code: code }];
  });
}

function sumDistrictCounts(rows: readonly DistrictCount[]): WithCanonicalCode<DistrictCount>[] | null {
  const counts = new Map<TashkentDistrict, number>();
  for (const { district_code, count } of canonicalizeRows(rows)) {
    const total = (counts.get(district_code) ?? 0) + count;
    if (!Number.isSafeInteger(total)) return null;
    counts.set(district_code, total);
  }
  return Array.from(counts, ([district_code, count]) => ({ district_code, count }));
}

function keepLargestSamples(rows: readonly Median[]): WithCanonicalCode<Median>[] {
  const medians = new Map<string, WithCanonicalCode<Median>>();
  for (const row of canonicalizeRows(rows)) {
    const key = `${row.district_code}:${row.rooms}`;
    const current = medians.get(key);
    if (!current || row.n > current.n) medians.set(key, row);
  }
  return Array.from(medians.values());
}

async function read<T>(
  locale: Locale,
  request: (call: TypedClient["call"], signal: AbortSignal) => Promise<ApiSuccess<T>>,
): Promise<ApiSuccess<T> | null> {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), TIMEOUT_MS);
  try {
    const { call } = createTypedClient(createApiClient({
      baseUrl: process.env.API_URL || process.env.NEXT_PUBLIC_API_URL || "",
      getLocale: () => locale,
      fetch: (input, init) => fetch(input, { ...init, redirect: "error" }),
    }));
    const result = await request(call, controller.signal);
    return !controller.signal.aborted && result.success === true ? result : null;
  } catch {
    return null;
  } finally {
    clearTimeout(timeout);
  }
}

function isSource(value: unknown): value is SourceDriver {
  return value === "stub" || value === "legacy" || value === "native";
}

export async function getLive(locale: Locale): Promise<LandingResult<LandingLiveData> | null> {
  const response = await read(locale, (call, signal) => call("get", "/landing/live", { signal }));
  const source = response?.meta?.source;
  const data: unknown = response?.data;
  if (!isSource(source) || !isLive(data)) return null;
  const rent = sumDistrictCounts(data.showcase.rent);
  const sale = sumDistrictCounts(data.showcase.sale);
  if (!rent || !sale) return null;
  return {
    source,
    data: {
      ...data,
      latest: data.latest.map((card) => ({ ...canonicalizeDistrict(card), tone: publicTone(card.tone) })),
      showcase: { rent, sale },
    },
  };
}

export async function getPins(locale: Locale, deal: LandingDeal): Promise<LandingResult<LandingPinsData> | null> {
  const response = await read(locale, (call, signal) => call("get", "/landing/pins", { query: { deal }, signal }));
  const source = response?.meta?.source;
  const data: unknown = response?.data;
  if (!isSource(source) || !isPins(data)) return null;
  return {
    source,
    data: {
      ...data,
      pins: data.pins.map((pin) => ({
        ...canonicalizeDistrict(pin),
        x: publicPercentage(pin.x),
        y: publicPercentage(pin.y),
        tone: publicTone(pin.tone),
        photo_url: photoUrl(pin.photo_url),
      })),
      medians: keepLargestSamples(data.medians),
    },
  };
}

export type ReferenceSwitches = { ownerEnabled: boolean; metaAds: boolean };

/** The two switches of one `GET /reference`; both are off after any failure. */
export async function getReferenceSwitches(locale: Locale): Promise<ReferenceSwitches> {
  const response = await read(locale, (call, signal) => call("get", "/reference", { signal }));
  const data: unknown = response?.data;
  if (!isSource(response?.meta?.source) || !isRecord(data)) return { ownerEnabled: false, metaAds: false };
  return { ownerEnabled: data.owner_enabled === true, metaAds: data.meta_ads === true };
}

export async function getOwnerEnabled(locale: Locale): Promise<boolean> {
  return (await getReferenceSwitches(locale)).ownerEnabled;
}
