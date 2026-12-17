import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { formatNumber } from "../../lib/landing/format";
import type { getLive } from "../../lib/cached-landing-data";
import { DemoMarker } from "../DemoMarker";

export type LiveSnapshot = Awaited<ReturnType<typeof getLive>>;

/** BR-LND-007: the day's number from 100 up, else the week's, else none. */
export function liveCount(live: LiveSnapshot): { count: number; period: "day" | "week" } | null {
  if (!live) return null;
  if (live.data.day >= 100) return { count: live.data.day, period: "day" };
  return live.data.week >= 100 ? { count: live.data.week, period: "week" } : null;
}

export function HeroCount({ locale, live }: { locale: Locale; live: LiveSnapshot }) {
  const t = useTranslations();
  const shown = liveCount(live);

  return (
    <p className="landing-count">
      {t("final.free")}
      {shown && (
        <>
          {" · "}
          <span data-live-count="">{formatNumber(shown.count, locale)}</span>
          {" "}{t("count.what", { n: shown.count })} {t(`count.${shown.period}`)}
          <DemoMarker source={live?.source} />
        </>
      )}
    </p>
  );
}
