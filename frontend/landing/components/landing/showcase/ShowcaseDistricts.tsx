import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import type { LandingDeal } from "../../../lib/landing-data";
import { knownDistricts, tashkentDistricts } from "../../../lib/landing/districts";
import { formatNumber } from "../../../lib/landing/format";
import type { DistrictCounts } from "../../../lib/landing/showcase";
import { showcaseUrl } from "../../../lib/links/telegram";
import { DemoMarker } from "../../DemoMarker";

export function ShowcaseDistricts({ locale, bot, deal, counts, markCounts }: {
  locale: Locale;
  bot: string;
  deal: LandingDeal;
  counts: DistrictCounts;
  markCounts: boolean;
}) {
  const t = useTranslations();
  return (
    <nav className="showcase-districts" aria-labelledby="showcase-districts-title">
      <h3 id="showcase-districts-title">{t("districts")}</h3>
      {markCounts && Object.keys(counts).length > 0 && <DemoMarker source="stub" />}
      <ul>
        {knownDistricts.filter((code) => code in counts || tashkentDistricts.some((listed) => listed === code)).map((district) => {
          const count = counts[district];
          return (
            <li key={district}>
              <a href={showcaseUrl(bot, { deal, district })}>
                {t(`dist.${district}`)}
                {count !== undefined && <small>{formatNumber(count, locale)} {t("vit.flats", { n: count })}</small>}
              </a>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}
