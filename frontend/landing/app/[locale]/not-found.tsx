import { isLocale } from "@homi/config";
import { useLocale, useTranslations } from "next-intl";

import { BotLink } from "@/components/BotLink";
import { getLandingBrand } from "@/lib/brand";
import { sitePaths } from "@/lib/links/site";

export default function NotFound() {
  const t = useTranslations();
  const locale = useLocale();
  return (
    <main className="landing-message">
      <title>{t("errors.notFound")}</title>
      <meta name="robots" content="noindex, follow" />
      <h1>{t("errors.notFound")}</h1>
      <a href={sitePaths.home.ru}>{t("errors.home")}</a>
      <a href={sitePaths.privacy[isLocale(locale) ? locale : "ru"]}>{t("foot.privacy")}</a>
      <BotLink className="landing-cta" botUsername={getLandingBrand().botUsername} tagFromLocation>
        {t("cta")}
      </BotLink>
    </main>
  );
}
