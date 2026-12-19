import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { NextIntlClientProvider, useTranslations } from "next-intl";

import { formatNumber } from "../../../lib/landing/format";
import { budgets, districtCounts, type ShowcaseRows } from "../../../lib/landing/showcase";
import { DemoMarker } from "../../DemoMarker";
import { liveCount, type LiveSnapshot } from "../HeroCount";
import { ShowcaseDeals } from "./ShowcaseDeals";

type Site = { name: string; botUsername: string };

/** The bold span of about.line holds just the brand. Keep the handle plain text (LND-072). */
function AboutLine({ site }: { site: Site }) {
  const t = useTranslations();
  return (
    <p className="showcase-about">
      {t.rich("about.line", { b: () => <b>{site.name}</b>, bot: site.botUsername })}
    </p>
  );
}

export function Showcase({ locale, site, live, rent }: {
  locale: Locale;
  site: Site;
  live: LiveSnapshot;
  rent: ShowcaseRows | null;
}) {
  const t = useTranslations();
  const shown = liveCount(live);
  const { vit, dist, demo, foot } = getLandingMessages(locale);
  const counts = {
    rent: districtCounts(live?.data.showcase.rent),
    sale: districtCounts(live?.data.showcase.sale),
  };
  return (
    <section className="showcase" id="vit" aria-labelledby="showcase-title">
      <div className="landing-width">
        <AboutLine site={site} />
        <h2 id="showcase-title">{t("vit.h2")}</h2>
        <p className="showcase-lead">
          {shown ? t("vit.lead.n", {
            n: formatNumber(shown.count, locale), what: t("count.what", { n: shown.count }), when: t(`count.${shown.period}`),
          }) : t("vit.lead._")}
          {shown && <DemoMarker source={live?.source} />}
        </p>
        <NextIntlClientProvider locale={locale} messages={{ vit, dist, demo, districts: foot.districts }}>
          <ShowcaseDeals key={locale} locale={locale} bot={site.botUsername} rent={rent} counts={counts} budgets={budgets}
            markCounts={!shown && live?.source === "stub"} />
        </NextIntlClientProvider>
      </div>
    </section>
  );
}
