import { defaultLocale, displayTimeZone, isLocale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { locale as rootLocale } from "next/root-params";
import { getRequestConfig } from "next-intl/server";

export default getRequestConfig(async ({ locale: requested }) => {
  const candidate = requested ?? await rootLocale() ?? defaultLocale;
  const locale = isLocale(candidate) ? candidate : defaultLocale;
  return { locale, messages: getLandingMessages(locale), timeZone: displayTimeZone };
});
