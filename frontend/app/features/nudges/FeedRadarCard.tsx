"use client";

import { filtersHash, isCustomFilters, type SearchFilters, toSearchParams } from "@homi/search";
import { Button, RadarIcon, SaveState, saveButtonProps, useSavePhase, X } from "@homi/ui";
import { useTranslations } from "next-intl";
import { useEffect, useRef, useSyncExternalStore } from "react";

import { readFlow } from "@/features/filters/readFlow";
import { useRadarsEnabled } from "@/features/radars/capability";
import { isNoisyFlow } from "@/features/radars/noisy";
import { RadarSweep } from "@/features/radars/RadarSweep";
import { useSubscribe } from "@/features/radars/subscribe";
import { useRadars } from "@/features/radars/useRadars";
import { track } from "@/lib/analytics/events";
import { reportError } from "@/lib/errors/report";
import { type DevFlags, devFlags } from "@/lib/flags";
import { currentAddress } from "@/lib/navigation/address";
import { nav } from "@/lib/navigation/nav";
import { routes } from "@/lib/navigation/routes";
import { useReference } from "@/lib/reference/useReference";
import { searchRules } from "@/lib/search/rules";
import { subscribeStorage } from "@/lib/storage";
import { tg } from "@/lib/telegram";

import { FEED_RADAR_SEEN_RATIO } from "./constants";
import { feedRadarButtonKey, feedRadarSeen, feedRadarSnoozed, feedRadarTitleKey, markFeedRadarSeen, shouldShowFeedRadar } from "./feedRadar";
import { readNudgeState, resetNudgeCloses, snoozeFeedRadar } from "./storage";

/** The card's × in force now; read from the store, so a × anywhere hides the card on every search at once. */
const snoozedNow = (): boolean => feedRadarSnoozed(readNudgeState(), Date.now());
/** The server renders no card. */
const snoozedOnServer = (): boolean => true;

/**
 * Whether the search list of `filters` shows the radar card (`shouldShowFeedRadar`): read by `FeedScreen`, which
 * passes the card into the list's `inline` slot only then — so while radars are switched off nothing is rendered and
 * nothing is sent. The plain radar list is `useRadars()`'s (one request with the nudges'), and the × is watched in
 * `homi-nudge`.
 */
export function useFeedRadar(filters: SearchFilters): boolean {
  const radarsEnabled = useRadarsEnabled();
  const { loaded, radarLimit } = useReference();
  const { radars } = useRadars();
  const snoozed = useSyncExternalStore(subscribeStorage, snoozedNow, snoozedOnServer);
  return shouldShowFeedRadar({ filters, radars, limit: radarLimit, radarsEnabled, referenceLoaded: loaded, snoozed });
}

export interface FeedRadarCardProps {
  /** The search of the list. */
  filters: SearchFilters;
  /** The app's flags; tests pass overrides. */
  flags?: DevFlags;
}

/**
 * The radar card in the search list (SCR-047, BR-APP-072; legacy `FeedRadarCard` of `Nudges.jsx`, `.feed-radar`): a
 * section on the fill with an inset hairline, 18 px corners and `20px 18px 18px` padding; the 56 px radar sweep with
 * two blips (still in lite graphics and with reduced motion, `RadarSweep`); the 22 px title per base deal; the hint;
 * a full-width primary button with the radar icon; × in the top right corner (32 px, `common.close`).
 *
 * The button plays a medium impact and starts the close streak of the nudges again; custom filters turn the radar on
 * through the subscribe flow (`entry: "feed"`, BR-APP-073), default ones open «Новый радар» with this search and
 * `entry=feed`. Custom filters read `GET /listings/flow` first (`readFlow`, WP-65, BR-APP-129): a noisy radar (15 a day
 * or more, `isNoisyFlow`) is not turned on — the button returns to `idle` and «Новый радар» opens directly on its step
 * «Уточним радар» (`entry=feed&step=narrow`); a quiet or failed read turns it on as before. For custom filters the
 * button takes the save phases (WP-90, BR-APP-126; `useSavePhase` of WP-39): busy
 * at the tap, disabled outside `idle`, the tick once a new radar is on (`confirm`, which the flow calls only after a
 * success with the success haptic). Whenever `confirm` did not run — an error, a declined chat access, a radar that was
 * already on («…уже включён», no haptic) — the button returns to `idle`: legacy keeps it busy until the card unmounts
 * (`03` BR-APP-126, inferred), but HOMI's card hides only once the radar list holds the search. A tap while busy does
 * nothing, and nothing touches the phase after the card unmounts. `FeedScreen` keys the card by `filtersHash`, so
 * another search starts from `idle` even while a tick of the last one still shows. × hides the card on every search for 7 days (`feedOff`) and sends `feed_radar_closed`, without
 * counting towards the nudges' streak. `feed_radar_shown` goes once 60 % of the card is visible (`IntersectionObserver`,
 * threshold 0.6), once per search in a launch, and never where `IntersectionObserver` is missing.
 */
export function FeedRadarCard({ filters, flags = devFlags }: FeedRadarCardProps) {
  const t = useTranslations();
  const { subscribe } = useSubscribe({ flags });
  const savePhase = useSavePhase();
  const card = useRef<HTMLElement>(null);
  /** A subscribe of this card is on its way: a second tap does nothing. */
  const saving = useRef(false);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);
  const custom = isCustomFilters(filters);
  const hash = filtersHash(filters);

  useEffect(() => {
    const node = card.current;
    if (node === null || typeof IntersectionObserver === "undefined" || feedRadarSeen(hash)) {
      return undefined;
    }
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting && entry.intersectionRatio >= FEED_RADAR_SEEN_RATIO)) {
          observer.disconnect();
          if (markFeedRadarSeen(hash)) {
            track("feed_radar_shown", { custom });
          }
        }
      },
      { threshold: FEED_RADAR_SEEN_RATIO },
    );
    observer.observe(node);
    return () => observer.disconnect();
  }, [hash, custom]);

  const enable = () => {
    if (saving.current) {
      return;
    }
    tg.haptic.impact("medium");
    resetNudgeCloses();
    if (!custom) {
      nav.push(routes.radarNew(toSearchParams(filters), "feed"));
      return;
    }
    saving.current = true;
    savePhase.setPhase("busy");
    let confirmed = false;
    const confirm = () => {
      confirmed = true;
      return mounted.current ? savePhase.confirm() : Promise.resolve();
    };
    const settle = () => {
      saving.current = false;
      if (mounted.current && !confirmed) {
        savePhase.setPhase("idle");
      }
    };
    // As legacy's `enableRadar`, the read and what follows go on after the card unmounted; only the phase stops. The
    // sheet of a noisy answer opens only over the address of the tap, never over a screen the user went to meanwhile.
    const at = currentAddress();
    void readFlow(filters, searchRules(flags)).then((flow) => {
      if (isNoisyFlow(flow)) {
        settle();
        if (currentAddress() !== at) {
          return;
        }
        nav.push(routes.radarNew(toSearchParams(filters), "feed", { step: "narrow" }));
        return;
      }
      void subscribe(filters, "feed", undefined, { confirm }).then(settle, (error: unknown) => {
        confirmed = false;
        settle();
        reportError(error, { kind: "error", where: "subscribe" });
      });
    });
  };

  const close = () => {
    snoozeFeedRadar();
    track("feed_radar_closed", { custom });
  };

  return (
    <section
      ref={card}
      data-slot="feed-radar"
      className="relative flex flex-col items-start gap-[6px] rounded-photo bg-fill px-[18px] pt-[20px] pb-[18px] shadow-[inset_0_0_0_0.5px_var(--sep)]"
    >
      <RadarSweep size={56} blips={2} className="mb-[6px]" />
      <b className="pr-[28px] text-[22px] leading-[1.15] font-bold tracking-[-0.03em] text-text">{t(feedRadarTitleKey(filters.deal))}</b>
      <span className="text-[15px] leading-[1.35] text-hint">{t("feedRadar.what")}</span>
      <Button
        data-action="enable"
        {...(custom ? saveButtonProps(savePhase.phase) : {})}
        disabled={custom && savePhase.phase !== "idle"}
        className="mt-[10px] h-[48px] w-full px-[20px] text-[16px]"
        onClick={enable}
      >
        <SaveState phase={custom ? savePhase.phase : "idle"}>
          <RadarIcon size={18} />
          {t(feedRadarButtonKey(filters))}
        </SaveState>
      </Button>
      <button
        type="button"
        data-action="close"
        aria-label={t("common.close")}
        onClick={close}
        className="absolute top-[10px] right-[10px] grid size-[32px] place-items-center rounded-full text-hint"
      >
        <X size={16} aria-hidden />
      </button>
    </section>
  );
}
