import { useTranslations } from "next-intl";

import { RichText } from "../RichText";

export function OwnersBlock({ href }: { href: string }) {
  const t = useTranslations("own");
  return (
    <section className="landing-section owners" aria-labelledby="own-title">
      <div className="landing-width owners-row">
        <div>
          <p className="owners-kicker">{t("kicker")}</p>
          <h2 id="own-title">{t("h2")}</h2>
          <p className="section-lead">{t("text")}</p>
          <a className="landing-cta" data-owner-link="" href={href}>{t("cta")}</a>
        </div>
        <div className="owners-facts">
          <p><RichText message="own.calls" /></p>
          <p><RichText message="own.radars" /></p>
        </div>
      </div>
    </section>
  );
}
