import type { SourceDriver } from "@homi/types";
import Image from "next/image";
import { type CSSProperties, type KeyboardEvent, type MouseEvent, type RefObject, useLayoutEffect, useMemo, useRef } from "react";

import { landingAssets } from "../../../lib/brand";
import { exampleCards } from "../../../lib/landing/examples";
import { formatMoney } from "../../../lib/landing/format";
import { declutter, type Flat, mapSize } from "../../../lib/landing/pins";
import { DemoMarker } from "../../DemoMarker";
import { PhoneCard } from "./PhoneCard";
import { usePhone } from "./phoneContext";
import type { MapPan } from "./useMapPan";

const [example] = exampleCards;

/** The price map (LND-008). Selection has priority for collisions, but Tab always follows map order. */
export function PhoneMap({ flats, ready, source, plane, pan }: {
  flats: readonly Flat[];
  ready: boolean;
  source?: SourceDriver;
  plane: RefObject<HTMLDivElement | null>;
  pan: MapPan;
}) {
  const { locale, words, view: { map, chosen: selection }, dispatch } = usePhone();
  const card = useRef<HTMLDivElement>(null);
  const focusCard = useRef(false);
  const chosen = flats.find((flat) => flat.number === selection?.number && flat.deal === selection.deal) ?? null;
  const pins = useMemo(() => {
    const priority = chosen ? [chosen, ...flats.filter((flat) => flat !== chosen)] : flats;
    const shown = new Set(declutter(priority, (flat) => formatMoney(flat.price_usd, locale)));
    return flats.filter((flat) => shown.has(flat));
  }, [flats, chosen, locale]);

  useLayoutEffect(() => {
    if (focusCard.current) card.current?.querySelector("a")?.focus({ preventScroll: true });
    focusCard.current = false;
  });

  function choose(event: MouseEvent) {
    const number = event.target instanceof Element && event.target.closest<HTMLElement>("[data-number]")?.dataset.number;
    const flat = pins.find((flat) => `${flat.number}` === number) ?? null;
    focusCard.current = flat !== null && event.detail === 0;
    dispatch({ type: "choose", flat });
  }

  function dismiss(event: KeyboardEvent) {
    if (event.key !== "Escape" || !chosen) return;
    event.stopPropagation();
    plane.current?.querySelector<HTMLButtonElement>("[data-chosen]")?.focus({ preventScroll: true });
    dispatch({ type: "choose", flat: null });
  }

  return (
    <div className="phone-map" data-shown={map || undefined} inert={!map} onKeyDown={dismiss}>
      {/* The pins inside are the controls; a click between them closes the card. */}
      <div
        ref={plane}
        className="phone-map-plane"
        style={{ "--map-w": `${mapSize.width}px`, "--map-h": `${mapSize.height}px`, "--pin-x": example.x / 100, "--pin-y": example.y / 100 } as CSSProperties}
        onClick={choose}
        {...pan.handlers}
      >
        {ready && <Image src={landingAssets.map} width={mapSize.width} height={mapSize.height} alt="" unoptimized loading="eager" draggable={false} />}
        {pins.map((flat) => (
          <button
            key={flat.number}
            type="button"
            aria-label={`${formatMoney(flat.price_usd, locale)} · ${words("roomsShort", { n: flat.rooms })}`}
            aria-pressed={flat === chosen}
            onFocus={(event) => {
              if (event.currentTarget.matches(":focus-visible")) pan.reveal(event.currentTarget);
            }}
            className="phone-pin"
            data-number={flat.number}
            data-tap={flat.number === example.number ? "example" : undefined}
            data-tone={flat.tone ?? undefined}
            data-chosen={flat.number === chosen?.number || undefined}
            style={{ left: `${flat.x}%`, top: `${flat.y}%` }}
          >
            {formatMoney(flat.price_usd, locale)}
          </button>
        ))}
      </div>
      <button className="phone-locate" type="button" disabled title={words("displayOnly")}>{words("locate")}</button>
      <span className="phone-map-note">
        <DemoMarker source={source} />
        <span>© OpenStreetMap</span>
      </span>
      <div ref={card} className="phone-map-card" data-open={chosen !== null || undefined} inert={chosen === null}>
        <PhoneCard flat={chosen ?? example} markSource />
      </div>
    </div>
  );
}
