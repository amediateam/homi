import type { Locale } from "@homi/config";
import { NextIntlClientProvider, useTranslations } from "next-intl";

import { landingAssets } from "../../lib/brand";
import { devFlags } from "../../lib/flags";
import { phoneMessages } from "../../lib/landing/phoneMessages";
import { DemoMarker } from "../DemoMarker";
import { liveCount, type LiveSnapshot } from "./HeroCount";
import { LiveShow } from "./LiveShow";
import type { PhonePush } from "./phone/PhoneDemo";

export function LiveSection({ locale, live, name, botUsername }: {
  locale: Locale;
  live: LiveSnapshot;
  name: string;
  botUsername: string;
}) {
  const t = useTranslations();
  const count = liveCount(live);
  const { demo, phone } = phoneMessages(locale);
  const { flat, perMonth, marketSame, marketDelta, ageNow, ageMinute, ageHour, ageDay } = phone;
  const messages = { demo, phone: { flat, perMonth, marketSame, marketDelta, ageNow, ageMinute, ageHour, ageDay } };
  const latest: PhonePush[] = live?.data.latest.slice(0, 4).reverse()
    .map(({ number, rooms, price_usd, delta_pct, tone, district, seen_at }) => ({
      number, rooms, price_usd, delta_pct, tone, seen_at,
      district: district?.code ? t(`dist.${district.code}`) : district?.name ?? null,
    })) ?? [];
  const example: PhonePush | null = devFlags.dev039NoPlaceholderNumbers ? latest[0] ?? null : {
    number: 0, rooms: 2, price_usd: 600, tone: "good", delta_pct: -23,
    district: t("dist.mirobod"), seen_at: live?.data.now ?? "1970-01-01T00:00:00Z",
  };

  return (
    <NextIntlClientProvider locale={locale} messages={messages}>
      <LiveShow
        locale={locale} brand={name} botUsername={botUsername} logo={landingAssets.logo}
        latest={latest} example={example} now={live?.data.now ?? null}
        count={count?.count ?? null}
        suffix={count && `${t("count.what", { n: count.count })} ${t(`count.${count.period}`)}`}
      >
        <h2 id="live-title">{t("lock.h2")}</h2>
        <p className="section-lead">{t("lock.lead")}</p>
        <DemoMarker source={live?.source} />
      </LiveShow>
    </NextIntlClientProvider>
  );
}
