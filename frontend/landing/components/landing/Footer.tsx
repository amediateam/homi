import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { type getLandingBrand, mapAttributionUrl } from "../../lib/brand";
import { sitePaths, type SitePage } from "../../lib/links/site";
import { supportUrl } from "../../lib/links/telegram";
import { languageNames } from "./Header";
import { FooterLanguages } from "./LanguageMenu";

export function Footer({ locale, site, page, ownerEnabled, availableLocales }: {
  locale: Locale;
  site: ReturnType<typeof getLandingBrand>;
  page: SitePage;
  ownerEnabled: boolean;
  availableLocales?: readonly Locale[];
}) {
  const t = useTranslations();

  return (
    <footer className="landing-footer">
      <div className="landing-width">
        {ownerEnabled && (
          <nav className="landing-footer-owners" aria-labelledby="footer-owners-title">
            <h2 id="footer-owners-title">{t("foot.owners._")}</h2>
            <a href={sitePaths.owners[locale]}>{t("foot.owners.list")}</a>
          </nav>
        )}
        <div className="landing-footer-row">
          <div className="landing-footer-links">
            <small>{t("foot.copyright", { brand: site.name, year: "2026" })}</small>
            {site.supportUsername && <a href={supportUrl(site.supportUsername)}>{t("foot.support")}</a>}
            {site.instagramUrl && <a href={site.instagramUrl}>{t("foot.instagram")}</a>}
            <a href={sitePaths.privacy[locale]}>{t("foot.privacy")}</a>
            <a href={mapAttributionUrl}>{t("foot.map")}</a>
          </div>
          <FooterLanguages page={page} locale={locale} availableLocales={availableLocales} names={languageNames()} label={t("lang.aria")} />
        </div>
        <div aria-hidden="true" className="landing-footer-wordmark">{site.name}</div>
      </div>
    </footer>
  );
}
