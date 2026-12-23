import type { MessageKey } from "@homi/i18n";

import type { ListingPreview } from "./types";

/**
 * What HOMI says about the owner of a listing (WP-94, BR-APP-026, BR-APP-100): he placed it on HOMI (`self`), he
 * placed it on the service HOMI reads (`selfSource`: "published on HOMI" would be false there), or he confirmed the
 * number of a listing from a channel (`verified`).
 */
export type OwnerMark = "self" | "selfSource" | "verified";

export type OwnerMarkSignals = Pick<ListingPreview, "origin" | "is_owner" | "owner_self" | "owner_verified">;

/**
 * The one rule of the mark, read by the badge, the map card's shield, the chip and the info sheet, so they always use
 * the same words. Self-placed wins over the confirmed number; HOMI's realtor mark (`is_owner === false`) takes the
 * mark away. An origin the client does not know never claims HOMI.
 */
export function ownerMarkOf({ origin, is_owner, owner_self, owner_verified }: OwnerMarkSignals): OwnerMark | null {
  if (is_owner === false) {
    return null;
  }
  if (owner_self) {
    return origin === "native" ? "self" : "selfSource";
  }
  return owner_verified ? "verified" : null;
}

/** The words on a card: the badge over the photo and the name of the map card's shield. */
export const OWNER_CARD_KEY: Record<OwnerMark, MessageKey> = {
  self: "card.ownerSelf",
  selfSource: "card.ownerSelfSource",
  verified: "card.ownerVerified",
};
