import type { Locale } from "@homi/config";
import { NextIntlClientProvider, useTranslations } from "next-intl";

import { landingAssets } from "../../../lib/brand";
import { examplePush } from "../../../lib/landing/examples";
import { formatNumber } from "../../../lib/landing/format";
import { phoneMessages } from "../../../lib/landing/phoneMessages";
import { shownSteps } from "../../../lib/motion/scene";
import { darkSceneColor } from "../../../lib/seo/metadata";
import { Hero } from "../Hero";
import { liveCount, type LiveSnapshot } from "../HeroCount";
import { PhoneDemo, type PhoneLive } from "../phone/PhoneDemo";
import { Posts } from "./Posts";
import { ScrollCue } from "./ScrollCue";
import { Steps } from "./Steps";
import { StoryStage } from "./StoryStage";

/** The most pushes the lock screen shows (BR-LND-014). */
const MAX_PUSHES = 4;

/** The dark first scene (LND-005 … LND-011): the hero, the posts that become one card, the phone and the steps. */
export function Story({ locale, botUsername, live }: { locale: Locale; botUsername: string; live: LiveSnapshot }) {
  const t = useTranslations();
  const shown = liveCount(live);
  // An empty snapshot is authoritative. Only a failed read may supply a marked example.
  const fallback = live === null ? examplePush(t("dist.mirobod")) : null;
  const phone: PhoneLive = {
    source: live?.source ?? (fallback ? "stub" : null),
    now: live?.data.now ?? null,
    latest: live?.data.latest.slice(0, MAX_PUSHES)
      .map(({ number, rooms, price_usd, delta_pct, tone, district, seen_at }) =>
        ({ number, rooms, price_usd, delta_pct, tone, district: district?.name ?? null, seen_at })) ?? (fallback ? [fallback] : []),
    sheet: live?.data.sheet ?? null,
    counter: shown && `${formatNumber(shown.count, locale)} ${t("count.what", { n: shown.count })} ${t(`count.${shown.period}`)}`,
  };

  return (
    <StoryStage darkColor={darkSceneColor} pushTotal={phone.latest.length}>
      <div className="story-opening">
        <Hero locale={locale} botUsername={botUsername} live={live} />
        <Posts label={t("story.aria")} />
      </div>
      <div className="story-demo">
        <p className="story-caption">{t("cap")}</p>
        <Steps
          title={t("app.h2")}
          tryIt={{ title: t("try.h"), text: t("try.text"), short: t("try.short") }}
          steps={shownSteps.map((id) => ({ id, name: t(`st.${id}._`), text: t(`st.${id}.s`) }))}
        />
        <div className="story-phone">
          <NextIntlClientProvider locale={locale} messages={phoneMessages(locale)}>
            <PhoneDemo locale={locale} label={t("phone.aria")} live={phone} logo={landingAssets.logo} botUsername={botUsername} />
          </NextIntlClientProvider>
        </div>
        <div className="story-lock">
          <h2>{t("lock.h2")}</h2>
          <p>{t("lock.lead")}</p>
        </div>
      </div>
      <ScrollCue label={t("cue")} />
    </StoryStage>
  );
}
