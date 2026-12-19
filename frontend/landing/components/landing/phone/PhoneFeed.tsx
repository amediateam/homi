import type { SourceDriver } from "@homi/types";

import { type Flat } from "../../../lib/landing/pins";
import { DemoMarker } from "../../DemoMarker";
import { PhoneCard, PhoneEmpty } from "./PhoneCard";
import { usePhone } from "./phoneContext";

/** The list. The show scrolls it by itself (`scrolled`); the visitor scrolls it as any list. */
export function PhoneFeed({ flats, scrolled, source }: { flats: readonly Flat[]; scrolled: boolean; source?: SourceDriver }) {
  const { live, view } = usePhone();
  return (
    <div className="phone-feed" inert={view.map}>
      <DemoMarker source={source} />
      <div className="phone-feed-list" data-scrolled={scrolled || undefined}>
        {flats.map((flat, index) => <PhoneCard key={flat.number} flat={flat} first={index === 0} />)}
        {live && flats.length === 0 && <PhoneEmpty />}
      </div>
    </div>
  );
}
