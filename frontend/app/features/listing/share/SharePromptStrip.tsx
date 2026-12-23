"use client";

import { cn, leaveRef, Share, X } from "@homi/ui";
import { useTranslations } from "next-intl";

import { useBottomMark } from "@/lib/ui/shellState";

import type { SharePromptSrc } from "./sharePrompt";

/** The strip leaves as the toast does: a copy sinks 10 px and fades (BR-APP-112). */
const stripLeave = leaveRef("toast", { selector: "[data-share-strip]" });

export interface SharePromptStripProps {
  /** `null` while there is no strip: only the live line is in the document. */
  prompt: SharePromptSrc | null;
  /** The CTA bar below carries the deposit line (WP-94): the strip stands 24 px higher. */
  raised: boolean;
  onShare: () => void;
  onClose: () => void;
}

/**
 * The strip above the listing's CTA bar (WP-93, SCR-064): «В избранном» or «Выбираете вместе?» over «Поделиться
 * объявлением», and ×. As the nudges (`NudgeFrame`), the card is a status that is not a live region itself: the
 * live line, always in the document, announces it once.
 */
export function SharePromptStrip({ prompt, raised, onShare, onClose }: SharePromptStripProps) {
  const t = useTranslations();
  const hint = prompt === null ? "" : t(prompt === "fav" ? "share.saved" : "share.together");
  return (
    <>
      <p role="status" aria-live="polite" data-share-strip-live="" className="sr-only">
        {prompt === null ? "" : `${hint} ${t("share.cta")}`}
      </p>
      {prompt === null ? null : <Strip prompt={prompt} raised={raised} hint={hint} onShare={onShare} onClose={onClose} />}
    </>
  );
}

function Strip({ prompt, raised, hint, onShare, onClose }: SharePromptStripProps & { hint: string }) {
  const t = useTranslations();
  useBottomMark("share");
  return (
    <div
      ref={stripLeave}
      role="status"
      aria-live="off"
      data-share-strip={prompt}
      className={cn(
        raised ? "bottom-[calc(108px+var(--bottom-inset))]" : "bottom-[calc(84px+var(--bottom-inset))]",
        "fixed inset-x-[12px] z-(--z-cta) mx-auto flex max-w-[584px] animate-rise-in items-center gap-[4px] rounded-[18px] bg-sheet py-[4px] pr-[6px] pl-[4px] text-text shadow-[0_6px_18px_#0000002e,0_0_0_0.5px_var(--sep)]",
      )}
    >
      <button
        type="button"
        data-action="share-strip"
        onClick={onShare}
        className="flex min-h-[48px] min-w-0 flex-1 items-center gap-[12px] rounded-[14px] px-[10px] py-[6px] text-left outline-none select-none focus-visible:ring-2 focus-visible:ring-ring active:bg-fill"
      >
        <Share size={20} strokeWidth={2} aria-hidden className="flex-none" />
        <span className="flex min-w-0 flex-col leading-[1.3]">
          <span className="text-[13px] text-hint">{hint}</span>{" "}
          <b className="text-[15px] font-semibold">{t("share.cta")}</b>
        </span>
      </button>
      <button
        type="button"
        data-action="close-strip"
        aria-label={t("common.close")}
        onClick={onClose}
        className="grid size-[44px] shrink-0 place-items-center rounded-pill bg-fill text-text outline-none select-none transition-transform duration-150 focus-visible:ring-2 focus-visible:ring-ring active:scale-[0.88]"
      >
        <X size={18} aria-hidden />
      </button>
    </div>
  );
}
