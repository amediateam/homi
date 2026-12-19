import { useTranslations } from "next-intl";
import { useState } from "react";

import { sheetFooter } from "../../../lib/landing/market";
import { exampleFilters, pickFlats, roomsLabel } from "../../../lib/landing/phoneFilters";
import { BotLink } from "../../BotLink";
import { DemoMarker } from "../../DemoMarker";
import { PhoneCard, PhoneEmpty, PhonePhoto } from "./PhoneCard";
import { usePhone } from "./phoneContext";
import type { PhoneLive } from "./PhoneDemo";
import type { DealPins } from "./usePins";

type TabData = { rent: DealPins; data: PhoneLive };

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
      {flats.map((flat) => <PhoneCard key={`${flat.deal}-${flat.number}`} flat={flat} markSource />)}
      {flats.length === 0 && <PhoneEmpty hint={seen ? undefined : words("emptyHint")} />}
    </>
  );
}

/** The radar of the example (BR-LND-016): its tile opens the feed with the same filters, «+» leads to the bot. */
function Radar({ rent, data }: TabData) {
  const { locale, words, view, botUsername, dispatch } = usePhone();
  const district = useTranslations("district");
  const { rooms, districts } = exampleFilters;
  const photos = pickFlats(rent.flats, exampleFilters)
    .flatMap(({ number, photo_url }) => photo_url ? [{ number, src: photo_url }] : []).slice(0, 4);
  return (
    <>
      <div className="phone-radar">
        <button type="button" className="phone-radar-open" onClick={() => dispatch({ type: "radarFeed" })}>
          {photos.length > 0 && <span className="phone-collage">
            {photos.map(({ number, src }) => <PhonePhoto key={number} src={src} collage />)}
            <DemoMarker source={rent.source} />
          </span>}
          <b>{[words("roomsShort", { n: roomsLabel(rooms!) }), ...districts.map((code) => district(code))].join(" · ")}</b>
          <span>{words("noAgents")}</span>
          <span className="phone-hint">
            {view.radarOn ? data.sheet && <>
              {sheetFooter(data.sheet.demo, locale, words).radar} <DemoMarker source={data.source} />
            </> : words("radarPaused")}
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
export function PhoneTabScreen({ rent, data }: TabData) {
  const { words, view: { tab } } = usePhone();
  if (tab === "search") return null;
  return (
    <div className="phone-tab-screen">
      <b className="phone-tab-title">
        {words(tab === "favorites" ? "tabFavorites" : tab === "radar" ? "tabRadar" : "tabSettings")}
      </b>
      {tab === "favorites" && <Saved />}
      {tab === "radar" && <Radar rent={rent} data={data} />}
      {tab === "settings" && <Settings />}
    </div>
  );
}
