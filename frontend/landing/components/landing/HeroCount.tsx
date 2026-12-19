import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { liveCount, type LiveSnapshot } from "../../lib/landing/counter";
import { formatNumber } from "../../lib/landing/format";
import { DemoMarker } from "../DemoMarker";
import { CountUp } from "./CountUp";

export { liveCount, type LiveSnapshot } from "../../lib/landing/counter";

export function HeroCount({ locale, live, whenVisible }: { locale: Locale; live: LiveSnapshot; whenVisible?: string }) {
  const t = useTranslations();
  const shown = liveCount(live);

  return (
    <p className="landing-count" aria-live={whenVisible ? "off" : undefined}>
      {t("final.free")}
      {shown && (
        <>
          {" · "}
          {whenVisible
            ? <CountUp count={shown.count} locale={locale} whenVisible={whenVisible} />
            : <span data-live-count="">{formatNumber(shown.count, locale)}</span>}
          {" "}{t("count.what", { n: shown.count })} {t(`count.${shown.period}`)}
          <DemoMarker source={live?.source} />
        </>
      )}
    </p>
  );
}
