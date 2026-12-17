"use client";

import type { Locale } from "@homi/config";
import type { SourceDriver } from "@homi/types";
import { Heart, RadarIcon, Search, Settings } from "@homi/ui";
import { useTranslations } from "next-intl";
import { type CSSProperties, type MouseEvent, useCallback, useEffect, useMemo, useReducer, useRef, useState } from "react";

import type { LandingLiveData } from "../../../lib/landing-data";
import { exampleCards } from "../../../lib/landing/examples";
import { formatMoney } from "../../../lib/landing/format";
import type { Words } from "../../../lib/landing/market";
import { pickFlats, roomsLabel } from "../../../lib/landing/phoneFilters";
import { phoneReducer, type PhoneTab, phoneTabs, scriptedView, startView } from "../../../lib/landing/phoneView";
import type { Flat } from "../../../lib/landing/pins";
import { FEED_SCROLLED, filterBeat } from "../../../lib/motion/scene";
import { useStory } from "../story/StoryStage";
import { PhoneContext } from "./phoneContext";
import { PhoneFeed } from "./PhoneFeed";
import { PhoneFilters } from "./PhoneFilters";
import { PhoneLock } from "./PhoneLock";
import { PhoneMap } from "./PhoneMap";
import { PhoneTabScreen } from "./PhoneTabs";
import { DemoFinger, ScriptCursor } from "./PhoneTaps";
import { useMapPan } from "./useMapPan";
import { useAfterLoad, usePins } from "./usePins";

export type PhonePush = {
  number: number;
  rooms: number;
  price_usd: number;
  delta_pct: number | null;
  tone: string | null;
  district: string | null;
  seen_at: string;
};

/** What the phone needs from `/landing/live`; the server picks it so that nothing else reaches the browser. */
export type PhoneLive = {
  source: SourceDriver | null;
  now: string | null;
  latest: PhonePush[];
  sheet: LandingLiveData["sheet"] | null;
  counter: string | null;
};

/** The most cards of the live list. */
const FEED_SIZE = 30;
const [example] = exampleCards;
const tabIcons: Record<PhoneTab, typeof Heart> = { search: Search, favorites: Heart, radar: RadarIcon, settings: Settings };
const tabWords: Record<PhoneTab, string> = {
  search: "tabSearch",
  favorites: "tabFavorites",
  radar: "tabRadar",
  settings: "tabSettings",
};

/**
 * The Mini App on a phone (LND-006, LND-008). During the show it is a picture: `role="img"` with an inert screen. Once
 * the story is live the same screens answer the visitor (D37).
 */
export function PhoneDemo({ locale, label, live: data, logo, botUsername }: {
  locale: Locale;
  label: string;
  live: PhoneLive;
  logo: string;
  botUsername: string;
}) {
  const t = useTranslations("phone");
  const words: Words = (key, values) => t(key, values);
  const { scene, mode, live, plays, pushes } = useStory();
  const step = scene?.step ?? "feed";
  const [own, dispatch] = useReducer(phoneReducer, startView);
  const [entered, setEntered] = useState<string | null>(null);
  const [touched, setTouched] = useState(false);

  // The visitor takes the phone over with the screen of the step that is on.
  const entry = live ? `${step} ${plays}` : null;
  if (entry !== entered) {
    setEntered(entry);
    if (entry === null) setTouched(true);
    else if (step === "feed" || step === "filters" || step === "map") dispatch({ type: "enter", step });
  }

  const view = live ? own : scriptedView(scene);
  const { tab, map, sheet, filters } = view;
  const ready = useAfterLoad();
  const rent = usePins(locale, "rent", ready);
  const sale = usePins(locale, "sale", ready && live && (map || filters.deal === "sale"));
  const pins = filters.deal === "rent" ? rent : sale;
  // In the show the map has all its prices, whatever the sheet has chosen.
  const wanted = live ? filters : startView.filters;
  const picked = useMemo(() => pickFlats(pins.flats, wanted), [pins, wanted]);
  const onMap = useMemo(() => [...pickFlats([example], wanted), ...picked], [picked, wanted]);
  const inFeed = useMemo(() => {
    if (!live) return exampleCards;
    const flats = pins.flats.length > 0 ? picked : pickFlats(exampleCards, wanted);
    return flats.toSorted((a, b) => a.age_min - b.age_min).slice(0, FEED_SIZE);
  }, [live, pins, picked, wanted]);

  const screen = useRef<HTMLDivElement>(null);
  const plane = useRef<HTMLDivElement>(null);
  const sheetElement = useRef<HTMLDivElement>(null);
  const opener = useRef<HTMLElement | null>(null);
  const pan = useMapPan(plane);
  const choose = useCallback((flat: Flat) => dispatch({ type: "choose", flat }), []);

  // The focus goes into the sheet with the visitor and back to the button that opened it.
  useEffect(() => {
    if (!opener.current) return;
    if (sheet) {
      sheetElement.current?.focus({ preventScroll: true });
    } else {
      opener.current.focus({ preventScroll: true });
      opener.current = null;
    }
  }, [sheet]);
  function openSheet({ currentTarget }: MouseEvent<HTMLElement>) {
    opener.current = currentTarget;
    dispatch({ type: "sheet", open: true });
  }

  const finger = live && mode !== "still" && !touched && map && !sheet && tab === "search" && rent.flats.length > 0;
  const stopFinger = touched ? undefined : () => setTouched(true);

  return (
    <PhoneContext value={{ locale, words, botUsername, view, live, dispatch }}>
      <div
        className="phone"
        data-phone=""
        data-live={live || undefined}
        role={live ? "group" : "img"}
        aria-label={label}
        style={{ "--logo": `url("${logo}")` } as CSSProperties}
        onPointerDownCapture={stopFinger}
        onKeyDownCapture={stopFinger}
        onFocusCapture={stopFinger}
      >
        <div ref={screen} className="phone-screen" inert={!live}>
          <div className="phone-search" inert={sheet || tab !== "search"}>
            <div className="phone-top">
              <div className="phone-deals">
                {(["rent", "sale"] as const).map((deal) => (
                  <button key={deal} type="button" aria-pressed={filters.deal === deal} onClick={() => dispatch({ type: "filter", change: { deal } })}>
                    {words(deal)}
                  </button>
                ))}
              </div>
              <div className="phone-switch">
                <button type="button" aria-pressed={!map} onClick={() => dispatch({ type: "map", map: false })}>{words("list")}</button>
                <button type="button" aria-pressed={map} onClick={() => dispatch({ type: "map", map: true })}>{words("map")}</button>
              </div>
            </div>
            <div className="phone-chips">
              <button type="button" data-tap="filters" onClick={openSheet}>{words("filters")}</button>
              <button type="button" data-on={filters.rooms !== null || undefined} onClick={openSheet}>
                {filters.rooms ? words("roomsShort", { n: roomsLabel(filters.rooms) }) : words("rooms")}
              </button>
              <button type="button" data-on={filters.price !== null || undefined} onClick={openSheet}>
                {filters.price === null
                  ? words("price", { cur: "$" })
                  : words("priceUpTo", { amount: formatMoney(filters.price, locale) })}
              </button>
              <button
                type="button"
                aria-pressed={filters.owner === "no_agents"}
                onClick={() => dispatch({ type: "filter", change: { owner: filters.owner === "no_agents" ? "any" : "no_agents" } })}
              >
                {words("noAgents")}
              </button>
            </div>
            <div className="phone-body">
              <PhoneFeed flats={inFeed} scrolled={!live && (map || sheet || (step === "feed" && scene?.beat === FEED_SCROLLED))} />
              <PhoneMap flats={onMap} ready={ready} source={pins.source} plane={plane} pan={pan} />
            </div>
          </div>
          <PhoneTabScreen flats={rent.flats} counts={data.sheet} />
          <div className="phone-tabs" inert={sheet}>
            {phoneTabs.map((id) => {
              const Icon = tabIcons[id];
              return (
                <button key={id} type="button" aria-current={id === tab ? "page" : undefined} onClick={() => dispatch({ type: "tab", tab: id })}>
                  <Icon />{words(tabWords[id])}
                </button>
              );
            })}
          </div>
          <PhoneFilters
            ref={sheetElement}
            counts={data.sheet}
            scrolled={!live && (map || (sheet && (scene?.beat ?? 0) >= filterBeat.scrolled))}
            onClose={() => dispatch({ type: "sheet", open: false })}
          />
          <PhoneLock locale={locale} words={words} live={data} shown={step === "lock" ? pushes : null} />
          {scene && mode === "clock" && !live && <ScriptCursor screen={screen} scene={scene} />}
          {finger && <DemoFinger screen={screen} plane={plane} pan={pan} pins={onMap} choose={choose} />}
        </div>
      </div>
    </PhoneContext>
  );
}
