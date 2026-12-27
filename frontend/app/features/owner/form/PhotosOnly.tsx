import { Button } from "@homi/ui";
import { useTranslations } from "next-intl";
import type { ReactNode } from "react";

import { ownerNotes } from "../lists/parts";
import type { OwnerListingView } from "../normalize";
import { OwnerFrame } from "../OwnerFrame";

/** The questionnaire keeps the upload batch and any open step when the review starts or ends. */
export function PhotosOnly({
  listing,
  busy,
  fullAt,
  onDone,
  children,
}: {
  listing: OwnerListingView;
  busy: boolean;
  fullAt: number | null;
  onDone: () => void;
  children: ReactNode;
}) {
  const t = useTranslations();
  const notes = ownerNotes(listing, (key, values) => t(key as never, values as never));
  return (
    <OwnerFrame
      title={t("own.addPhotos")}
      data-state="photos"
      footer={
        <Button data-action="done-close" disabled={busy} onClick={onDone}>
          {t("own.doneClose")}
        </Button>
      }
    >
      <div className="flex flex-col gap-3">
        {notes.map((note) => (
          <p key={note} data-owner-note="" className="text-[15px] leading-[1.4] text-text">{note}</p>
        ))}
        {children}
        {fullAt === null ? null : <p className="text-[13px] text-hint">{t("own.photosMax", { n: fullAt })}</p>}
      </div>
    </OwnerFrame>
  );
}
