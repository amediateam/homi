import { type Flat } from "../../../lib/landing/pins";
import { PhoneCard, PhoneEmpty } from "./PhoneCard";
import { usePhone } from "./phoneContext";

/** The list. The show scrolls it by itself (`scrolled`); the visitor scrolls it as any list. */
export function PhoneFeed({ flats, scrolled }: { flats: readonly Flat[]; scrolled: boolean }) {
  const { live, view } = usePhone();
  return (
    <div className="phone-feed" inert={view.map}>
      <div className="phone-feed-list" data-scrolled={scrolled || undefined}>
        {flats.map((flat, index) => <PhoneCard key={flat.number} flat={flat} first={index === 0} />)}
        {live && flats.length === 0 && <PhoneEmpty />}
      </div>
    </div>
  );
}
