import { type SearchFilters, type SearchRules, toApiQuery } from "@homi/search";

import { bffFetch } from "@/lib/api/browser";

import { type LiveFlow, normalizeFlow } from "./flow";

/**
 * `GET /listings/flow` once, through `/bff` (both session modes), with the query of the filters sheet's forecast
 * (`toApiQuery` with `rules`): the one reader of the follow nudge (WP-30) and the noisy-radar checks of WP-65 (the
 * feed's radar card, the return banner, the new-radar sheet's first «Включить радар»). A failed or malformed answer
 * and a thrown error — an abort included — give `null`, which is no flow and never noisy.
 */
export async function readFlow(filters: SearchFilters, rules: Partial<SearchRules>, signal?: AbortSignal): Promise<LiveFlow | null> {
  try {
    const result = await bffFetch<unknown>("listings/flow", { query: toApiQuery(filters, { rules }), signal });
    return result.ok ? normalizeFlow(result.data) : null;
  } catch {
    return null;
  }
}
