"use client";

import { flowParts, flowRate, formatFlow, type Translate } from "@homi/i18n/format";
import type { SearchFilters, SearchMode } from "@homi/search";
import { Button, Check, cn, FilterChip, RadarIcon, saveButtonProps, type SavePhase, SaveState } from "@homi/ui";
import { useTranslations } from "next-intl";

import { useRadarsEnabled } from "@/features/radars/capability";
import { useHasActiveRadar } from "@/features/radars/match";
import { tg } from "@/lib/telegram";
import { rollText } from "@/lib/ui/rollText";

import type { LiveFlow, LiveFlowOption } from "./useLiveStats";

export interface FiltersFooterProps {
  mode: SearchMode;
  /** The draft: «Радар включён» when an active radar has the same filters (BR-APP-012). */
  draft: SearchFilters;
  /** `useLiveStats().count`: `null` until the first answer; a failed request keeps the last one. */
  count: number | null;
  /** `useLiveStats().flow`: `null` hides the flow line and the relax chips. */
  flow: LiveFlow | null;
  /** `devFlags.dev021OneFlowVocabulary` (LB-APP-033), from the route. */
  oneVocabulary: boolean;
  /** A subscribe or save is on its way: its button is disabled. */
  submitting: boolean;
  /** The phase of the subscribe or save button (`useSavePhase` of its owner); `idle` without one. */
  phase?: SavePhase;
  /** `radar-new` on the step «Уточним радар» (WP-65): no count line; «Включить как есть» while `untouched`. */
  step?: { untouched: boolean } | null;
  onApply: () => void;
  onSubscribe: () => void;
  onSave: () => void;
  onRelax: (option: LiveFlowOption) => void;
}

const BUTTON = "h-[48px] px-[20px] text-[16px]";
/** Two buttons share a row. Never on a button of the column itself: there `flex-1` sets the height and beats `h-[48px]`. */
const IN_ROW = cn(BUTTON, "min-w-0 flex-1");

/**
 * The footer of the full filters sheet (SCR-014, SCR-029, SCR-030; legacy `SheetFooter.jsx`).
 *
 * - The flow line (BR-APP-044): `formatFlow(flowRate(flow), "sheet", …)` — «📡 Радар: ≈{n} в день», «… {n} за
 *   неделю» or «… таких не было …»; without a flow its line keeps its height, so the footer does not jump.
 * - The relax chips «{label} · {rate}» of the flow answer, server strings as text (SEC-REQ-021); a tap plays a light
 *   impact and hands the option to `onRelax`.
 * - Search mode: «Включить радар» (disabled while submitting), or ✓ «Радар включён» when a radar with these filters
 *   is on, both only while `useRadarsEnabled()` (DEC-51); then «Показать» until the first count, «Показать {n}», or
 *   «Ничего нет», which still applies.
 * - Radar modes: «Сейчас подходит: {n}» (empty until the first count) and one button, «Включить радар» for a new
 *   radar, «Сохранить» for an edit, disabled while submitting.
 * - The new radar (WP-65, BR-APP-131; legacy `SaveActions` `wide`): the button spans the width and, from one a day,
 *   carries «≈{n} в день» under its label (12 px, weight 500, 75 % opacity; legacy `.save-two` / `.save-rate`), so the
 *   flow line is not rendered then; below one a day or without a flow it shows as above. On the step «Уточним радар»
 *   the count line is gone and the label is «Включить как есть» while the draft is untouched.
 * - The numbers roll (WP-39, BR-APP-113): the flow's count, «Показать {n}» between counts above 0 and «Сейчас
 *   подходит: {n}» to and from 0, and «≈{n} в день» of the new radar's button. «Включить радар» and «Сохранить» show their owner's save phase (BR-APP-114): the
 *   spinner while the request runs, the tick before the sheet closes.
 */
export function FiltersFooter({
  mode,
  draft,
  count,
  flow,
  oneVocabulary,
  submitting,
  phase = "idle",
  step = null,
  onApply,
  onSubscribe,
  onSave,
  onRelax,
}: FiltersFooterProps) {
  const t = useTranslations();
  const translate: Translate = (key, values) => t(key, values);
  const radarsEnabled = useRadarsEnabled();
  // Only search mode shows the ✓: the radar forms send no plain radar read (the radar tab reads its own list only).
  const radarOn = useHasActiveRadar(draft, mode === "search");
  const rate = flowRate(flow);
  const flowLine = formatFlow(rate, "sheet", translate, { oneVocabulary });
  const flowNumber = flowParts(rate, "sheet", { oneVocabulary });
  const options = flowLine === null ? [] : (flow?.options ?? []);
  const perDay = flow !== null && flow.days > 0 ? flow.week / flow.days : 0;
  // The new radar's button carries the rate from one a day: then the line would say it twice.
  const rateOnButton = mode === "radar-new" && perDay >= 1;

  return (
    <div data-slot="filters-footer" className="flex flex-col gap-[10px]">
      {rateOnButton ? null : (
        <p data-slot="flow-line" className="min-h-[18px] text-center text-[13px] leading-[18px] text-hint">
          {flowNumber === null ? flowLine : rollText((n) => t(flowNumber.key, { n }), flowNumber.n)}
        </p>
      )}
      {options.length > 0 ? (
        <div
          data-scroll-x=""
          className="-mx-(--gutter) flex gap-[8px] overflow-x-auto overscroll-x-contain px-(--gutter) [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
        >
          {options.map((option) => (
            <FilterChip
              key={option.code}
              data-relax={option.code}
              onClick={() => {
                tg.haptic.impact("light");
                onRelax(option);
              }}
              className="px-[14px]"
            >
              {`${option.label} · ${option.rate}`}
            </FilterChip>
          ))}
        </div>
      ) : null}
      {mode === "search" ? (
        <div className="flex gap-[10px]">
          {radarsEnabled ? (
            // The list is read again before the tick was drawn: the button stays until its save is over.
            radarOn && phase === "idle" ? (
              <span
                data-state="radar-on"
                className="inline-flex h-[48px] min-w-0 flex-1 items-center justify-center gap-[6px] text-[15px] font-semibold text-good"
              >
                <Check size={18} aria-hidden />
                {t("head.followOn")}
              </span>
            ) : (
              <Button
                variant="secondary"
                data-action="subscribe"
                disabled={submitting}
                onClick={onSubscribe}
                className={IN_ROW}
                {...saveButtonProps(phase)}
              >
                <SaveState phase={phase}>
                  <RadarIcon size={18} aria-hidden />
                  {t("sheet.subscribe")}
                </SaveState>
              </Button>
            )
          ) : null}
          <Button data-action="apply" onClick={onApply} className={IN_ROW}>
            {count === null ? t("sheet.show") : count > 0 ? rollText((n) => t("sheet.showN", { n }), count) : t("sheet.nothing")}
          </Button>
        </div>
      ) : (
        <>
          {step === null ? (
            <p data-slot="matching-now" className="min-h-[18px] text-center text-[13px] leading-[18px] text-hint">
              {count === null ? "" : rollText((n) => t("sheet.matchingNow", { n }), count)}
            </p>
          ) : null}
          {mode === "radar-new" ? (
            <Button
              data-action="subscribe"
              disabled={submitting}
              onClick={onSubscribe}
              className={cn(BUTTON, "w-full")}
              {...saveButtonProps(phase)}
            >
              <SaveState phase={phase}>
                <span data-slot="save-two" className="flex flex-col items-center leading-[1.15]">
                  {step?.untouched ? t("sheet.narrowAsIs") : t("sheet.subscribe")}
                  {rateOnButton ? (
                    <span data-slot="save-rate" className="text-[12px] font-medium opacity-75">
                      {rollText((n) => t("alert.day", { n }), Math.round(perDay))}
                    </span>
                  ) : null}
                </span>
              </SaveState>
            </Button>
          ) : (
            <Button data-action="save" disabled={submitting} onClick={onSave} className={cn(BUTTON, "w-full")} {...saveButtonProps(phase)}>
              <SaveState phase={phase}>{t("sheet.save")}</SaveState>
            </Button>
          )}
        </>
      )}
    </div>
  );
}
