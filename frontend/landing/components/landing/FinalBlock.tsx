import type { Locale } from "@homi/config";
import Image from "next/image";
import { useTranslations } from "next-intl";

import { BotLink } from "../BotLink";
import { HeroCount, type LiveSnapshot } from "./HeroCount";

export type QrLink = { src: string; href: string };

export function FinalBlock({ locale, botUsername, live, qr }: {
  locale: Locale;
  botUsername: string;
  live: LiveSnapshot;
  qr: QrLink;
}) {
  const t = useTranslations();

  return (
    <section id="landing-final" className="landing-final" aria-labelledby="landing-final-title">
      <div className="landing-width landing-final-row">
        <div>
          <HeroCount locale={locale} live={live} whenVisible="landing-final" />
          <h2 id="landing-final-title">{t("final.h2")}</h2>
          <BotLink className="landing-cta" id="landing-final-cta" botUsername={botUsername} tagFromLocation>
            {t("cta")}
          </BotLink>
        </div>
        <a id="landing-final-qr" className="landing-qr-panel" href={qr.href} aria-label={t("qr.aside")}>
          <Image src={qr.src} width={160} height={160} alt="" unoptimized />
          <span>{t("final.qr")}</span>
        </a>
      </div>
    </section>
  );
}
