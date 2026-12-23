import type { MessageKey } from "@homi/i18n";

import { OWNER_CARD_KEY, type OwnerMarkSignals, ownerMarkOf } from "./ownerMark";
import type { ListingPreview } from "./types";
import { verdictToneOf } from "./verdict";

export type BadgeKind = "suspiciousCheap" | "checkPrice" | "ownerSelf" | "ownerVerified" | "owner" | "belowMarket";

/**
 * How the tag is drawn (legacy `badge.kind` since `index-CBlEKxdL.js`): `warn` for the two price warnings, `verified`
 * for the owner's mark (with the shield), `quiet` for «Хозяин»; «Ниже рынка» has no kind of its own, `plain`.
 */
export type BadgeTone = "warn" | "verified" | "quiet" | "plain";

export interface CardBadge {
  kind: BadgeKind;
  tone: BadgeTone;
  key: MessageKey;
}

/**
 * The one badge over a card's photo (BR-APP-026, BR-API-111), first match wins: «Подозрительно дёшево» >
 * «Проверьте цену» > the owner's mark (`ownerMarkOf`: «Опубликовано на HOMI», «Разместил хозяин» or «Хозяин подтвердил
 * номер») > «Хозяин» > «Ниже рынка». The pinned order is that of `index-Dbpp463V.js` and later, where «Хозяин» ranks
 * above «Ниже рынка». The market badges come from the verdict, so they need a delta as well
 * (`verdictToneOf`): «Ниже рынка» is the verdict tone `good`, not any negative delta.
 */
export function cardBadge(item: Pick<ListingPreview, "market"> & OwnerMarkSignals): CardBadge | null {
  const tone = verdictToneOf(item.market);
  if (tone === "suspicious") {
    return { kind: "suspiciousCheap", tone: "warn", key: "card.suspiciousCheap" };
  }
  if (tone === "check") {
    return { kind: "checkPrice", tone: "warn", key: "card.checkPrice" };
  }
  const mark = ownerMarkOf(item);
  if (mark !== null) {
    return { kind: mark === "verified" ? "ownerVerified" : "ownerSelf", tone: "verified", key: OWNER_CARD_KEY[mark] };
  }
  if (item.is_owner) {
    return { kind: "owner", tone: "quiet", key: "card.owner" };
  }
  if (tone === "good") {
    return { kind: "belowMarket", tone: "plain", key: "card.belowMarket" };
  }
  return null;
}
