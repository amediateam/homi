import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { NextIntlClientProvider, useTranslations } from "next-intl";

import type { getPins } from "../../lib/cached-landing-data";
import { devFlags } from "../../lib/flags";
import { formatNumber } from "../../lib/landing/format";
import { savingsRows, weeklyBargains } from "../../lib/landing/savings";
import { DemoMarker } from "../DemoMarker";
import { SavingsCalculator } from "./SavingsCalculator";

export type RentSnapshot = Awaited<ReturnType<typeof getPins>>;

/** Only the room medians and their labels cross the client boundary, never the pins. */
export function SavingsBlock({ locale, rent }: { locale: Locale; rent: RentSnapshot }) {
  const t = useTranslations("pc");
  const { pc, dist } = getLandingMessages(locale);
  const rows = savingsRows(rent?.data.medians ?? null, devFlags.dev039NoPlaceholderNumbers)
    .map(({ district_code, rooms, median_usd }) => ({ district_code, rooms, median_usd }));
  const week = weeklyBargains(rent?.data.bargains_week ?? null);
  if (!rows.length && week === null) return null;

  return (
    <section className="landing-section savings" aria-labelledby="savings-title">
      <div className="landing-width">
        <h2 id="savings-title">{t("h2")}</h2>
        <DemoMarker source={rent?.source} />
        {rows.length > 0 && (
          <NextIntlClientProvider locale={locale} messages={{ pc, dist }}>
            <SavingsCalculator locale={locale} rows={rows} />
          </NextIntlClientProvider>
        )}
        {week !== null && (
          <p className="savings-week">
            <b>{formatNumber(week, locale)} {t("week", { n: week })}</b>{t("weekRest")}
          </p>
        )}
      </div>
    </section>
  );
}
