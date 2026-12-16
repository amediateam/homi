import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { type getLandingBrand, mapAttributionUrl } from "../../lib/brand";
import { languageNames } from "./Header";
import { FooterLanguages } from "./LanguageMenu";

export function Footer({ locale, site }: { locale: Locale; site: ReturnType<typeof getLandingBrand> }) {
  const t = useTranslations();

  return (
    <footer className="landing-footer">
      <div className="landing-width">
        <div className="landing-footer-row">
          <div className="landing-footer-links">
            <small>{t("foot.copyright", { brand: site.name, year: "2026" })}</small>
            {site.supportUsername && <a href={`https://t.me/${site.supportUsername}`}>{t("foot.support")}</a>}
            {site.instagramUrl && <a href={site.instagramUrl}>{t("foot.instagram")}</a>}
            <a href={mapAttributionUrl}>{t("foot.map")}</a>
          </div>
          <FooterLanguages locale={locale} names={languageNames()} label={t("lang.aria")} />
        </div>
        <div aria-hidden="true" className="landing-footer-wordmark">{site.name}</div>
      </div>
    </footer>
  );
}
