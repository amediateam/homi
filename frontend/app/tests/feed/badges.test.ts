import { describe, expect, it } from "vitest";

import { cardBadge } from "@/features/feed/badges";
import { type OwnerMark, ownerMarkOf } from "@/features/feed/ownerMark";

import { previewOf } from "../helpers/listing";

type Signals = { tone?: string; delta?: number | null; verified?: boolean; self?: boolean; origin?: "native" | "legacy"; owner?: boolean | null };

function badge({ tone, delta = -0.3, verified = false, self = false, origin = "legacy", owner = null }: Signals) {
  return cardBadge(
    previewOf({
      market: { label: null, median_delta: tone === undefined ? null : delta, tone: tone ?? null },
      origin,
      owner_self: self,
      owner_verified: verified,
      is_owner: owner,
    }),
  );
}

const kind = (signals: Signals) => badge(signals)?.kind ?? null;

describe("BR-APP-026: card badge priority", () => {
  it("gives each badge its key and the kind it is drawn with (since index-CBlEKxdL.js)", () => {
    expect(badge({ tone: "suspicious" })).toEqual({ kind: "suspiciousCheap", tone: "warn", key: "card.suspiciousCheap" });
    expect(badge({ tone: "check" })).toEqual({ kind: "checkPrice", tone: "warn", key: "card.checkPrice" });
    expect(badge({ verified: true })).toEqual({ kind: "ownerVerified", tone: "verified", key: "card.ownerVerified" });
    expect(badge({ self: true, verified: true, origin: "native" })).toEqual({ kind: "ownerSelf", tone: "verified", key: "card.ownerSelf" });
    expect(badge({ self: true, verified: true })).toEqual({ kind: "ownerSelf", tone: "verified", key: "card.ownerSelfSource" });
    expect(badge({ owner: true })).toEqual({ kind: "owner", tone: "quiet", key: "card.owner" });
    expect(badge({ tone: "good" })).toEqual({ kind: "belowMarket", tone: "plain", key: "card.belowMarket" });
  });

  it("ranks every pair of adjacent badges", () => {
    expect(kind({ tone: "suspicious", verified: true, owner: true })).toBe("suspiciousCheap");
    expect(kind({ tone: "check", verified: true, owner: true })).toBe("checkPrice");
    expect(kind({ tone: "check", self: true, owner: true })).toBe("checkPrice");
    expect(kind({ verified: true, owner: true, tone: "good" })).toBe("ownerVerified");
    expect(kind({ self: true, owner: true, tone: "good" })).toBe("ownerSelf");
    expect(kind({ owner: true, tone: "good" })).toBe("owner");
    expect(kind({ tone: "good" })).toBe("belowMarket");
  });

  it("puts the owner marks above «Ниже рынка» (since index-Dbpp463V.js)", () => {
    expect(badge({ owner: true, tone: "good" })?.key).toBe("card.owner");
    expect(badge({ verified: true, tone: "good" })?.key).toBe("card.ownerVerified");
  });

  it("takes «Ниже рынка» from the tone good, not from a negative delta, and only with a delta", () => {
    expect(kind({ tone: "no_repair", delta: -0.25 })).toBeNull();
    expect(kind({ tone: "weird", delta: -0.25 })).toBeNull();
    expect(kind({ tone: "good", delta: null })).toBeNull();
    expect(kind({ tone: "suspicious", delta: null })).toBeNull();
  });

  it("is null when nothing matches", () => {
    expect(badge({})).toBeNull();
    expect(badge({ owner: false, tone: "same", delta: 0.01 })).toBeNull();
    expect(badge({ tone: "high", delta: 0.4 })).toBeNull();
  });
});

describe("ownerMarkOf (WP-94): one rule for the badge, the shield, the chip and the sheet", () => {
  // [self, verified, origin, is_owner, mark]
  it.each<[boolean, boolean, string, boolean | null, OwnerMark | null]>([
    [true, true, "native", true, "self"],
    [true, false, "native", null, "self"],
    [true, true, "legacy", true, "selfSource"],
    [true, false, "legacy", true, "selfSource"],
    // An origin this client does not know: nothing is claimed about HOMI.
    [true, true, "partner", true, "selfSource"],
    [false, true, "legacy", true, "verified"],
    [false, true, "native", true, "verified"],
    [false, false, "native", true, null],
    // HOMI marked the author a realtor: neither mark stays.
    [true, true, "native", false, null],
    [false, true, "legacy", false, null],
  ])("self %s, verified %s, %s, is_owner %s → %s", (owner_self, owner_verified, origin, is_owner, mark) => {
    expect(ownerMarkOf({ owner_self, owner_verified, origin: origin as "native", is_owner })).toBe(mark);
  });
});
