import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { formatNumber } from "../../lib/landing/format";
import type { getLive } from "../../lib/cached-landing-data";
import { DemoMarker } from "../DemoMarker";

export type LiveSnapshot = Awaited<ReturnType<typeof getLive>>;

export function HeroCount({ locale, live }: { locale: Locale; live: LiveSnapshot }) {
  const t = useTranslations();
  const period = !live ? null : live.data.day >= 100 ? "day" : live.data.week >= 100 ? "week" : null;
  const count = live && period ? live.data[period] : null;

  return (
    <p className="landing-count">
      {t("final.free")}
      {count !== null && period && (
        <>
          {" · "}
          <span data-live-count="">{formatNumber(count, locale)}</span>
          {" "}{t("count.what", { n: count })} {t(`count.${period}`)}
          <DemoMarker source={live?.source} />
        </>
      )}
    </p>
  );
}
