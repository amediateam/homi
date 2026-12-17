import type { SourceDriver } from "@homi/types";
import Image from "next/image";
import { type CSSProperties, type MouseEvent, type RefObject, useMemo } from "react";

import { landingAssets } from "../../../lib/brand";
import { exampleCards } from "../../../lib/landing/examples";
import { formatMoney } from "../../../lib/landing/format";
import { declutter, type Flat, mapSize } from "../../../lib/landing/pins";
import { DemoMarker } from "../../DemoMarker";
import { PhoneCard } from "./PhoneCard";
import { usePhone } from "./phoneContext";
import type { MapPan } from "./useMapPan";

const [example] = exampleCards;

/** The price map (LND-008). The pins leave the Tab order, as in the Mini App: the list has the same listings. */
export function PhoneMap({ flats, ready, source, plane, pan }: {
  flats: readonly Flat[];
  ready: boolean;
  source?: SourceDriver;
  plane: RefObject<HTMLDivElement | null>;
  pan: MapPan;
}) {
  const { locale, view: { map, chosen }, dispatch } = usePhone();
  const pins = useMemo(() => {
    const rest = flats.filter((flat) => flat.number !== chosen?.number);
    return declutter(chosen ? [chosen, ...rest] : rest, (flat) => formatMoney(flat.price_usd, locale));
  }, [flats, chosen, locale]);

  function choose(event: MouseEvent) {
    const number = event.target instanceof Element && event.target.closest<HTMLElement>("[data-number]")?.dataset.number;
    dispatch({ type: "choose", flat: pins.find((flat) => `${flat.number}` === number) ?? null });
  }

  return (
    <div className="phone-map" data-shown={map || undefined} inert={!map}>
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
            tabIndex={-1}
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
      <span className="phone-map-note">
        <DemoMarker source={source} />
        <span>© OpenStreetMap</span>
      </span>
      <div className="phone-map-card" data-open={chosen !== null || undefined} inert={chosen === null}>
        <PhoneCard flat={chosen ?? example} />
      </div>
    </div>
  );
}
