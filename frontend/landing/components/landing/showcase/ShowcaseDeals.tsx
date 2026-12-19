"use client";

import type { Locale } from "@homi/config";
import { useEffect, useState } from "react";

import type { LandingDeal } from "../../../lib/landing-data";
import type { DistrictCounts, ShowcaseRows } from "../../../lib/landing/showcase";
import { ShowcaseCards } from "./ShowcaseCards";
import { ShowcaseDistricts } from "./ShowcaseDistricts";
import { ShowcaseSearch } from "./ShowcaseSearch";

export function ShowcaseDeals({ locale, bot, rent, counts, markCounts, budgets }: {
  locale: Locale;
  bot: string;
  rent: ShowcaseRows | null;
  counts: Record<LandingDeal, DistrictCounts>;
  budgets: Record<LandingDeal, readonly number[]>;
  markCounts: boolean;
}) {
  const [deal, setDeal] = useState<LandingDeal>("rent");
  const [requested, setRequested] = useState(false);
  const [sale, setSale] = useState<ShowcaseRows | null>(null);
  const rows = deal === "rent" ? rent : sale;

  // Keep the first request even when the visitor switches back while it is in flight.
  useEffect(() => {
    if (!requested) return;
    const abort = new AbortController();
    fetch(`/api/pins/?deal=sale&locale=${locale}&view=showcase`, { signal: abort.signal })
      .then((response) => response.ok ? response.json() as Promise<ShowcaseRows | null> : null)
      .then((answer) => {
        if (Array.isArray(answer?.cards) && !abort.signal.aborted) setSale(answer);
      })
      .catch(() => {});
    return () => abort.abort();
  }, [requested, locale]);

  return (
    <>
      <ShowcaseSearch locale={locale} bot={bot} deal={deal} budgets={budgets[deal]} onDeal={(value) => {
        setDeal(value);
        if (value === "sale") setRequested(true);
      }} />
      {rows && rows.cards.length > 0 && <ShowcaseCards key={deal} bot={bot} deal={deal} rows={rows} />}
      <ShowcaseDistricts locale={locale} deal={deal} bot={bot} counts={counts[deal]} markCounts={markCounts} />
    </>
  );
}
