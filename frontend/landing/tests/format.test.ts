import { createTranslator } from "next-intl";
import { describe, expect, it } from "vitest";

import { getLandingMessages } from "@homi/i18n";

import { formatAge, formatLockDate, formatMoney, formatNumber } from "../lib/landing/format";

describe("landing formats", () => {
  it.each([
    ["ru", "1\u00a0234\u00a0567,5", "$1\u00a0440"],
    ["uz", "1\u00a0234\u00a0567,5", "$1\u00a0440"],
    ["en", "1,234,567.5", "$1,440"],
  ] as const)("groups numbers and prefixes USD in %s", (locale, grouped, price) => {
    expect(formatNumber(1234567.5, locale)).toBe(grouped);
    expect(formatMoney(1440, locale)).toBe(price);
  });

  it("chooses the age unit and floored number against the supplied snapshot's now", () => {
    const now = "2026-10-13T10:00:00Z";
    const age = (seenAt: string) => formatAge(seenAt, now, (unit, { n }) => [unit, n]);
    expect(age("2026-10-13T10:01:00Z")).toEqual(["now", 0]);
    expect(age("2026-10-13T09:59:01Z")).toEqual(["now", 0]);
    expect(age("2026-10-13T09:59:00Z")).toEqual(["minute", 1]);
    expect(age("2026-10-13T09:00:01Z")).toEqual(["minute", 59]);
    expect(age("2026-10-13T09:00:00Z")).toEqual(["hour", 1]);
    expect(age("2026-10-12T10:00:01Z")).toEqual(["hour", 23]);
    expect(age("2026-10-12T10:00:00Z")).toEqual(["day", 1]);
    expect(age("invalid")).toBeNull();
  });

  it("uses the written Uzbek date in Tashkent even when UTC is still on the previous day", () => {
    expect(formatLockDate(new Date("2026-10-12T20:30:00Z"), "uz")).toBe("seshanba, 13-oktabr");
    expect(formatLockDate(new Date("2026-12-31T20:30:00Z"), "uz")).toBe("juma, 1-yanvar");
  });

  it("keeps the trailing zero of a two-digit Uzbek day", () => {
    expect(formatLockDate(new Date("2026-10-10T10:00:00Z"), "uz")).toBe("shanba, 10-oktabr");
  });
});

function translations(locale: "ru" | "uz" | "en") {
  return createTranslator({
    locale,
    messages: getLandingMessages(locale),
    timeZone: "Asia/Tashkent",
    onError: (error) => { throw error; },
  });
}

describe("landing formats using the imported catalogue", () => {
  it("keeps the non-breaking hyphen in the Russian room short label", () => {
    expect(translations("ru")("rooms.short", { n: 2 })).toBe("2\u2011комн.");
  });

  it("formats 1, 2, 5 and 21 with the imported Russian plural", () => {
    const t = translations("ru");
    expect([1, 2, 5, 21].map((n) => t("count.what", { n }))).toEqual([
      "новая квартира", "новые квартиры", "новых квартир", "новая квартира",
    ]);
  });

  it("uses separate English forms for one and other", () => {
    const t = translations("en");
    expect(t("count.what", { n: 1 })).not.toBe(t("count.what", { n: 2 }));
    expect(t("count.what", { n: 2 })).toBe(t("count.what", { n: 5 }));
  });

  it("uses one Uzbek form for every number", () => {
    const t = translations("uz");
    expect(t("count.what", { n: 1 })).toBe(t("count.what", { n: 5 }));
  });
});
