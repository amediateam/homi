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

export type TashkentDistrict = (typeof tashkentDistricts)[number];

const canonicalCodes: ReadonlySet<string> = new Set(tashkentDistricts);
const aliases: ReadonlyMap<string, TashkentDistrict> = new Map([["chilanzar", "chilonzor"]]);

export function canonicalDistrict(code: string): TashkentDistrict | null {
  return canonicalCodes.has(code) ? (code as TashkentDistrict) : (aliases.get(code) ?? null);
}
