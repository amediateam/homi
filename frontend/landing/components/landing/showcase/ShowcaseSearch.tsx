import type { Locale } from "@homi/config";
import { Search, X } from "@homi/ui";
import { useTranslations } from "next-intl";
import { useEffect, useRef, useState, useSyncExternalStore } from "react";

import type { LandingDeal } from "../../../lib/landing-data";
import { tashkentDistricts } from "../../../lib/landing/districts";
import { formatMoney } from "../../../lib/landing/format";
import { showcaseUrl } from "../../../lib/links/telegram";

const phoneQuery = "(max-width: 760px)";

function subscribe(change: () => void) {
  const media = window.matchMedia?.(phoneQuery);
  media?.addEventListener("change", change);
  return () => media?.removeEventListener("change", change);
}

/** Closes the sheet; on a close of its own (not Back) it also leaves the sheet's history entry. True when it did. */
function closeSheet(sheet: HTMLDialogElement, back: boolean): boolean {
  if (!sheet.open) return false;
  sheet.close();
  if (back || !history.state?.showcaseSheet) return false;
  history.back();
  return true;
}

export function ShowcaseSearch({ locale, bot, deal, budgets, onDeal }: {
  locale: Locale;
  bot: string;
  deal: LandingDeal;
  budgets: readonly number[];
  onDeal: (deal: LandingDeal) => void;
}) {
  const t = useTranslations("vit");
  const dist = useTranslations("dist");
  const [district, setDistrict] = useState("");
  const [rooms, setRooms] = useState("");
  const [budget, setBudget] = useState("");
  const [owners, setOwners] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);
  const pill = useRef<HTMLButtonElement>(null);
  const form = useRef<HTMLFormElement>(null);
  const focusInline = useRef(false);
  const refocusAfterPop = useRef(false);
  // The server always supplies a working, inline GET form, including on a phone without JavaScript.
  const mode = useSyncExternalStore(subscribe,
    () => window.matchMedia?.(phoneQuery).matches ? "phone" : "desktop", () => "server");
  const href = showcaseUrl(bot, {
    deal, district: district || undefined, rooms: rooms ? Number(rooms) : undefined,
    priceMax: budget ? Number(budget) : undefined, ownersOnly: owners,
  });

  function open() {
    const sheet = dialog.current!;
    if (sheet.open) return;
    // No URL argument: preserve locale, campaign query and fragment, as well as the router's existing state.
    if (!history.state?.showcaseSheet) history.pushState({ ...history.state, showcaseSheet: true }, "");
    sheet.showModal();
    form.current?.focus({ preventScroll: true });
  }

  function close(back = false) {
    if (!dialog.current?.open) return;
    // The router handles the popstate of that history.back() later and, with a fragment in the address, moves the focus.
    refocusAfterPop.current = closeSheet(dialog.current, back);
    // On Back the router handles the same popstate after us; focus the pill once it is done.
    if (back) requestAnimationFrame(() => {
      if (!dialog.current?.open) pill.current?.focus({ preventScroll: true });
    });
    else pill.current?.focus({ preventScroll: true });
  }

  useEffect(() => {
    const sheet = dialog.current;
    if (!sheet) {
      if (!focusInline.current) return;
      focusInline.current = false;
      const focusForm = () => form.current?.focus({ preventScroll: true });
      focusForm();
      if (!refocusAfterPop.current) return;
      refocusAfterPop.current = false;
      // In WebKit the popstate of the sheet's history.back() comes only now, and the router moves the focus with it.
      const onPopState = () => requestAnimationFrame(focusForm);
      window.addEventListener("popstate", onPopState, { once: true });
      return () => window.removeEventListener("popstate", onPopState);
    }
    const onPopState = () => {
      if (history.state?.showcaseSheet) return open();
      if (dialog.current?.open) return close(true);
      if (!refocusAfterPop.current) return;
      refocusAfterPop.current = false;
      requestAnimationFrame(() => {
        if (!dialog.current?.open) pill.current?.focus({ preventScroll: true });
      });
    };
    window.addEventListener("popstate", onPopState);
    return () => {
      window.removeEventListener("popstate", onPopState);
      // A wider viewport has replaced the pill with the inline form.
      if (sheet.open) {
        refocusAfterPop.current = closeSheet(sheet, false);
        focusInline.current = true;
      }
    };
  }, [mode]);

  const submit = <><Search aria-hidden /><span>{t("show")}</span></>;
  const fields = (
    <form ref={form} className="showcase-form" role="search" aria-label={t("search")} tabIndex={-1}
      method="get" action="/api/showcase/">
      <input type="hidden" name="deal" value={deal} />
      <label>
        {t("where")}
        <select name="d" value={district} onChange={(event) => setDistrict(event.target.value)}>
          <option value="">{t("anywhere")}</option>
          {tashkentDistricts.map((code) => <option key={code} value={code}>{dist(code)}</option>)}
        </select>
      </label>
      <label>
        {t("rooms")}
        <select name="rooms" value={rooms} onChange={(event) => setRooms(event.target.value)}>
          <option value="">{t("any")}</option>
          {[1, 2, 3, 4].map((n) => <option key={n} value={n}>{t(`r${n}`)}</option>)}
        </select>
      </label>
      <label>
        {t(deal === "rent" ? "budget._" : "budget.sale")}
        <select name="max" value={budget} onChange={(event) => setBudget(event.target.value)}>
          <option value="">{t("anyb")}</option>
          {budgets.map((value) => (
            <option key={value} value={value}>{t("upto", { price: formatMoney(value, locale) })}</option>
          ))}
        </select>
      </label>
      <label className="showcase-owners">
        <span>{t("owners._")}<small>{t("owners.s")}</small></span>
        <input type="checkbox" role="switch" name="owners" value="1" checked={owners}
          aria-label={t("owners._")} onChange={(event) => setOwners(event.target.checked)} />
      </label>
      {mode === "server"
        ? <button type="submit" className="showcase-submit" aria-label={t("go")}>{submit}</button>
        : <a className="showcase-submit" href={href} aria-label={t("go")}>{submit}</a>}
    </form>
  );

  return (
    <>
      <div className="showcase-deals" role="group" aria-label={t("seg")}>
        {(["rent", "sale"] as const).map((value) => (
          <button key={value} type="button" aria-pressed={deal === value} onClick={() => {
            if (deal !== value) setBudget("");
            onDeal(value);
          }}>{t(value)}</button>
        ))}
      </div>
      {mode === "phone" ? (
        <>
          <button ref={pill} className="showcase-pill" type="button" aria-haspopup="dialog" onClick={open}>
            <Search aria-hidden />
            <span>{t("pill._")}<small>{t("pill.s")}</small></span>
          </button>
          <dialog ref={dialog} className="showcase-sheet" aria-label={t("sheet")}
            onCancel={(event) => { event.preventDefault(); close(); }}
            onClick={(event) => { if (event.target === event.currentTarget) close(); }}>
            <div>
              <div className="showcase-sheet-title">
                {t("sheet")}
                <button type="button" aria-label={t("close")} onClick={() => close()}><X aria-hidden /></button>
              </div>
              {fields}
            </div>
          </dialog>
        </>
      ) : fields}
    </>
  );
}
