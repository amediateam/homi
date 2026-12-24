"use client";

import { useEffect } from "react";

import { nav } from "@/lib/navigation/nav";
import { routes } from "@/lib/navigation/routes";
import { useReference } from "@/lib/reference/useReference";

import { SettingsSubPage } from "./SettingsSubPage";

/**
 * `/settings/cards` (WP-31, SCR-048) with its switched-off rule (WP-66; the pattern of `useOwnerOffRedirect`): while
 * the bot sends every card as «Классический» there is nothing to choose, so the address, loaded directly or reached
 * by a stale link, gives way to the settings tab with one `nav.replace` and renders nothing.
 *
 * Until the reference data is there the frame renders without its content (`CardStylePage` waits for the switch too):
 * the server render has no reference data, and its HTML holds the page. A failed read counts as off, unlike in the
 * owner form's rule: the page would stay empty.
 */
export function CardStyleRoute() {
  const { settled, richCardsEnabled } = useReference();
  const off = settled && !richCardsEnabled;

  useEffect(() => {
    if (off) {
      nav.replace(routes.settings());
    }
  }, [off]);

  return off ? null : <SettingsSubPage name="cards" />;
}
