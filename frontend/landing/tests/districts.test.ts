import { describe, expect, it } from "vitest";

import { canonicalDistrict, tashkentDistricts } from "../lib/landing/districts";

describe("Tashkent district codes", () => {
  it("keeps the showcase order with reference spellings", () => {
    expect(tashkentDistricts).toEqual([
      "yunusobod", "chilonzor", "mirzo_ulugbek", "yakkasaroy", "mirobod", "yashnobod",
      "shayxontohur", "olmazor", "sergeli", "uchtepa", "yangihayot", "bektemir",
    ]);
    expect(tashkentDistricts.map(canonicalDistrict)).toEqual([...tashkentDistricts]);
  });

  it("knows the district only HOMI's reference has, outside the fixed list", () => {
    expect(canonicalDistrict("yangi_toshkent")).toBe("yangi_toshkent");
    expect(tashkentDistricts).not.toContain("yangi_toshkent");
  });

  it("maps the supported legacy alias", () => {
    expect(canonicalDistrict("chilanzar")).toBe("chilonzor");
  });

  it.each(["", "fixture_unknown", "pt:chilonzor", "mirzo-ulugbek", "constructor"])("excludes %s", (code) => {
    expect(canonicalDistrict(code)).toBeNull();
  });
});
