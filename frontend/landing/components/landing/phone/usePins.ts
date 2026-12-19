import type { Locale } from "@homi/config";
import type { SourceDriver } from "@homi/types";
import { useEffect, useState } from "react";

import type { LandingDeal } from "../../../lib/landing-data";
import type { Flat, PhonePins } from "../../../lib/landing/pins";

/** The map and its pins wait this long after the page's own load. */
const AFTER_LOAD_MS = 600;

export function useAfterLoad(): boolean {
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

export type DealPins = { source?: SourceDriver; flats: readonly Flat[] };
const NONE: DealPins = { flats: [] };

/** The pins of one deal, asked for once it is `wanted`. Without an answer the phone keeps its examples. */
export function usePins(locale: Locale, deal: LandingDeal, wanted: boolean): DealPins {
  const [pins, setPins] = useState(NONE);
  // Keep the preload alive when the visitor switches to the list, and reuse it on the next deal change.
  const [requested, setRequested] = useState(wanted);
  if (wanted && !requested) setRequested(true);
  useEffect(() => {
    if (!requested) return;
    const abort = new AbortController();
    fetch(`/api/pins/?deal=${deal}&locale=${locale}`, { signal: abort.signal })
      .then((answer) => answer.ok ? answer.json() as Promise<PhonePins> : null)
      .then((answer) => answer && setPins({ source: answer.source, flats: answer.pins.map((pin) => ({ ...pin, deal })) }))
      .catch(() => {});
    return () => abort.abort();
  }, [locale, deal, requested]);
  return pins;
}
