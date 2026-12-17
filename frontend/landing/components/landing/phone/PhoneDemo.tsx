"use client";

import type { Locale } from "@homi/config";
import type { SourceDriver } from "@homi/types";
import { Heart, RadarIcon, Search, Settings } from "@homi/ui";
import { useTranslations } from "next-intl";

import type { LandingLiveData } from "../../../lib/landing-data";
import type { Words } from "../../../lib/landing/market";
import { filterBeat } from "../../../lib/motion/scene";
import { useStory } from "../story/StoryStage";
import { PhoneFeed } from "./PhoneFeed";
import { PhoneFilters } from "./PhoneFilters";
import { PhoneLock } from "./PhoneLock";
import { PhoneMap } from "./PhoneMap";

export type PhonePush = {
  number: number;
  rooms: number;
  price_usd: number;
  delta_pct: number | null;
  tone: string | null;
  district: string | null;
  seen_at: string;
};

/** What the phone needs from `/landing/live`; the server picks it so that nothing else reaches the browser. */
export type PhoneLive = {
  source: SourceDriver | null;
  now: string | null;
  latest: PhonePush[];
  sheet: LandingLiveData["sheet"] | null;
  counter: string | null;
};

/** The Mini App on a phone (LND-006). A picture: `role="img"`, and nothing in it takes focus or taps. */
export function PhoneDemo({ locale, label, live, logo }: { locale: Locale; label: string; live: PhoneLive; logo: string }) {
  const t = useTranslations("phone");
  const words: Words = (key, values) => t(key, values);
  const { scene, pushes } = useStory();
  const step = scene?.step ?? "feed";
  const onMap = step === "map" || step === "lock";

  return (
    <div className="phone" data-phone="" role="img" aria-label={label} style={{ "--logo": `url("${logo}")` } as React.CSSProperties}>
      <div className="phone-screen">
        <div className="phone-top">
          <span className="phone-title">{t("title")}</span>
          <span className="phone-switch">
            <span data-on={!onMap || undefined}>{t("list")}</span>
            <span data-on={onMap || undefined}>{t("map")}</span>
          </span>
        </div>
        <div className="phone-body">
          <PhoneFeed locale={locale} words={words} />
          <PhoneMap locale={locale} words={words} shown={onMap} />
        </div>
        <div className="phone-tabs">
          <span data-on=""><Search />{t("tabSearch")}</span>
          <span><Heart />{t("tabFavorites")}</span>
          <span><RadarIcon />{t("tabRadar")}</span>
          <span><Settings />{t("tabSettings")}</span>
        </div>
        <PhoneFilters
          locale={locale}
          words={words}
          beat={step === "filters" ? scene?.beat ?? filterBeat.open : null}
          counts={live.sheet}
        />
        <PhoneLock locale={locale} words={words} live={live} shown={step === "lock" ? pushes : null} />
      </div>
    </div>
  );
}
