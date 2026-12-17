import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import { tashkentDistricts } from "../../../lib/landing/districts";
import { exampleDistricts } from "../../../lib/landing/examples";
import { sheetFooter, type Words } from "../../../lib/landing/market";
import { filterBeat } from "../../../lib/motion/scene";
import type { PhoneLive } from "./PhoneDemo";

const roomChoices = ["1", "2", "3", "4", "5+"];

/** The filter sheet of the scripted show; `beat` says how much is chosen, `null` closes it. */
export function PhoneFilters({ locale, words, beat, counts }: {
  locale: Locale;
  words: Words;
  beat: number | null;
  counts: PhoneLive["sheet"];
}) {
  const district = useTranslations("district");
  // A closed sheet keeps its last choice while it slides away.
  const chosen = beat ?? filterBeat.noAgents;
  // BR-LND-015: numbers only for "nothing chosen" and for the whole example.
  const known = chosen === filterBeat.open ? counts?.all : chosen === filterBeat.noAgents ? counts?.demo : null;
  const footer = known ? sheetFooter(known, locale, words) : null;
  const on = (isOn: boolean) => isOn || undefined;

  return (
    <div className="phone-sheet" data-open={on(beat !== null)} data-scrolled={on(chosen >= filterBeat.scrolled)}>
      <div className="phone-sheet-head">
        <span>{words("reset")}</span>
        <b>{words("filters")}</b>
        <span aria-hidden="true">×</span>
      </div>
      <div className="phone-sheet-body">
        <div className="phone-sheet-list">
          <div className="phone-choice">
            <span data-on="">{words("rent")}</span>
            <span>{words("sale")}</span>
          </div>
          <b>{words("rooms")}</b>
          <div className="phone-choice">
            <span data-on={on(chosen < filterBeat.rooms)}>{words("roomsAny")}</span>
            {roomChoices.map((rooms) => (
              <span key={rooms} data-on={on(rooms === "2" && chosen >= filterBeat.rooms)}>{rooms}</span>
            ))}
          </div>
          <b>{words("price", { cur: "$" })}</b>
          <div className="phone-choice phone-choice-wide">
            <span>{words("from")}</span>
            <span>{words("to")}</span>
          </div>
          <b>{words("districts")}</b>
          <div className="phone-choice">
            {tashkentDistricts.map((code) => {
              const place = exampleDistricts.indexOf(code);
              return (
                <span key={code} data-on={on(place !== -1 && chosen >= filterBeat.firstDistrict + place)}>
                  {district(code)}
                </span>
              );
            })}
          </div>
          <b>{words("who")}</b>
          <div className="phone-choice">
            <span data-on={on(chosen < filterBeat.noAgents)}>{words("anyAuthor")}</span>
            <span data-on={on(chosen >= filterBeat.noAgents)}>{words("noAgents")}</span>
            <span>{words("ownersOnly")}</span>
          </div>
        </div>
      </div>
      <div className="phone-sheet-foot">
        <span className="phone-hint">{footer?.radar}</span>
        <span className="phone-button">{footer?.show ?? words("show")}</span>
      </div>
    </div>
  );
}
