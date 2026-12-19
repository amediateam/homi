import type { Locale } from "@homi/config";
import type { SourceDriver } from "@homi/types";
import { useEffect, useRef, useState } from "react";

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

/** Remember the first demand even if the visitor leaves the map during the post-load delay. */
export function usePins(locale: Locale, deal: LandingDeal, wanted: boolean, ready = true): DealPins {
  const url = `/api/pins/?deal=${deal}&locale=${locale}`;
  const [results, setResults] = useState<Record<string, DealPins>>({});
  // A null entry is waiting for the delay. A started request belongs to the phone until unmount.
  const requested = useRef(new Map<string, AbortController | null>());
  useEffect(() => {
    const requests = requested.current;
    return () => {
      for (const request of requests.values()) request?.abort();
      requests.clear();
    };
  }, []);
  useEffect(() => {
    const requests = requested.current;
    if (wanted && !requests.has(url)) requests.set(url, null);
    if (!ready || requests.get(url) !== null) return;
    const abort = new AbortController();
    requests.set(url, abort);
    fetch(url, { signal: abort.signal })
      .then((answer) => answer.ok ? answer.json() as Promise<PhonePins> : null)
      .then((answer) => {
        if (!answer || abort.signal.aborted) return;
        const { source, pins } = answer;
        const flats = pins.map((pin) => ({ ...pin, deal, source }));
        setResults((previous) => ({ ...previous, [url]: { source, flats } }));
      })
      .catch(() => {});
  }, [url, deal, wanted, ready]);
  return results[url] ?? NONE;
}
