import type { Locale } from "@homi/config";
import Image from "next/image";
import { type CSSProperties, useEffect, useMemo, useState } from "react";

import { landingAssets } from "../../../lib/brand";
import { exampleCards, examplePin } from "../../../lib/landing/examples";
import { formatMoney } from "../../../lib/landing/format";
import type { Words } from "../../../lib/landing/market";
import { declutter, mapSize, type PhonePins } from "../../../lib/landing/pins";
import { DemoMarker } from "../../DemoMarker";
import { PhoneCard } from "./PhoneFeed";

/** The map and its pins wait this long after the page's own load. */
const AFTER_LOAD_MS = 600;

function useAfterLoad(): boolean {
  const [ready, setReady] = useState(false);
  useEffect(() => {
    let timer = 0;
    const wait = () => {
      timer = window.setTimeout(() => setReady(true), AFTER_LOAD_MS);
    };
    if (document.readyState === "complete") wait();
    else window.addEventListener("load", wait, { once: true });
    return () => {
      window.clearTimeout(timer);
      window.removeEventListener("load", wait);
    };
  }, []);
  return ready;
}

function useRentPins(locale: Locale, wanted: boolean): PhonePins | null {
  const [pins, setPins] = useState<PhonePins | null>(null);
  useEffect(() => {
    if (!wanted) return;
    const abort = new AbortController();
    fetch(`/api/pins/?deal=rent&locale=${locale}`, { signal: abort.signal })
      .then((answer) => answer.ok ? answer.json() as Promise<PhonePins> : null)
      .then(setPins)
      // Without pins the map still shows the example flat.
      .catch(() => {});
    return () => abort.abort();
  }, [locale, wanted]);
  return pins;
}

const place = ({ x, y }: { x: number; y: number }) => ({ left: `${x}%`, top: `${y}%` });

export function PhoneMap({ locale, words, shown }: { locale: Locale; words: Words; shown: boolean }) {
  const ready = useAfterLoad();
  const rent = useRentPins(locale, ready);
  const example = exampleCards[0];
  const exampleLabel = formatMoney(example.price, locale);
  const pins = useMemo(() => {
    const label = (pin: { price_usd: number }) => formatMoney(pin.price_usd, locale);
    return declutter(rent?.pins ?? [], label, [{ at: examplePin, label: exampleLabel }]);
  }, [rent, locale, exampleLabel]);

  return (
    <div className="phone-map" data-shown={shown || undefined}>
      <div
        className="phone-map-plane"
        style={{ "--map-w": `${mapSize.width}px`, "--map-h": `${mapSize.height}px`, "--pin-x": examplePin.x / 100, "--pin-y": examplePin.y / 100 } as CSSProperties}
      >
        {ready && <Image src={landingAssets.map} width={mapSize.width} height={mapSize.height} alt="" unoptimized loading="eager" />}
        {pins.map((pin) => (
          <span key={pin.number} className="phone-pin" data-tone={pin.tone ?? undefined} style={place(pin)}>
            {formatMoney(pin.price_usd, locale)}
          </span>
        ))}
        <span className="phone-pin phone-pin-example" style={place(examplePin)}>{exampleLabel}</span>
      </div>
      <span className="phone-map-note">
        <DemoMarker source={rent?.source} />
        <span>© OpenStreetMap</span>
      </span>
      <div className="phone-map-card">
        <PhoneCard card={example} locale={locale} words={words} />
      </div>
    </div>
  );
}
