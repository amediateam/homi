import { useTranslations } from "next-intl";

import { BotLink } from "@/components/BotLink";
import { homePaths } from "@/i18n/routing";
import { getLandingBrand } from "@/lib/brand";

export default function NotFound() {
  const t = useTranslations();
  return (
    <main className="landing-message">
      <title>{t("errors.notFound")}</title>
      <meta name="robots" content="noindex, follow" />
      <h1>{t("errors.notFound")}</h1>
      <a href={homePaths.ru}>{t("errors.home")}</a>
      <BotLink className="landing-cta" botUsername={getLandingBrand().botUsername} tagFromLocation>
        {t("cta")}
      </BotLink>
    </main>
  );
}
