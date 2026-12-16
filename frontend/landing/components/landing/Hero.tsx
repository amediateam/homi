import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { BotLink } from "../BotLink";
import { RichText } from "../RichText";
import { HeroCount, type LiveSnapshot } from "./HeroCount";

export function Hero({ locale, botUsername, live }: { locale: Locale; botUsername: string; live: LiveSnapshot }) {
  const t = useTranslations();

  return (
    <section className="landing-hero" aria-labelledby="landing-title">
      <div id="landing-hero-scene" className="landing-width">
        <h1 id="landing-title">{t("hero.kicker")}</h1>
        <p className="landing-hero-title"><RichText message="hero.h1" values={{ bot: botUsername }} /></p>
        <p className="landing-hero-lead"><RichText message="hero.lead" values={{ bot: botUsername }} /></p>
        <BotLink className="landing-cta" id="landing-hero-cta" botUsername={botUsername} tagFromLocation>
          {t("cta")}
        </BotLink>
        <HeroCount locale={locale} live={live} />
        <p className="landing-caption">{t("cap")}</p>
      </div>
    </section>
  );
}
