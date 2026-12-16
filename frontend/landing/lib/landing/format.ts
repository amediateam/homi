import { displayTimeZone, type Locale } from "@homi/config";
import { numberLocale } from "@homi/i18n";

export function formatNumber(value: number, locale: Locale): string {
  return new Intl.NumberFormat(numberLocale(locale)).format(value);
}

export function formatMoney(value: number, locale: Locale): string {
  return `$${formatNumber(value, locale)}`;
}

type AgeUnit = "now" | "minute" | "hour" | "day";

/** Choose the relative unit against the snapshot's clock, then let the caller format its catalogue message. */
export function formatAge<T>(
  seenAt: string | number,
  now: string | number,
  translate: (unit: AgeUnit, values: { n: number }) => T,
): T | null {
  const instant = (value: string | number) => typeof value === "string" ? Date.parse(value) : value;
  const minutes = Math.floor((instant(now) - instant(seenAt)) / 60_000);
  if (!Number.isFinite(minutes)) return null;
  if (minutes < 1) return translate("now", { n: 0 });
  if (minutes < 60) return translate("minute", { n: minutes });
  if (minutes < 1440) return translate("hour", { n: Math.floor(minutes / 60) });
  return translate("day", { n: Math.floor(minutes / 1440) });
}

const uzWeekdays: Record<string, string> = {
  Mon: "dushanba",
  Tue: "seshanba",
  Wed: "chorshanba",
  Thu: "payshanba",
  Fri: "juma",
  Sat: "shanba",
  Sun: "yakshanba",
};
const uzMonths = [
  "yanvar", "fevral", "mart", "aprel", "may", "iyun",
  "iyul", "avgust", "sentabr", "oktabr", "noyabr", "dekabr",
];

export function formatLockDate(date: Date, locale: Locale): string {
  const format = new Intl.DateTimeFormat(numberLocale(locale === "uz" ? "en" : locale), {
    timeZone: displayTimeZone,
    weekday: locale === "uz" ? "short" : "long",
    day: "numeric",
    month: locale === "uz" ? "numeric" : "long",
  });
  if (locale !== "uz") return format.format(date);

  const { weekday, day, month } = Object.fromEntries(
    format.formatToParts(date).map(({ type, value }) => [type, value]),
  );
  return `${uzWeekdays[weekday]}, ${Number(day)}-${uzMonths[Number(month) - 1]}`;
}
