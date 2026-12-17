import { Heart } from "@homi/ui";
import Image from "next/image";
import { useTranslations } from "next-intl";
import type { ReactNode } from "react";

import { landingAssets } from "../../../lib/brand";
import { formatAge, formatMoney } from "../../../lib/landing/format";
import { cardTag, flatFacts, marketMark } from "../../../lib/landing/market";
import { isFavorite } from "../../../lib/landing/phoneView";
import type { Flat } from "../../../lib/landing/pins";
import { listingUrl } from "../../../lib/links/telegram";
import { BotLink } from "../../BotLink";
import { usePhone } from "./phoneContext";

export const ageKeys = { now: "ageNow", minute: "ageMinute", hour: "ageHour", day: "ageDay" } as const;

/** A drawing stands in for a photo that the listing does not have. */
export const photoOf = ({ photo_url, number }: Flat) =>
  photo_url ?? landingAssets.rooms[Math.abs(number) % landingAssets.rooms.length];

/** BR-LND-017: a listing opens in the Mini App; an example, which has none, leads to the bot. */
function FlatLink({ flat, children }: { flat: Flat; children: ReactNode }) {
  const { botUsername, dispatch } = usePhone();
  const url = listingUrl(botUsername, flat.number);
  const anchor = {
    className: "phone-card",
    target: "_blank",
    rel: "noopener",
    draggable: false,
    onClick: () => dispatch({ type: "opened", flat }),
    children,
  };
  return url === null ? <BotLink botUsername={botUsername} tagFromLocation {...anchor} /> : <a href={url} {...anchor} />;
}

/** A listing in the feed, under the map and in the saved lists (BR-LND-012, BR-LND-013). */
export function PhoneCard({ flat, first = false }: { flat: Flat; first?: boolean }) {
  const { locale, words, view, dispatch } = usePhone();
  const district = useTranslations("district");
  const mark = marketMark(flat.tone, flat.delta_pct, words);
  const tag = cardTag(flat, words);
  const favorite = isFavorite(view, flat);
  const place = flat.district && (flat.district.code ? district(flat.district.code) : flat.district.name);
  const age = formatAge(0, flat.age_min * 60_000, (unit, values) => words(ageKeys[unit], values));

  return (
    <div className="phone-flat" data-first={first || undefined}>
      <FlatLink flat={flat}>
        <span className="phone-photo" data-first-photo={first ? "" : undefined}>
          <Image src={photoOf(flat)} width={600} height={400} alt="" unoptimized draggable={false} />
          {tag && <span className="phone-tag">{tag}</span>}
        </span>
        <span className="phone-price">
          {formatMoney(flat.price_usd, locale)}{flat.deal === "rent" && <small>{words("perMonth")}</small>}
          {mark && <span className="phone-mark" data-kind={mark.kind}>{mark.text}</span>}
        </span>
        <span>{flatFacts(flat, locale, words)}</span>
        <span className="phone-hint">{[place, flat.point, age].filter(Boolean).join(" · ")}</span>
      </FlatLink>
      <button
        type="button"
        className="phone-heart"
        aria-pressed={favorite}
        aria-label={words("favoriteAdd")}
        onClick={() => dispatch({ type: "favorite", flat })}
      >
        <Heart />
      </button>
    </div>
  );
}

export function PhoneEmpty({ hint }: { hint?: string }) {
  const { words } = usePhone();
  return <p className="phone-empty"><b>{words("empty")}</b>{hint}</p>;
}
