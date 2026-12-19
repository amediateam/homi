import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { sitePaths, type SitePage } from "../../lib/links/site";

export function OwnerTabs({ locale, page }: { locale: Locale; page: SitePage }) {
  const t = useTranslations("top");
  return (
    <nav className="landing-owner-tabs" aria-label={t("tabs_aria")}>
      <a href={sitePaths.home[locale]} aria-current={page === "home" ? "page" : undefined}>
        {t("rent")}
      </a>
      <a href={sitePaths.owners[locale]} aria-current={page === "owners" ? "page" : undefined}>
        {t("rent_out")}
      </a>
    </nav>
  );
}
