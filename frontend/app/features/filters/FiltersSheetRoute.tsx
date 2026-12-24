"use client";

import { useSavePhase } from "@homi/ui";
import { defaultFilters, normalizeSort, type SearchFilters, sortOptions, toSearchParams } from "@homi/search";
import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useLayoutEffect, useRef, useState, useSyncExternalStore } from "react";

import { useSaveCity } from "@/features/city/useCityPick";
import { useSubscribe } from "@/features/radars/subscribe";
import type { RoutePresentation } from "@/features/shell/RouteSheet";
import { usePathname } from "@/i18n/navigation";
import { reportError } from "@/lib/errors/report";
import { devFlags } from "@/lib/flags";
import { currentAddress } from "@/lib/navigation/address";
import { closeThen } from "@/lib/navigation/closeThen";
import { matchRoute, routes } from "@/lib/navigation/routes";
import { useBack } from "@/lib/navigation/useBack";
import { refreshCitiesStats, useReference } from "@/lib/reference/useReference";
import { searchRules } from "@/lib/search/rules";
import { useSearchState } from "@/lib/search/useSearchState";
import { tg } from "@/lib/telegram";
import { requestDraw } from "@/lib/ui/shellState";

import { applyFilters } from "./applyFilters";
import { FiltersForm } from "./FiltersForm";

/** The search sheet has no «Сохранить»: that is the radar editor's (WP-30). */
const noSave = (): void => undefined;

/** The `@sheet` copies of the filters sheet shown now, each counted while it renders (as `RadarCreateSheet` does). */
let layerCopies = 0;
const layerListeners = new Set<() => void>();

function countLayerCopy(change: 1 | -1): void {
  layerCopies += change;
  for (const listener of layerListeners) {
    listener();
  }
}

function subscribeLayerCopies(listener: () => void): () => void {
  layerListeners.add(listener);
  return () => layerListeners.delete(listener);
}

const layerCopyShown = (): boolean => layerCopies > 0;

/**
 * `take()` is `true` once per showing of the sheet (WP-25 review P-2): «Обвести на карте» leaves through `closeThen`,
 * whose Back step lands only with its `popstate`, so a second tap before that would step back twice and close what
 * lies below. The address changing, or the sheet being hidden or left, takes the action again (as `useCityPick`).
 */
function useOncePerShowing(address: string): () => boolean {
  const taken = useRef(false);
  useLayoutEffect(() => {
    taken.current = false;
    return () => {
      taken.current = false;
    };
  }, [address]);
  return () => {
    if (taken.current) {
      return false;
    }
    taken.current = true;
    return true;
  };
}

/**
 * The full filters sheet at `/filters` (SCR-014, WP-25): `FiltersForm` in search mode over the live search of the
 * address (`useSearchState`), keyed on the router's `bfcacheId`, so that every open starts from the address while the
 * nested `pick=city` layer and back/forward keep the draft, and the one place its flags are read
 * (`searchRules(devFlags)`, `dev021OneFlowVocabulary`). On an address without a city the fallback city may arrive or
 * change while the sheet is up: the form follows it and stays mounted with the user's edits (`cityFallback`, KI-54).
 *
 * - Opening refreshes the cities' statistics once (legacy did on every open), errors ignored.
 * - `focus=pets` (BR-APP-057, legacy `useAppBootstrap.js:114-123`): a search that is not long-term rent — daily rent
 *   included — starts from the long-term defaults of its city; the form scrolls to the pets section.
 * - «Показать …»: a medium impact; the draft's city saved when the nested picker changed it (`useSaveCity`), never
 *   one the draft was only given; then `applyFilters` to the map with `from=map`, else to the feed — the sort kept
 *   only where the city still offers it.
 * - «Включить радар»: `useSubscribe().subscribe(draft, "filters", relaxed, { scope })` while the button is disabled
 *   (WP-30): on success the sheet closes without applying and the toast shows over the feed; on failure it stays and
 *   the toast shows inside it. The sheet's address is read at the tap (`currentAddress()`): when the answer finds the
 *   user elsewhere (×, Back, «Показать», a listing), the sheet is gone already — success does not step back once more
 *   (it would leave the page the user went to), and a failure's toast shows in the app's host, not in a closed sheet.
 * - «Обвести на карте»: the city saved when it changed, `requestDraw()`, then `closeThen` to the map with the draft
 *   without districts and zones and no `draw` parameter (the map opens drawing as a pushed layer, WP-28); once per
 *   showing of the sheet.
 *
 * ×, the backdrop, the drag and Telegram's Back close without a change (`RouteSheet`).
 *
 * The standalone copy (a direct load) yields while a `@sheet` copy shows (KI-66): a directly loaded
 * `/filters?pick=city` closes its picker at depth 0 by replacing the address without `pick`, which Next intercepts into
 * `@sheet` while the `children` slot keeps this copy, so two sheets and their dims would stack.
 */
export function FiltersSheetRoute({ presentation }: { presentation: RoutePresentation }) {
  const layerShown = useSyncExternalStore(subscribeLayerCopies, layerCopyShown, () => false);
  const { bfcacheId } = useRouter();
  const address = useSearchParams();
  // Only at the sheet's own address: a copy kept hidden with its route reads the address of the page shown instead.
  const own = matchRoute(usePathname()).route === "filters";
  const { filters, sort } = useSearchState();
  const { findCity } = useReference();
  const { back } = useBack();
  const saveCity = useSaveCity();
  const { subscribe } = useSubscribe();
  const [submitting, setSubmitting] = useState(false);
  const savePhase = useSavePhase();
  const rules = searchRules(devFlags);
  const focus = address?.get("focus") ?? null;
  const target = address?.get("from") === "map" ? routes.map : routes.feed;
  const takeDraw = useOncePerShowing(address?.toString() ?? "");

  useEffect(() => {
    void refreshCitiesStats();
  }, []);

  useLayoutEffect(() => {
    if (presentation !== "layer") {
      return undefined;
    }
    countLayerCopy(1);
    return () => countLayerCopy(-1);
  }, [presentation]);

  if (presentation === "standalone" && layerShown) {
    return null;
  }

  const initial = focus === "pets" && filters.deal !== "rent_long" ? defaultFilters("rent_long", filters.city) : filters;

  const keepCity = (draft: SearchFilters, cityPicked: boolean) => {
    if (cityPicked && draft.city !== filters.city) {
      saveCity(draft.city);
    }
  };

  const apply = (draft: SearchFilters, cityPicked: boolean) => {
    tg.haptic.impact("medium");
    keepCity(draft, cityPicked);
    void applyFilters(draft, { sort, target, city: findCity(draft.city), rules });
  };

  const subscribeDraft = (draft: SearchFilters, relaxed: string | null) => {
    if (submitting) {
      return;
    }
    setSubmitting(true);
    savePhase.setPhase("busy");
    const at = currentAddress();
    const here = () => currentAddress() === at;
    // The tick only while the sheet still shows: a sheet the user already left has no button to draw it on.
    const confirm = () => (here() ? savePhase.confirm() : Promise.resolve());
    void subscribe(draft, "filters", relaxed, { scope: () => (here() ? "sheet" : "app"), confirm }).then(
      (result) => {
        setSubmitting(false);
        if (result.ok && here()) {
          back();
        } else {
          savePhase.setPhase("idle");
        }
      },
      (error: unknown) => {
        setSubmitting(false);
        savePhase.setPhase("idle");
        reportError(error, { kind: "error", where: "subscribe" });
      },
    );
  };

  const draw = (cleared: SearchFilters, cityPicked: boolean) => {
    if (!takeDraw()) {
      return;
    }
    keepCity(cleared, cityPicked);
    requestDraw();
    const kept = normalizeSort(sort, sortOptions(cleared, findCity(cleared.city)));
    void closeThen(routes.map(toSearchParams(cleared, kept)));
  };

  return (
    <FiltersForm
      key={bfcacheId}
      mode="search"
      initial={initial}
      cityFallback={own && address?.get("city") !== filters.city}
      focus={focus}
      presentation={presentation}
      route="filters"
      rules={rules}
      oneVocabulary={devFlags.dev021OneFlowVocabulary}
      onApply={apply}
      onSubscribe={subscribeDraft}
      onSave={noSave}
      onDraw={draw}
      submitting={submitting}
      phase={savePhase.phase}
    />
  );
}
