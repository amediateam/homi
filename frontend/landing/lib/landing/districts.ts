/** Showcase order from the landing audit (LND-065), using the stub reference codes. */
export const tashkentDistricts = [
  "yunusobod",
  "chilonzor",
  "mirzo_ulugbek",
  "yakkasaroy",
  "mirobod",
  "yashnobod",
  "shayxontohur",
  "olmazor",
  "sergeli",
  "uchtepa",
  "yangihayot",
  "bektemir",
] as const;

/** HOMI's own reference has one more. The page lists it only while the API counts listings there. */
export const knownDistricts = [...tashkentDistricts, "yangi_toshkent"] as const;

export type TashkentDistrict = (typeof knownDistricts)[number];

const canonicalCodes: ReadonlySet<string> = new Set(knownDistricts);
const aliases: ReadonlyMap<string, TashkentDistrict> = new Map([["chilanzar", "chilonzor"]]);

export function canonicalDistrict(code: string): TashkentDistrict | null {
  return canonicalCodes.has(code) ? (code as TashkentDistrict) : (aliases.get(code) ?? null);
}
