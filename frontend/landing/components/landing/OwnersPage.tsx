import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import type { getLandingBrand } from "../../lib/brand";
import { sitePaths } from "../../lib/links/site";
import { ownerAppUrl, ownerBotUrl } from "../../lib/links/telegram";
import { Footer } from "./Footer";
import { Header } from "./Header";

// WP-61 DEV-070. The owners.* copy in all three languages awaits product owner approval.
export function OwnersPage({ locale, site, availableLocales }: {
  locale: Locale;
  site: ReturnType<typeof getLandingBrand>;
  availableLocales: readonly Locale[];
}) {
  const t = useTranslations("owners");
  const brand = site.name;

  return (
    <div className="landing-page">
      <Header locale={locale} name={brand} page="owners" ownerEnabled availableLocales={availableLocales} />
      <main id="main" className="landing-width owners-page">
        <div className="owners-intro">
          <h1>{t("title")}</h1>
          <p>{t("lead")}</p>
        </div>
        <ol className="owners-steps">
          <li>{t("open", { brand })}</li>
          <li>{t("details")}</li>
          <li>{t("publish")}</li>
        </ol>
        <div className="owners-details">
          <section>
            <h2>{t("contact")}</h2>
            <dl>
              <dt>{t("via", { brand })}</dt>
              <dd>{t("viaText")}</dd>
              <dt>{t("show")}</dt>
              <dd>{t("showText")}</dd>
            </dl>
          </section>
          <section>
            <h2>{t("requests")}</h2>
            <p>{t("requestsText")}</p>
            <a href={sitePaths.privacy[locale]}>{t("privacy")}</a>
          </section>
        </div>
        <div className="owners-actions">
          <a className="landing-cta" href={ownerAppUrl(site.botUsername)}>{t("list")}</a>
          <a href={ownerBotUrl(site.botUsername)}>{t("bot")}</a>
        </div>
      </main>
      <Footer locale={locale} site={site} page="owners" ownerEnabled availableLocales={availableLocales} />
    </div>
  );
}
