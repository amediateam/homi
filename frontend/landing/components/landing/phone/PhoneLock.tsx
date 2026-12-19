import { displayTimeZone, type Locale } from "@homi/config";
import { useSyncExternalStore } from "react";

import { formatAge, formatLockDate, formatMoney } from "../../../lib/landing/format";
import { marketMark, type Words } from "../../../lib/landing/market";
import { DemoMarker } from "../../DemoMarker";
import { ageKeys } from "./PhoneCard";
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

export function LockTime({ clock, locale, fallback }: { clock: number | null; locale: Locale; fallback?: string }) {
  return (
    <>
      <span className="phone-lock-date">{clock !== null && formatLockDate(new Date(clock), locale)}</span>
      <span className="phone-lock-clock">{clock !== null ? clockFormat.format(clock) : fallback}</span>
    </>
  );
}

/** The picture in the story and the links in #live share the same price, mark and snapshot age. */
export function PushContent({ push, now, locale, words, brand }: {
  push: PhonePush;
  now: string | number;
  locale: Locale;
  words: Words;
  brand?: string;
}) {
  const mark = push.tone === "same" ? null : marketMark(push.tone, push.delta_pct, words);
  return (
    <>
      <span className="phone-push-logo" />
      <span className="phone-push-text">
        {brand && <strong>{brand}</strong>}
        <b>{[words(brand ? "flat" : "roomsShort", { n: push.rooms }), push.district].filter(Boolean).join(" · ")}</b>
        <span>
          {formatMoney(push.price_usd, locale)}{words("perMonth")}
          {mark && <span className="phone-mark" data-kind={mark.kind}>{mark.text}</span>}
        </span>
      </span>
      <span className="phone-hint">{formatAge(push.seen_at, now, (unit, values) => words(ageKeys[unit], values))}</span>
    </>
  );
}

/** The lock screen of v1 (LND-011). `shown` is the number of pushes, `null` while the phone is unlocked. */
export function PhoneLock({ locale, words, live, shown }: {
  locale: Locale;
  words: Words;
  live: PhoneLive;
  shown: number | null;
}) {
  const clock = useClock();
  // `latest` is newest first; the newest arrives last, at the bottom (BR-LND-014).
  const pushes = live.latest.toReversed().slice(0, shown ?? 0);

  return (
    <div className="phone-lock" data-shown={shown !== null || undefined}>
      <LockTime clock={clock} locale={locale} />
      {live.counter && <span className="phone-lock-counter">{live.counter}</span>}
      {(live.counter || pushes.length > 0) && <DemoMarker source={live.source} />}
      <div className="phone-pushes">
        {pushes.map((push) => (
          <div key={push.number} className="phone-push">
            <PushContent push={push} now={live.now ?? push.seen_at} locale={locale} words={words} />
          </div>
        ))}
      </div>
    </div>
  );
}
