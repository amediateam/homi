import "server-only";

import { createApiClient, createTypedClient, type TypedClient } from "@homi/api-client";
import type { Locale } from "@homi/config";
import type { ApiSuccess, components, SourceDriver } from "@homi/types";

import { canonicalDistrict, type TashkentDistrict } from "./landing/districts";

type Schemas = components["schemas"];
type Live = Schemas["LandingLiveResource"];
type Latest = Schemas["LandingLatestResource"];
type Pins = Schemas["LandingPinsResource"];
type Pin = Schemas["LandingPinResource"];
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

function isNullableNumber(value: unknown): value is number | null {
  return value === null || isNumber(value);
}

function isNullableString(value: unknown): value is string | null {
  return value === null || typeof value === "string";
}

function isDate(value: unknown): value is string {
  return typeof value === "string" && Number.isFinite(Date.parse(value));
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
    && isDate(value.seen_at)
    && typeof value.link === "string";
}

function isSheetCount(value: unknown): boolean {
  return isRecord(value) && isNumber(value.count) && isNumber(value.per_day);
}

function isDistrictCount(value: unknown): value is DistrictCount {
  return isRecord(value) && typeof value.district_code === "string" && isNumber(value.count);
}

function isLive(value: unknown): value is Live {
  return isRecord(value)
    && isDate(value.now)
    && isDate(value.generated_at)
    && isNumber(value.day)
    && isNumber(value.week)
    && Array.isArray(value.latest) && value.latest.every(isLatest)
    && isRecord(value.sheet) && isSheetCount(value.sheet.all) && isSheetCount(value.sheet.demo)
    && isRecord(value.showcase)
    && Array.isArray(value.showcase.rent) && value.showcase.rent.every(isDistrictCount)
    && Array.isArray(value.showcase.sale) && value.showcase.sale.every(isDistrictCount);
}

function isPin(value: unknown): value is Pin {
  return isRecord(value)
    && isNumber(value.number)
    && isNumber(value.x)
    && isNumber(value.y)
    && isNumber(value.rooms)
    && isNumber(value.price_usd)
    && isNullableNumber(value.delta_pct)
    && isNullableString(value.tone)
    && isNullableNumber(value.area)
    && isNullableNumber(value.floor)
    && isNullableNumber(value.floors_total)
    && isDistrict(value.district)
    && isNullableString(value.point)
    && isNullableString(value.photo_url)
    && typeof value.link === "string"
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
    && isNumber(value.n);
}

function isPins(value: unknown): value is Pins {
  return isRecord(value)
    && isDate(value.generated_at)
    && isNullableNumber(value.bargains_week)
    && Array.isArray(value.pins) && value.pins.every(isPin)
    && Array.isArray(value.medians) && value.medians.every(isMedian);
}

function canonicalizeDistrict<T extends { district: ApiDistrict | null }>(row: T): WithCanonicalDistrict<T> {
  const { district } = row;
  return {
    ...row,
    district: district === null ? null : { ...district, code: canonicalDistrict(district.code) },
  };
}

function canonicalizeRows<T extends { district_code: string }>(rows: readonly T[]): WithCanonicalCode<T>[] {
  return rows.flatMap((row) => {
    const code = canonicalDistrict(row.district_code);
    return code === null ? [] : [{ ...row, district_code: code }];
  });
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
  const data = response?.data;
  if (!isSource(source) || !isLive(data)) return null;
  return {
    source,
    data: {
      ...data,
      latest: data.latest.map(canonicalizeDistrict),
      showcase: {
        rent: canonicalizeRows(data.showcase.rent),
        sale: canonicalizeRows(data.showcase.sale),
      },
    },
  };
}

export async function getPins(locale: Locale, deal: LandingDeal): Promise<LandingResult<LandingPinsData> | null> {
  const response = await read(locale, (call, signal) => call("get", "/landing/pins", { query: { deal }, signal }));
  const source = response?.meta?.source;
  const data = response?.data;
  if (!isSource(source) || !isPins(data)) return null;
  return {
    source,
    data: {
      ...data,
      pins: data.pins.map(canonicalizeDistrict),
      medians: canonicalizeRows(data.medians),
    },
  };
}

export async function getOwnerEnabled(locale: Locale): Promise<boolean> {
  const response = await read(locale, (call, signal) => call("get", "/reference", { signal }));
  const data: unknown = response?.data;
  return isRecord(data) && data.owner_enabled === true;
}
