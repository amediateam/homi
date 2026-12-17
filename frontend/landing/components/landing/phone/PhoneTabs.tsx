import Image from "next/image";
import { useTranslations } from "next-intl";
import { useState } from "react";

import { exampleCards } from "../../../lib/landing/examples";
import { sheetFooter } from "../../../lib/landing/market";
import { exampleFilters, matches, roomsLabel } from "../../../lib/landing/phoneFilters";
import type { Flat } from "../../../lib/landing/pins";
import { BotLink } from "../../BotLink";
import { PhoneCard, PhoneEmpty, photoOf } from "./PhoneCard";
import { usePhone } from "./phoneContext";
import type { PhoneLive } from "./PhoneDemo";

/** «Избранное» and «Смотрели»: what the visitor did on this page, kept nowhere else. */
function Saved() {
  const { words, view } = usePhone();
  const [seen, setSeen] = useState(false);
  const flats = seen ? view.seen : view.favorites;
  return (
    <>
      <div className="phone-switch">
        <button type="button" aria-pressed={!seen} onClick={() => setSeen(false)}>{words("tabFavorites")}</button>
        <button type="button" aria-pressed={seen} onClick={() => setSeen(true)}>{words("seen")}</button>
      </div>
      {flats.map((flat) => <PhoneCard key={`${flat.deal}-${flat.number}`} flat={flat} />)}
      {flats.length === 0 && <PhoneEmpty hint={seen ? undefined : words("emptyHint")} />}
    </>
  );
}

/** The radar of the example (BR-LND-016): its tile opens the feed with the same filters, «+» leads to the bot. */
function Radar({ flats, counts }: { flats: readonly Flat[]; counts: PhoneLive["sheet"] }) {
  const { locale, words, view, botUsername, dispatch } = usePhone();
  const district = useTranslations("district");
  const { rooms, districts } = exampleFilters;
  const found = flats.filter((flat) => matches(flat, exampleFilters));
  const photos = (found.length > 0 ? found : exampleCards).slice(0, 4);
  return (
    <>
      <div className="phone-radar">
        <button type="button" className="phone-radar-open" onClick={() => dispatch({ type: "radarFeed" })}>
          <span className="phone-collage">
            {photos.map((flat) => <Image key={flat.number} src={photoOf(flat)} width={600} height={400} alt="" unoptimized />)}
          </span>
          <b>{[words("roomsShort", { n: roomsLabel(rooms!) }), ...districts.map((code) => district(code))].join(" · ")}</b>
          <span>{words("noAgents")}</span>
          <span className="phone-hint">
            {view.radarOn ? counts && sheetFooter(counts.demo, locale, words).radar : words("radarPaused")}
          </span>
        </button>
        <button
          type="button"
          role="switch"
          className="phone-toggle"
          aria-checked={view.radarOn}
          aria-label={words("radarSend")}
          onClick={() => dispatch({ type: "radar", on: !view.radarOn })}
        />
      </div>
      <BotLink className="phone-button" botUsername={botUsername} tagFromLocation target="_blank" rel="noopener">
        + {words("newRadar")}
      </BotLink>
    </>
  );
}

/** For show only (LND-006). */
function Settings() {
  const { words } = usePhone();
  return (
    <dl className="phone-settings">
      {(["theme", "graphics", "cards"] as const).map((row) => (
        <div key={row}><dt>{words(row)}</dt><dd>{words(`${row}Value`)}</dd></div>
      ))}
    </dl>
  );
}

/** The screens of the other tabs, over the search. */
export function PhoneTabScreen({ flats, counts }: { flats: readonly Flat[]; counts: PhoneLive["sheet"] }) {
  const { words, view: { tab } } = usePhone();
  if (tab === "search") return null;
  return (
    <div className="phone-tab-screen">
      <b className="phone-tab-title">
        {words(tab === "favorites" ? "tabFavorites" : tab === "radar" ? "tabRadar" : "tabSettings")}
      </b>
      {tab === "favorites" && <Saved />}
      {tab === "radar" && <Radar flats={flats} counts={counts} />}
      {tab === "settings" && <Settings />}
    </div>
  );
}
