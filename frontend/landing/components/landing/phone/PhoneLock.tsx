import { displayTimeZone, type Locale } from "@homi/config";
import { useTranslations } from "next-intl";
import { useSyncExternalStore } from "react";

import { exampleCards } from "../../../lib/landing/examples";
import { formatAge, formatLockDate, formatMoney } from "../../../lib/landing/format";
import { marketMark, type Words } from "../../../lib/landing/market";
import { DemoMarker } from "../../DemoMarker";
import type { PhoneLive, PhonePush } from "./PhoneDemo";

const TICK_MS = 30_000;

function subscribeToClock(onTick: () => void): () => void {
  const timer = window.setInterval(onTick, TICK_MS);
  return () => window.clearInterval(timer);
}

/** The time to half a minute; `null` on the server, whose page is cached. */
const useClock = () => useSyncExternalStore(
  subscribeToClock,
  () => Math.floor(Date.now() / TICK_MS) * TICK_MS,
  () => null,
);

const clockFormat = new Intl.DateTimeFormat("ru", { timeZone: displayTimeZone, hour: "2-digit", minute: "2-digit" });

const ageKeys = { now: "ageNow", minute: "ageMinute", hour: "ageHour", day: "ageDay" } as const;

/** The lock screen of v1 (LND-011). `shown` is the number of pushes, `null` while the phone is unlocked. */
export function PhoneLock({ locale, words, live, shown }: {
  locale: Locale;
  words: Words;
  live: PhoneLive;
  shown: number | null;
}) {
  const district = useTranslations("district");
  const clock = useClock();
  const example = exampleCards[0];
  const now = live.now ?? "1970-01-01T00:00:00Z";
  // Without data the example flat is the one push.
  const pushes: PhonePush[] = live.latest.length > 0 ? live.latest : [{
    number: 0,
    rooms: example.rooms,
    price_usd: example.price,
    delta_pct: example.delta_pct,
    tone: example.tone,
    district: district(example.district),
    seen_at: now,
  }];
  // `latest` is newest first; the newest arrives last, at the bottom (BR-LND-014).
  const oldestFirst = pushes.toReversed();

  return (
    <div className="phone-lock" data-shown={shown !== null || undefined}>
      <span className="phone-lock-date">{clock !== null && formatLockDate(new Date(clock), locale)}</span>
      <span className="phone-lock-clock">{clock !== null && clockFormat.format(clock)}</span>
      {live.counter && <span className="phone-lock-counter">{live.counter}</span>}
      <DemoMarker source={live.source} />
      <div className="phone-pushes">
        {oldestFirst.slice(0, shown ?? 0).map((push) => {
          const mark = push.tone === "same" ? null : marketMark(push.tone, push.delta_pct, words);
          return (
            <div key={push.number} className="phone-push">
              <span className="phone-push-logo" />
              <span className="phone-push-text">
                <b>{[words("roomsShort", { n: push.rooms }), push.district].filter(Boolean).join(" · ")}</b>
                <span>
                  {formatMoney(push.price_usd, locale)}{words("perMonth")}
                  {mark && <span className="phone-mark" data-kind={mark.kind}>{mark.text}</span>}
                </span>
              </span>
              <span className="phone-hint">{formatAge(push.seen_at, now, (unit, values) => words(ageKeys[unit], values))}</span>
            </div>
          );
        })}
      </div>
    </div>
  );
}
