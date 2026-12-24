import { useTranslations } from "next-intl";

const metaPrivacyPolicyUrl = "https://www.facebook.com/privacy/policy/";

/** The Meta ads part of the privacy page (WP-63): shown only while `meta_ads` of `GET /reference` is true. */
export function AdsSection({ brand, host }: { brand: string; host: string }) {
  const t = useTranslations("privacy.ads");

  return (
    <section>
      <h2>{t("title")}</h2>
      <p>{t("click", { site: host })}</p>
      <p>{t("events")}</p>
      <p>{t("purpose", { brand })}</p>
      <p>{t("delete")}</p>
      <p>
        {t.rich("settings", {
          policy: (chunks) => <a href={metaPrivacyPolicyUrl}>{chunks}</a>,
        })}
      </p>
    </section>
  );
}
