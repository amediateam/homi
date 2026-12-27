import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import type { getLandingBrand } from "../../lib/brand";
import { sitePaths } from "../../lib/links/site";
import { supportUrl } from "../../lib/links/telegram";
import { AdsSection } from "./AdsSection";
import { Footer } from "./Footer";
import { Header } from "./Header";

/** The day the texts last changed, the ads section included. */
const updated = "2026-12-27";

export function PrivacyPage({ locale, site, ownerEnabled, metaAds }: {
  locale: Locale;
  site: ReturnType<typeof getLandingBrand>;
  ownerEnabled: boolean;
  metaAds: boolean;
}) {
  const t = useTranslations("privacy");
  const brand = site.name;
  const host = new URL(site.siteUrl).host;
  const date = new Intl.DateTimeFormat(locale, { dateStyle: "long", timeZone: "UTC" }).format(new Date(updated));

  return (
    <div className="landing-page">
      <Header locale={locale} name={brand} page="privacy" ownerEnabled={ownerEnabled} />
      <main id="main" className="landing-width privacy-page">
        <h1>{t("title")}</h1>
        <div className="privacy-status">
          <time dateTime={updated}>{t("updated", { date })}</time>
        </div>
        <p>{t("operator", { brand })}</p>
        <section>
          <h2>{t("site", { site: host })}</h2>
          <p>{t("visit")}</p>
          <p>{t("analytics", { brand })}</p>
        </section>
        {metaAds && <AdsSection brand={brand} host={host} />}
        <section>
          <h2>{t("telegram", { brand })}</h2>
          <p>{t("data")}</p>
          <p>{t("purpose")}</p>
          <p>{t("safety")}</p>
          <p>{t("location")}</p>
          <p>{t("botAnalytics")}</p>
          <p>{t("botAnalyticsStatus")}</p>
          {site.llmVendor && <p>{t("model", { vendor: site.llmVendor })}</p>}
          {site.transcriptionVendor && <p>{t("voice", { vendor: site.transcriptionVendor })}</p>}
          {!site.llmVendor && !site.transcriptionVendor && <p>{t("noModel", { brand })}</p>}
          <p>{t("modelLog")}</p>
          <h3>{t("owners")}</h3>
          <p>{t("verify")}</p>
          <p>{t("number", { brand })}</p>
          <p>{t("siteListing")}</p>
          <p>{t("retention")}</p>
          <p>{t("numberMarks")}</p>
          <h3>{t("requests")}</h3>
          <p>{t("answers")}</p>
        </section>
        <section>
          <h2>{t("erase")}</h2>
          <p>{t("delete")}</p>
          <p>{t("record")}</p>
          <p>{t("backups")}</p>
        </section>
        <section>
          <h2>{t("authors")}</h2>
          <p>{t("listings", { brand })}</p>
          <p>{t("listingsKept")}</p>
          <p>{t("withdraw")}</p>
          <p>{t("withdrawn")}</p>
        </section>
        <section>
          <h2>{t("questions")}</h2>
          <p>{t("copy")}</p>
          <p>{t("team", { brand })}</p>
          {site.supportUsername
            ? <a href={supportUrl(site.supportUsername)}>@{site.supportUsername}</a>
            : <p>{t("unavailable")}</p>}
        </section>
        <a href={sitePaths.home[locale]}>{t("home")}</a>
      </main>
      <Footer locale={locale} site={site} page="privacy" ownerEnabled={ownerEnabled} />
    </div>
  );
}
