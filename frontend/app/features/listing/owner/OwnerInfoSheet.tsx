"use client";

import { Button, ShieldCheck } from "@homi/ui";
import { useTranslations } from "next-intl";
import { useEffect } from "react";

import type { OwnerMark } from "@/features/feed/ownerMark";
import { RouteSheet } from "@/features/shell/RouteSheet";
import { nav } from "@/lib/navigation/nav";
import { routes } from "@/lib/navigation/routes";
import { useBack } from "@/lib/navigation/useBack";
import { useCloseOnce } from "@/lib/navigation/useCloseOnce";

import type { ListingDetails } from "../listingData";
import { useListingNumber, useListingRecord } from "../useListing";
import { chipMarkOf, OWNER_CHIP_KEY, ownerInfoOf } from "./ownerTier";

/**
 * What the owner's chip means (WP-83, WP-94, SCR-062, DEC-77): the shield, the chip's words as the title, the
 * paragraphs of `ownerInfoOf` and the foot; «Понятно», the backdrop, a drag and Back close it. The shield draws in
 * after 0.25 s (static in lite and under reduced motion, `motion.css`).
 */
export function OwnerInfoSheet({ mark, details }: { mark: OwnerMark; details: ListingDetails }) {
  const t = useTranslations();
  const { back } = useBack();
  const close = useCloseOnce(back);
  const { texts, foot } = ownerInfoOf(mark, details);
  return (
    <RouteSheet presentation="layer" variant="compact" title={t(OWNER_CHIP_KEY[mark])} onClose={close}>
      <div data-route="listing/owner" className="flex flex-col gap-[12px] px-(--gutter) pb-[8px]">
        <ShieldCheck size={48} aria-hidden className="animate-shield-in self-center text-badge-good" />
        {texts.map((key) => (
          <p key={key} data-owner-text={key} className="text-[16px] leading-[24px] text-text">
            {t(key)}
          </p>
        ))}
        <p data-owner-foot={foot} className="text-[13px] leading-[1.4] text-hint">
          {t(foot)}
        </p>
        <Button data-action="ok" onClick={close} className="h-[48px] w-full">
          {t("owner.info.ok")}
        </Button>
      </div>
    </RouteSheet>
  );
}

/**
 * `/listing/<number>/owner` in both trees: only with the full card and an owner's mark (`chipMarkOf`); otherwise the
 * address is replaced by the listing's.
 */
export function OwnerInfoRoute() {
  const number = useListingNumber();
  const { details } = useListingRecord(number);
  const mark = details === null ? null : chipMarkOf(details, details);
  useEffect(() => {
    if (details !== null && mark === null && number !== null) {
      nav.replace(routes.listing(number));
    }
  }, [mark, details, number]);
  return details !== null && mark !== null ? <OwnerInfoSheet mark={mark} details={details} /> : null;
}
