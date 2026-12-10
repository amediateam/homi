"use client";

import type { MessageKey } from "@homi/i18n";
import type { Deal, SearchFilters } from "@homi/search";
import { useTranslations } from "next-intl";

import type { CityStats } from "@/lib/reference/types";

import { RoomsPicker } from "./RoomsPicker";
import { PricePresetChips } from "./sections/PriceSection";
import { Section } from "./sections/Section";

const BUDGET_TITLES: Readonly<Record<Deal, MessageKey>> = {
  rent_long: "sheet.narrowPrice.rent_long",
  rent_daily: "sheet.narrowPrice.rent_daily",
  sale: "sheet.narrowPrice.sale",
};

export interface NarrowStepProps {
  /** The draft of the new-radar sheet. */
  filters: SearchFilters;
  update: (patch: Partial<SearchFilters>) => void;
  /** The city's statistics of `GET /cities`, whose presets win over the reference's. */
  stats: CityStats | null;
  /** `sections.rooms` of the full sheet: no rooms for the types without them. */
  rooms: boolean;
  /** The forecast per day at the step's entry; the subtitle shows from one a day. */
  rate: number;
}

/**
 * The body of the step «Уточним радар» of the new-radar sheet (WP-65, SCR-030, BR-APP-130; legacy `NarrowStep.jsx`):
 * a column with 28 px gaps (legacy `.narrow-step`) holding
 * - the subtitle «≈{n} объявлений в день — много. Советуем указать бюджет и комнаты, но можно и без этого» (the plural
 *   of `sheet.narrowSub` on the rounded rate), only from one a day (legacy `.narrow-sub`: 15 px, line height 1.35,
 *   pretty wrapping);
 * - «Бюджет в месяц» / «Бюджет за сутки» / «Бюджет» by the deal with the «до N» chips of `PricePresetChips`, wrapping
 *   and without the from/to fields;
 * - «Комнаты» with the room buttons of the full sheet (`RoomsPicker`), only where the full sheet has them.
 */
export function NarrowStep({ filters, update, stats, rooms, rate }: NarrowStepProps) {
  const t = useTranslations();

  return (
    <div data-slot="narrow-step" className="flex flex-col gap-[28px] pt-[8px]">
      {rate >= 1 ? (
        <p data-slot="narrow-sub" className="px-(--gutter) text-[15px] leading-[1.35] text-pretty text-hint">
          {t("sheet.narrowSub", { n: Math.round(rate) })}
        </p>
      ) : null}
      <Section name="narrow-price" title={t(BUDGET_TITLES[filters.deal])} className="py-0">
        <PricePresetChips filters={filters} update={update} stats={stats} layout="wrap" />
      </Section>
      {rooms ? (
        <Section name="narrow-rooms" title={t("sheet.narrowRooms")} className="py-0">
          <RoomsPicker filters={filters} update={update} />
        </Section>
      ) : null}
    </div>
  );
}
