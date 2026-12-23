import type { MessageKey } from "@homi/i18n";

import { type OwnerMark, type OwnerMarkSignals, ownerMarkOf } from "@/features/feed/ownerMark";

import { isRequestMode } from "../cta/owner";
import type { ListingDetails } from "../listingData";

/**
 * The mark of the chip under the title and of its sheet (WP-83, WP-94, BR-APP-100, BR-APP-103), or `null` for no chip:
 * from the preview's flags until the card is there, then from the card's `owner.tier` (`self` or `verified`). Both go
 * through the rule of the feed's badge, so the chip keeps its words when the card replaces the preview.
 */
export function chipMarkOf(preview: OwnerMarkSignals, details: Pick<ListingDetails, "origin" | "is_owner" | "owner"> | null): OwnerMark | null {
  if (details === null) {
    return ownerMarkOf(preview);
  }
  const tier = details.owner?.tier ?? null;
  return ownerMarkOf({ origin: details.origin, is_owner: details.is_owner, owner_self: tier === "self", owner_verified: tier === "verified" });
}

/** The words of the chip and the title of its sheet. */
export const OWNER_CHIP_KEY: Record<OwnerMark, MessageKey> = {
  self: "owner.self",
  selfSource: "owner.selfSource",
  verified: "owner.verified",
};

const INFO_TEXT: Record<OwnerMark, MessageKey> = {
  self: "owner.info.selfText",
  selfSource: "owner.info.selfSourceText",
  verified: "owner.info.verifiedText",
};

/**
 * The info sheet (SCR-062, WP-94): the paragraph of the mark, which says where the listing comes from and what is not
 * checked; on a native listing HOMI's own check after it (DEC-77); and the foot, which names the bot's button only for
 * a legacy listing in request mode.
 */
export function ownerInfoOf(mark: OwnerMark, details: Pick<ListingDetails, "origin" | "contact">): { texts: MessageKey[]; foot: MessageKey } {
  const native = details.origin === "native";
  return {
    texts: native ? [INFO_TEXT[mark], "owner.info.checked"] : [INFO_TEXT[mark]],
    foot: !native && isRequestMode(details) ? "owner.info.footGate" : "owner.info.foot",
  };
}
