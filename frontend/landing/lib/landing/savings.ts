import type { LandingPinsData } from "../landing-data";
import type { TashkentDistrict } from "./districts";

export type Median = LandingPinsData["medians"][number];
export type SavingsRow = Pick<Median, "district_code" | "rooms" | "median_usd">;
export const roomOptions = [1, 2, 3] as const;

// Only the three Chilonzor prices are recorded in the audit (BR-LND-008).
const examples: Median[] = roomOptions.map((rooms, index) => ({
  district_code: "chilonzor", rooms, median_usd: [500, 600, 650][index], n: 0,
}));

/** The loader already canonicalizes districts and keeps one median per district and room count. */
export function savingsRows(medians: Median[] | null, noPlaceholders: boolean): Median[] {
  if (medians === null) return noPlaceholders ? [] : examples;
  const totals = new Map<TashkentDistrict, number>();
  const rows = medians.filter(({ rooms, median_usd }) => roomOptions.some((n) => rooms === n) && median_usd > 0);
  for (const { district_code, n } of rows) totals.set(district_code, (totals.get(district_code) ?? 0) + n);
  return rows.sort((a, b) => totals.get(b.district_code)! - totals.get(a.district_code)!);
}

/** Keep the district on a room change when possible, otherwise take the first district in sample order. */
export function selectMedian(rows: SavingsRow[], rooms = 2, district: TashkentDistrict = "chilonzor"): SavingsRow | undefined {
  const choices = rows.filter((row) => row.rooms === rooms);
  return choices.find((row) => row.district_code === district) ?? choices[0] ?? rows[0];
}

export function savings(median: number) {
  const cheap = Math.round(median * 0.8 / 10) * 10;
  return { cheap, yearly: (median - cheap) * 12 };
}

export function weeklyBargains(count: number | null): number | null {
  return count !== null && count >= 100 ? count : null;
}
