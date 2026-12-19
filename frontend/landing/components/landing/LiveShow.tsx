"use client";

import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";
import { type CSSProperties, type ReactNode, useEffect, useRef, useState } from "react";

import { formatNumber } from "../../lib/landing/format";
import { listingUrl } from "../../lib/links/telegram";
import { BotLink } from "../BotLink";
import type { PhonePush } from "./phone/PhoneDemo";
import { LockTime, PushContent } from "./phone/PhoneLock";

const threshold = 0.35;

/** BR-LND-014. Pause the sequence below the threshold, including when the page is backgrounded. */
function useLiveShow(total: number) {
  const section = useRef<HTMLElement>(null);
  const [shown, setShown] = useState<number | null>(null);
  const [clock, setClock] = useState<number | null>(null);
  const [elapsed, setElapsed] = useState(0);
  const [animateCount, setAnimateCount] = useState(false);

  useEffect(() => {
    const target = section.current;
    if (!target) return;
    const motion = window.matchMedia?.("(prefers-reduced-motion: reduce)");
    const start = performance.now();
    let visible = false;
    let sent = 0;
    let counted = false;
    let tick: number | undefined;
    let drip: number | undefined;

    function refresh() {
      setClock(Date.now());
      // Only elapsed time advances the snapshot. Changing the device clock must not age a listing.
      setElapsed(performance.now() - start);
    }

    function stop() {
      window.clearInterval(tick);
      window.clearInterval(drip);
    }

    function play() {
      stop();
      if (!visible || document.hidden) {
        setAnimateCount(false);
        return;
      }
      refresh();
      tick = window.setInterval(refresh, 30_000);
      if (motion?.matches) sent = total;
      else if (!sent && total) sent = 1;
      setShown(sent);
      if (sent < total) {
        drip = window.setInterval(() => {
          setShown(++sent);
          if (sent === total) window.clearInterval(drip);
        }, 1000);
      }

      setAnimateCount(!counted && !motion?.matches);
      counted = true;
    }

    function update(next: boolean) {
      if (visible === next) return;
      visible = next;
      play();
    }

    const observer = typeof IntersectionObserver === "undefined" ? null : new IntersectionObserver((entries) => {
      if (!section.current) return;
      const entry = entries[entries.length - 1];
      update(entry.isIntersecting && entry.intersectionRatio >= threshold);
    }, { threshold });
    function measure() {
      const { top, bottom, height } = target!.getBoundingClientRect();
      update(height > 0 && Math.min(bottom, innerHeight) - Math.max(top, 0) >= height * threshold);
    }
    if (observer) observer.observe(target);
    else {
      measure();
      window.addEventListener("scroll", measure, { passive: true });
      window.addEventListener("resize", measure);
    }
    document.addEventListener("visibilitychange", play);
    motion?.addEventListener("change", play);
    return () => {
      stop();
      observer?.disconnect();
      window.removeEventListener("scroll", measure);
      window.removeEventListener("resize", measure);
      document.removeEventListener("visibilitychange", play);
      motion?.removeEventListener("change", play);
    };
  }, [total]);

  return { section, shown, clock, elapsed, animateCount };
}

/** BR-LND-007. Only the number re-renders at frame rate, not the date and every push. */
function CountUp({ count, locale, animate }: { count: number; locale: Locale; animate: boolean }) {
  const [value, setValue] = useState(0);
  useEffect(() => {
    if (!animate) return;
    const from = performance.now();
    function step(at: number) {
      const progress = Math.max(0, Math.min(1, (at - from) / 1200));
      setValue(Math.round(count * (1 - (1 - progress) ** 3)));
      if (progress < 1) frame = requestAnimationFrame(step);
    }
    let frame = requestAnimationFrame(step);
    return () => cancelAnimationFrame(frame);
  }, [count, animate]);

  return <b>{formatNumber(animate ? value : count, locale)}</b>;
}

export function LiveShow({ locale, brand, botUsername, logo, latest, example, now, count, suffix, children }: {
  locale: Locale;
  brand: string;
  botUsername: string;
  logo: string;
  latest: PhonePush[];
  example: PhonePush | null;
  now: string | null;
  count: number | null;
  suffix: string | null;
  children: ReactNode;
}) {
  const words = useTranslations("phone");
  const { section, shown, clock, elapsed, animateCount } = useLiveShow(latest.length);
  const pushes = shown === null || !now ? (example ? [example] : []) : latest.slice(0, shown);
  const ageAt = now ? Date.parse(now) + elapsed : null;

  return (
    <section id="live" className="landing-section live" ref={section} aria-labelledby="live-title">
      <div className="landing-width live-row">
        <div>
          {children}
          {count !== null && <p id="live-count"><CountUp count={count} locale={locale} animate={animateCount} /> {suffix}</p>}
        </div>
        <div className="live-device">
          <div className="phone" style={{ "--logo": `url("${logo}")` } as CSSProperties}>
            <div className="phone-screen">
              <div className="phone-lock" data-shown="">
                <LockTime locale={locale} clock={clock} fallback="9:41" />
                <div className="phone-pushes">
                  {pushes.map((push) => {
                    const href = listingUrl(botUsername, push.number);
                    const content = <PushContent push={push} now={ageAt ?? push.seen_at} locale={locale} words={words} brand={brand} />;
                    return href
                      ? <a key={push.number} className="live-push" href={href}>{content}</a>
                      : <BotLink key={push.number} className="live-push" botUsername={botUsername} tagFromLocation>{content}</BotLink>;
                  })}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
