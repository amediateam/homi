"use client";

import { filtersKey, type SearchFilters, type SearchRules } from "@homi/search";
import { useEffect, useLayoutEffect, useRef, useState } from "react";

import { useRadarsEnabled } from "@/features/radars/capability";
import { isNoisyFlow } from "@/features/radars/noisy";
import { track } from "@/lib/analytics/events";
import { currentAddress } from "@/lib/navigation/address";
import { useLayerState } from "@/lib/navigation/useLayerState";
import { tg } from "@/lib/telegram";

import { readFlow } from "./readFlow";
import type { LiveFlow } from "./useLiveStats";

/** The value of the `step` layer that shows «Уточним радар». */
export const NARROW_STEP = "narrow";

export interface NarrowStepOptions {
  /** Only the new-radar sheet (`radar-new`) has the step; elsewhere `submit` creates at once and nothing is tracked. */
  enabled: boolean;
  draft: SearchFilters;
  /** The create of today (`onSubscribe(draft, relaxed)`); the hook calls the one of the latest render. */
  create: () => void;
  /** `useLiveStats().flow` of the draft: the fallback of a failed check, the per-day rate of the subtitle. */
  flow: LiveFlow | null;
  /** `searchRules(flags)`: the check reads the flow with the footer's query. */
  rules: Partial<SearchRules>;
  /** The step was opened by a tap: the form scrolls its body to the top. */
  onShow: () => void;
}

export interface NarrowStep {
  /** The step shows: the address holds `step=narrow` (and the form is a new radar). */
  shown: boolean;
  /** The draft equals the one the step was entered with: the button reads «Включить как есть». */
  untouched: boolean;
  /** The per-day rate at the step's entry, frozen once the draft is touched (legacy `narrowRate`); 0 until known. */
  rate: number;
  /** The first tap's check of the flow is on its way: the button shows its spinner and takes no tap. */
  checking: boolean;
  /** «Включить радар» / «Включить как есть»: the check on the first tap, then `create` unless the step opens. */
  submit: () => void;
  /** The header arrow: back to the full sheet. */
  leave: () => void;
}

/** The `step` of the address now: pushed layers reach `window.location` before the router's search parameters. */
const stepInAddress = (): string | null => new URLSearchParams(window.location.search).get("step");

const perDayOf = (flow: LiveFlow | null): number => (flow !== null && flow.days > 0 ? flow.week / flow.days : 0);

/**
 * The step «Уточним радар» of the new-radar sheet (WP-65, BR-APP-130, legacy `FiltersSheet.jsx` `narrow`): a radar
 * that would send 15 or more listings a day (`isNoisyFlow`) is not created at once.
 *
 * - The step shows exactly while the address holds `step=narrow` (a layer of `useLayerState`). A sheet opened with it
 *   (the feed's radar card, the return banner and the follow nudge on a noisy search) shows the step from the start
 *   and sends `narrow_step_shown` once per mount, once radars are known to be on — not in the server HTML of a direct
 *   load before the reference data, and never while radars are off, when the sheet gives way to the tab (DEC-51); a
 *   copy hidden and shown again with its cached route sends nothing more. Telegram's Back then leaves the sheet whole
 *   (DEC-131), as legacy's `askFirst`; at depth 0 (a reload) `parentOf` gives the tab for the same reason.
 * - While radars are not known to be on (DEC-51: no reference data, or switched off) a tap only creates, as before
 *   WP-65: no check, no step, no event.
 * - The first «Включить радар» of a sheet without it reads `GET /listings/flow` afresh (`readFlow`, no abort; a failed
 *   read takes the live flow), the button busy meanwhile. Noisy → a light impact, the step opens as a pushed layer
 *   (Back returns to the full sheet), `narrow_step_shown`, nothing is created. Otherwise `create` runs. The step is
 *   offered at most once per opening: after it showed, every tap creates without a check. An answer that comes after
 *   the copy was hidden does nothing; one that comes after the address changed (the user left, or opened the city
 *   picker) puts the button back to rest and does nothing else — no step, no event, no create (as `useSheetRequest`).
 *   The answer acts on the latest draft (a chip tapped while the button was busy counts — for the create and for the
 *   step's untouched state), not on the draft of the tap as legacy's closure does.
 * - «Включить как есть» is the button while the draft equals the one of the step's entry (`filtersKey`, so a chip
 *   taken and taken back is untouched again); its tap sends `narrow_step_skipped` before the create (DEC-132). A
 *   narrowed create sends no event, as legacy.
 * - The header arrow: `back()` on a step opened by a tap; on a step that came with the address, the parameter is
 *   dropped in place (`drop`, shallow), so the full sheet shows with its draft and Back still closes the sheet.
 */
export function useNarrowStep({ enabled, draft, create, flow, rules, onShow }: NarrowStepOptions): NarrowStep {
  const layer = useLayerState("step");
  const shown = enabled && layer.value === NARROW_STEP;
  const [withAddress] = useState(shown);
  const [asked, setAsked] = useState(withAddress);
  const [from, setFrom] = useState<string | null>(() => (withAddress ? filtersKey(draft) : null));
  const [checking, setChecking] = useState(false);
  const [rate, setRate] = useState(0);
  const sentOnMount = useRef(false);
  const radarsOn = useRadarsEnabled();
  const waiting = useRef<object | null>(null);
  /** The latest render's draft, flow and create: an answer acts on what the sheet holds when it arrives. */
  const latest = useRef({ draft, flow, create, onShow });
  useLayoutEffect(() => {
    latest.current = { draft, flow, create, onShow };
  });

  const key = filtersKey(draft);
  const untouched = shown && from === key;
  const perDay = perDayOf(flow);
  // The subtitle keeps the rate the user came in with (adjusted while rendering, not in an effect).
  if (untouched && perDay >= 1 && perDay !== rate) {
    setRate(perDay);
  }

  useEffect(() => {
    if (withAddress && radarsOn && !sentOnMount.current) {
      sentOnMount.current = true;
      track("narrow_step_shown");
    }
  }, [withAddress, radarsOn]);

  useLayoutEffect(
    () => () => {
      waiting.current = null;
      setChecking(false);
    },
    [],
  );

  const submit = () => {
    if (checking) {
      return;
    }
    if (!enabled || !radarsOn) {
      // Radars not known to be on (DEC-51): no check, no event; the create meets the API's `403` as before WP-65.
      create();
      return;
    }
    if (!asked) {
      const ticket = {};
      const at = currentAddress();
      waiting.current = ticket;
      setChecking(true);
      void readFlow(draft, rules).then((fresh) => {
        if (waiting.current !== ticket) {
          return;
        }
        waiting.current = null;
        setChecking(false);
        if (currentAddress() !== at) {
          return;
        }
        const now = latest.current;
        if (!isNoisyFlow(fresh ?? now.flow)) {
          now.create();
          return;
        }
        tg.haptic.impact("light");
        setAsked(true);
        setFrom(filtersKey(now.draft));
        layer.open(NARROW_STEP);
        now.onShow();
        track("narrow_step_shown");
      });
      return;
    }
    if (stepInAddress() === NARROW_STEP && from === key) {
      track("narrow_step_skipped");
    }
    create();
  };

  const leave = () => {
    if (withAddress) {
      layer.drop();
    } else {
      layer.close();
    }
  };

  return { shown, untouched, rate, checking, submit, leave };
}
