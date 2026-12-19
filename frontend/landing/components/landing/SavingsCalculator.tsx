"use client";

import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";
import { useState } from "react";

import { formatMoney } from "../../lib/landing/format";
import { roomOptions, savings, type SavingsRow, selectMedian } from "../../lib/landing/savings";

export function SavingsCalculator({ locale, rows }: { locale: Locale; rows: SavingsRow[] }) {
  const t = useTranslations("pc");
  const district = useTranslations("dist");
  const [choice, setChoice] = useState<SavingsRow>();
  const selected = selectMedian(rows, choice?.rooms, choice?.district_code);
  if (!selected) return null;

  const { rooms, district_code, median_usd } = selected;
  const { cheap, yearly } = savings(median_usd);
  return (
    <>
      <p className="section-lead">{t("pre")}</p>
      <div aria-live="polite" aria-atomic="true">
        <p className="savings-total"><strong>{formatMoney(yearly, locale)}</strong> {t("year")}</p>
        <p className="savings-description">
          {t("what", {
            kind: t(`kind.${rooms}`), district: district(district_code),
            median: formatMoney(median_usd, locale), cheap: formatMoney(cheap, locale),
          })}
        </p>
      </div>
      <div className="savings-choices" role="group" aria-label={t("roomsAria")}>
        {roomOptions.map((n) => (
          <button key={n} type="button" aria-pressed={n === rooms} disabled={!rows.some((row) => row.rooms === n)}
            onClick={() => setChoice(selectMedian(rows, n, district_code))}>
            {t(`rooms.${n}`)}
          </button>
        ))}
      </div>
      <div className="savings-choices" role="group" aria-label={t("districtAria")}>
        {rows.filter((row) => row.rooms === rooms).map((row) => (
          <button key={row.district_code} type="button" aria-pressed={row.district_code === district_code}
            onClick={() => setChoice(row)}>
            {district(row.district_code)}
          </button>
        ))}
      </div>
    </>
  );
}
