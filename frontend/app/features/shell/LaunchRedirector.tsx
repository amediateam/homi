"use client";

import { isLocale } from "@homi/config";
import { findCity } from "@homi/search";
import { usePathname, useSearchParams } from "next/navigation";
import { useLocale } from "next-intl";
import { useEffect, useRef } from "react";

import { gateState } from "@/features/gates/gateState";
import { needsCity, needsLanguage } from "@/features/gates/resolveGate";
import { useRadarsEnabled } from "@/features/radars/capability";
import { radarFeedHref } from "@/features/radars/radarReturn";
import { fetchRadarList } from "@/features/radars/useRadars";
import { track } from "@/lib/analytics/events";
import { consumeLaunch, launchForRedirect, launchGate, launchPending, launchTarget, trackLaunchTarget, useLaunchGate } from "@/lib/deeplinks/launch";
import { ownerLaunchFrom } from "@/lib/deeplinks/parse";
import { depth, normaliseAddress } from "@/lib/navigation/history";
import { nav } from "@/lib/navigation/nav";
import { matchRoute, routes } from "@/lib/navigation/routes";
import { useReference } from "@/lib/reference/useReference";
import { useSession } from "@/lib/session/SessionProvider";
import { lastSearchHref } from "@/lib/ui/shellState";

import { isLayerAddress } from "./shellVariant";

const LAUNCH_PARAMS = ["listing", "news", "owner", "radar", "from"];

/**
 * Whether `name` is a launch parameter: `listing`, `news` and `radar` always, `owner` only as `owner=new` and `from`
 * only as a source of the owner launch (`ownerLaunchFrom`). The search filter `owner=owners` and a radar's feed
 * (`from=radar`) stay in the address.
 */
function isLaunchParam(params: Pick<URLSearchParams, "get" | "has"> | null | undefined, name: string): boolean {
  if (name === "owner") {
    return params?.get(name) === "new";
  }
  if (name === "from") {
    return ownerLaunchFrom(params?.get(name)) !== null;
  }
  return params?.has(name) === true;
}

function cleanedLaunchAddress(url: URL): string | null {
  const keys = LAUNCH_PARAMS.filter((name) => isLaunchParam(url.searchParams, name));
  if (keys.length === 0) {
    return null;
  }
  for (const name of keys) {
    url.searchParams.delete(name);
  }
  return normaliseAddress(url.pathname + url.search);
}

/**
 * Opens the target of the launch link once the session is ready and the gate of WP-23 allows it (`25` §3.2,
 * TMA-010 … TMA-012): a filter launch replaces the address with the filtered feed. A listing (`start_param`
 * `l_<n>` or `?listing=`) is pushed over the feed, so Back returns to
 * the feed; `?news=pets` without a listing opens the filters on the pets section. An owner launch (WP-81, TMA-046:
 * `owner_new`, `owner-new`, `?owner=new`) pushes the form like a listing, and `o_<id>` the phone step of that draft
 * after its questionnaire (LB-APP-060); while the reference data says the cabinet is off (DEC-81) the target is
 * dropped, and the launch waits for the reference data before deciding. A form opened by the bot's greeting button
 * (`?from=greeting`, WP-93) or from a piece of news (`?from=news`, WP-94) reports `owner_entry` once. With
 * no listing, a radar launch can replace the address with the matching radar's feed after the pickers. A lookup without
 * a match falls through to the owner or news target. Launch parameters leave the address by a replace.
 * Each push waits for the preceding address to appear because two history changes in one tick collapse into one.
 * All of it waits until the page has the saved language: a layer pushed while `LocaleGuard` moves the page would keep
 * the address of the old locale (`isLayerAddress`). A layer the user opened meanwhile stays in the old language, so
 * nothing is waited for there.
 */
export function LaunchRedirector(): null {
  const { status, me } = useSession();
  const locale = useLocale();
  const gateVersion = useLaunchGate();
  const { loaded, settled, ownerEnabled, cities } = useReference();
  const radarsEnabled = useRadarsEnabled();
  const searchParams = useSearchParams();
  const pathname = usePathname();
  /** The pushes still to make, in order; each waits until the path `after` shows. */
  const pending = useRef<{ href: string; after: string }[]>([]);

  useEffect(() => {
    if (status !== "ready" || !launchGate()) {
      return;
    }
    const saved = me?.locale ?? "";
    const moves = isLocale(saved) && saved !== locale;
    if (moves && !(depth() > 0 && isLayerAddress(normaliseAddress(pathname)))) {
      return;
    }
    const launch = launchForRedirect();
    const { filter } = launch;
    if (filter !== null) {
      const pending = launchPending({ loaded, settled, cities });
      if (pending && !settled) {
        return;
      }
      const city = pending && loaded ? (cities.find(({ code }) => code === filter.city) ?? null) : null;
      const href = launchTarget(launch, city) ?? cleanedLaunchAddress(new URL(window.location.href));
      if (consumeLaunch({ city }) && href !== null) {
        nav.replace(href);
      }
      return;
    }
    const radarId = launch.listingNumber === null ? launch.radarId?.toUpperCase() : undefined;
    const owner = launch.listingNumber === null && launch.owner !== null;
    const openRadar = radarId !== undefined && radarsEnabled;
    // The pickers that will show (the gates' own rules: no city page with one city or none), not `me`'s flags — a
    // launch whose city page never shows would wait for ever.
    const user = me ?? null;
    const pickersDone = !needsLanguage(user, gateState.localePicked) && !needsCity(user, cities.length, gateState.cityPicked);
    if (radarId !== undefined && (!settled || !pickersDone)) {
      return;
    }
    if (!openRadar && owner && (!loaded || !pickersDone)) {
      return;
    }
    if (!consumeLaunch({ radar: openRadar })) {
      return;
    }
    const url = new URL(window.location.href);
    const address = normaliseAddress(url.pathname + url.search);
    const cleaned = cleanedLaunchAddress(url);
    const openLaunchTarget = () => {
      const found = owner && !ownerEnabled ? null : launchTarget(launch);
      if (found !== null && launch.owner?.kind === "new" && launch.owner.from !== undefined) {
        track("owner_entry", { src: launch.owner.from });
      }
      // Open the questionnaire before its phone step, or the listing before its request sheet, so Back works.
      const route = found === null ? null : matchRoute(found);
      const pushes =
        found === null
          ? []
          : route?.route === "owner" && route.step === "phone"
            ? [routes.ownerForm(route.id), found]
            : launch.contact && route?.route === "listing"
              ? [found, routes.listingContact(Number(route.number))]
              : [found];
      const chain = (start: string) => pushes.map((href, index) => ({ href, after: index === 0 ? start : pushes[index - 1]!.split("?")[0]! }));
      if (cleaned === null) {
        const [first, ...rest] = chain("");
        pending.current = rest;
        if (first !== undefined) {
          nav.push(first.href);
        }
        return;
      }
      pending.current = chain(cleaned.split("?")[0]!);
      nav.replace(cleaned);
    };
    if (openRadar) {
      void fetchRadarList().then((radars) => {
        // A slow lookup must not override a navigation that happened while it was in flight.
        if (!launchGate() || normaliseAddress(window.location.pathname + window.location.search) !== address) {
          return;
        }
        const radar = radars?.find((item) => item.id.toUpperCase() === radarId);
        if (radar === undefined) {
          trackLaunchTarget(launch);
          openLaunchTarget();
          return;
        }
        const href = radarFeedHref(radar, lastSearchHref(), findCity(cities, radar.filters.city), { fromRadar: false });
        if (href !== address) {
          nav.replace(href);
        }
      });
      return;
    }
    openLaunchTarget();
  }, [status, gateVersion, loaded, settled, ownerEnabled, radarsEnabled, me, cities, locale, pathname]);

  useEffect(() => {
    const next = pending.current[0];
    if (next === undefined || LAUNCH_PARAMS.some((name) => isLaunchParam(searchParams, name)) || normaliseAddress(pathname ?? "/") !== next.after) {
      return;
    }
    pending.current = pending.current.slice(1);
    nav.push(next.href);
  }, [searchParams, pathname]);

  return null;
}
