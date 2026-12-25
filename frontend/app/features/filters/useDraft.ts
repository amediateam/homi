"use client";

import { normalizeFilters, type SearchFilters } from "@homi/search";
import { useCallback, useState } from "react";

export interface DraftApi {
  /** The filters being edited; always normalised, so no key is ever `undefined` (LB-APP-007). */
  draft: SearchFilters;
  /** Merges `patch` into the draft, then normalises the result. */
  update: (patch: Partial<SearchFilters>) => void;
  /** The whole draft, normalised («Сбросить», a relax option); keeps `relaxed`. */
  replace: (filters: unknown) => void;
  /** The code of the relax option last taken, sent with a later subscribe or save (WP-30). */
  relaxed: string | null;
  setRelaxed: (code: string | null) => void;
  /** The draft's city is not the one it was given: the user picked it, or took a relax option that carries it. */
  cityPicked: boolean;
}

interface DraftState {
  draft: SearchFilters;
  /** The user edited it. */
  edited: boolean;
  /** The city the draft was given, by its seed or by following the fallback city. */
  givenCity: string;
  /** The city of `initial` the draft last answered to. */
  seenCity: string;
}

function seeded(initial: SearchFilters): DraftState {
  const draft = normalizeFilters(initial);
  return { draft, edited: false, givenCity: draft.city, seenCity: initial.city };
}

/** A place chosen in the draft's city: it means nothing in another one. */
function hasPlace(filters: SearchFilters): boolean {
  return filters.districts.length > 0 || filters.zones.length > 0 || filters.polygon !== null;
}

/**
 * The local draft of a filters sheet (WP-25, `25` §3.2): the sheet edits it and the address sees it only on apply.
 * `initial` seeds it once; a fresh open starts from the address because the form is keyed on the router's
 * `bfcacheId`, which remounts it. Every change goes through `normalizeFilters` (fix of LB-APP-007, owned by WP-22), so
 * what the count, the comparison and the apply read is a complete filter set. A replaced draft without a city — a relax
 * option of the server lacking one — keeps the draft's city instead of falling back to Tashkent (SEC-REQ-017: server
 * filters are re-normalised before use).
 *
 * `moveCity` is given while the city of `initial` is only the fallback of an address without one, which may still
 * change (the saved city after the hydration render, the profile's after the sign-in, KI-54): an unedited draft then
 * starts over from `initial`; an edited one keeps its edits and moves to the new city with `moveCity`, unless the user
 * picked its city or a place in it, which keeps the draft as it is.
 */
export function useDraft(initial: SearchFilters, moveCity?: (draft: SearchFilters, city: string) => SearchFilters): DraftApi {
  const [state, setState] = useState(() => seeded(initial));
  const [relaxed, setRelaxed] = useState<string | null>(null);

  let current = state;
  if (moveCity !== undefined && initial.city !== state.seenCity) {
    if (!state.edited) {
      current = seeded(initial);
    } else if (state.draft.city !== state.givenCity || hasPlace(state.draft)) {
      current = { ...state, seenCity: initial.city };
    } else {
      const draft = moveCity(state.draft, initial.city);
      current = { draft, edited: true, givenCity: draft.city, seenCity: initial.city };
    }
    setState(current);
  }

  const update = useCallback((patch: Partial<SearchFilters>) => {
    setState((before) => ({ ...before, edited: true, draft: normalizeFilters({ ...before.draft, ...patch }) }));
  }, []);

  const replace = useCallback((filters: unknown) => {
    setState((before) => ({ ...before, edited: true, draft: normalizeFilters(filters, { fallbackCity: before.draft.city }) }));
  }, []);

  return { draft: current.draft, update, replace, relaxed, setRelaxed, cityPicked: current.draft.city !== current.givenCity };
}
