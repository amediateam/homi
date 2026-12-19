import { useTranslations } from "next-intl";
import type { KeyboardEvent, Ref } from "react";

import { tashkentDistricts } from "../../../lib/landing/districts";
import { formatMoney } from "../../../lib/landing/format";
import { sheetFooter } from "../../../lib/landing/market";
import {
  exampleFilters,
  MOST_ROOMS,
  noFilters,
  type PhoneFilters as Filters,
  pricePresets,
  sameFilters,
  toggleRooms,
} from "../../../lib/landing/phoneFilters";
import { DemoMarker } from "../../DemoMarker";
import { usePhone } from "./phoneContext";
import type { PhoneLive } from "./PhoneDemo";

const roomChoices = Array.from({ length: MOST_ROOMS }, (_, index) => index + 1);

/** One button of a group; `tap` names it for the cursor of the show. */
function Choice({ label, on, onClick, tap }: { label: string; on: boolean; onClick: () => void; tap?: string }) {
  return <button type="button" aria-pressed={on} data-tap={tap} onClick={onClick}>{label}</button>;
}

/** The filter sheet (LND-008, BR-LND-011). `scrolled` is the show's own scroll. */
export function PhoneFilters({ ref, data, scrolled, onClose }: {
  ref: Ref<HTMLDivElement>;
  data: PhoneLive;
  scrolled: boolean;
  onClose: () => void;
}) {
  const { locale, words, view, live, dispatch } = usePhone();
  const district = useTranslations("district");
  const counts = data.sheet;
  const preview = { disabled: true, title: words("displayOnly") };
  // In the show the sheet keeps its last choice while it slides away.
  const filters = live || view.sheet ? view.filters : exampleFilters;
  const { deal, rooms, price, districts, owner } = filters;
  const change = (next: Partial<Filters>) => dispatch({ type: "filter", change: next });
  // BR-LND-015: numbers only for "nothing chosen" and for the whole example.
  const known = sameFilters(filters, noFilters("rent")) ? counts?.all : sameFilters(filters, exampleFilters) ? counts?.demo : null;
  const footer = known ? sheetFooter(known, locale, words) : null;

  function closeOnEscape(event: KeyboardEvent) {
    if (event.key === "Escape") onClose();
  }

  return (
    <div
      ref={ref}
      className="phone-sheet"
      role="dialog"
      aria-label={words("filters")}
      tabIndex={-1}
      inert={!view.sheet}
      data-open={view.sheet || undefined}
      onKeyDown={closeOnEscape}
    >
      <div className="phone-sheet-head">
        <button type="button" onClick={() => change(noFilters(deal))}>{words("reset")}</button>
        <b>{words("filters")}</b>
        <button type="button" aria-label={words("close")} onClick={onClose}>×</button>
      </div>
      <div className="phone-sheet-body">
        <div className="phone-sheet-list" data-scrolled={scrolled || undefined}>
          {/* The top bar changes the deal. The sheet only reflects it (BR-LND-011). */}
          <div className="phone-choice">
            <button type="button" {...preview} aria-pressed={deal === "rent"}>{words("rent")}</button>
            <button type="button" {...preview} aria-pressed={deal === "sale"}>{words("sale")}</button>
          </div>
          <div className="phone-preview">
            <button type="button" {...preview}>{words("city")} <span>{words("tashkent")}</span></button>
            {deal === "rent" && <button type="button" {...preview}>{words("term")} <span>{words("longTerm")}</span></button>}
            <button type="button" {...preview}>{words("housing")} <span>{words("apartment")}</span></button>
          </div>
          <b>{words("rooms")}</b>
          <div className="phone-choice">
            <Choice label={words("roomsAny")} on={rooms === null} onClick={() => change({ rooms: null })} />
            {roomChoices.map((count) => (
              <Choice
                key={count}
                label={count === MOST_ROOMS ? `${count}+` : `${count}`}
                on={rooms !== null && count >= rooms.min && count <= rooms.max}
                onClick={() => change({ rooms: toggleRooms(rooms, count) })}
                tap={`rooms-${count}`}
              />
            ))}
          </div>
          <b>{words(deal === "rent" ? "priceMonth" : "price", { cur: "$" })}</b>
          <div className="phone-choice">
            {pricePresets[deal].map((preset) => (
              <Choice
                key={preset}
                label={words("priceUpTo", { amount: formatMoney(preset, locale) })}
                on={preset === price}
                onClick={() => change({ price: preset === price ? null : preset })}
              />
            ))}
          </div>
          <b>{words("districts")}</b>
          <div className="phone-choice">
            {tashkentDistricts.map((code) => (
              <Choice
                key={code}
                label={district(code)}
                on={districts.includes(code)}
                onClick={() => change({
                  districts: districts.includes(code) ? districts.filter((each) => each !== code) : [...districts, code],
                })}
                tap={`district-${code}`}
              />
            ))}
          </div>
          <b>{words("who")}</b>
          <div className="phone-choice">
            <Choice label={words("anyAuthor")} on={owner === "any"} onClick={() => change({ owner: "any" })} />
            <Choice label={words("noAgents")} on={owner === "no_agents"} onClick={() => change({ owner: "no_agents" })} tap="noAgents" />
            <Choice label={words("ownersOnly")} on={owner === "owners"} onClick={() => change({ owner: "owners" })} />
          </div>
          <div className="phone-choice">
            {["center", "nearCenter", "metro", "belowMedian"].map((key) => (
              <button key={key} type="button" {...preview}>{words(key)}</button>
            ))}
          </div>
          {deal === "rent" && <>
            <b>{words("tenants")}</b>
            <div className="phone-choice">
              {["family", "men", "women"].map((key) => (
                <button key={key} type="button" {...preview}>{words(key)}</button>
              ))}
            </div>
          </>}
        </div>
      </div>
      <div className="phone-sheet-foot">
        <div>
          <span className="phone-hint">{footer?.radar}</span>
          {view.sheet && footer && <> <DemoMarker source={data.source} /></>}
        </div>
        <button type="button" className="phone-button" data-tap="show" onClick={onClose}>{footer?.show ?? words("show")}</button>
      </div>
    </div>
  );
}
