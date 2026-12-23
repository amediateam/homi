import { cleanup, render, screen } from "@testing-library/react";
import { createElement } from "react";
import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("next/navigation", () => ({ usePathname: () => "/listing/1/owner", useSearchParams: () => new URLSearchParams() }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => "/listing/1/owner", useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }));
vi.mock("@/lib/navigation/useBack", () => ({ useBack: () => ({ canGoBack: true, back: vi.fn() }) }));

import { OwnerChip } from "@/features/listing/owner/OwnerChip";
import { OwnerInfoSheet } from "@/features/listing/owner/OwnerInfoSheet";
import { chipMarkOf, ownerInfoOf } from "@/features/listing/owner/ownerTier";
import { countOwnerTip, dismissOwnerTip, ownerTipDue } from "@/features/listing/owner/ownerTip";
import type { ListingDetails } from "@/features/listing/listingData";

import { previewOf } from "../helpers/listing";
import { withIntl } from "../settings/harness";

const owner = (tier: string | null, fields: Record<string, unknown> = {}) => ({ tier, mine: false, listing_id: null, entry: false, response_minutes: null, description: null, ...fields });
const details = (fields: Record<string, unknown>) =>
  ({ number: 1, origin: "native", is_owner: true, owner: owner("self"), contact: { has_phone: false, contact_url: null, contact_paid: false, mode: null, request: null }, ...fields }) as unknown as ListingDetails;

afterEach(() => window.localStorage.clear());

describe("chipMarkOf (WP-94, BR-APP-100, default 21)", () => {
  it("reads the card's tier: self and verified have a chip, a claimed owner, none and a realtor mark have not", () => {
    const preview = previewOf();
    expect(chipMarkOf(preview, details({}))).toBe("self");
    expect(chipMarkOf(preview, details({ origin: "legacy" }))).toBe("selfSource");
    expect(chipMarkOf(preview, details({ origin: "legacy", owner: owner("verified") }))).toBe("verified");
    expect(chipMarkOf(preview, details({ owner: owner("claimed") }))).toBeNull();
    expect(chipMarkOf(preview, details({ owner: owner(null) }))).toBeNull();
    expect(chipMarkOf(preview, details({ is_owner: false }))).toBeNull();
  });

  // The server's pairs of the preview's flags and the card's tier.
  it.each([
    ["native", true, true, "self"],
    ["legacy", true, true, "self"],
    ["legacy", false, true, "verified"],
    ["legacy", false, false, "claimed"],
  ] as const)("keeps its words when the card replaces the preview: %s, self %s, verified %s", (origin, owner_self, owner_verified, tier) => {
    const preview = previewOf({ origin, is_owner: true, owner_self, owner_verified });
    expect(chipMarkOf(preview, null)).toBe(chipMarkOf(preview, details({ origin, owner: owner(tier) })));
  });
});

describe("ownerInfoOf (WP-94, SCR-062, DEC-77)", () => {
  const request = { contact: { mode: "request", request: null } };

  it.each([
    ["a native self-placed listing: HOMI's sentence, then its own check", "self", details(request), ["owner.info.selfText", "owner.info.checked"], "owner.info.foot"],
    ["placed on the source: its own sentence, no check of HOMI's", "selfSource", details({ origin: "legacy" }), ["owner.info.selfSourceText"], "owner.info.foot"],
    ["a confirmed number", "verified", details({ origin: "legacy", owner: owner("verified") }), ["owner.info.verifiedText"], "owner.info.foot"],
    ["a legacy listing in request mode names the bot's button", "selfSource", details({ origin: "legacy", ...request }), ["owner.info.selfSourceText"], "owner.info.footGate"],
  ] as const)("%s", (_, mark, card, texts, foot) => {
    expect(ownerInfoOf(mark, card)).toEqual({ texts, foot });
  });
});

describe("the chip and its sheet", () => {
  afterEach(cleanup);

  it.each([
    ["self", "native", "Опубликовано на HOMI", /^Автор сам разместил это объявление на HOMI/, 2],
    ["selfSource", "legacy", "Разместил хозяин", /^Автор сам разместил это объявление в сервисе, из которого мы его получили/, 1],
    ["verified", "legacy", "Хозяин подтвердил номер", /^Объявление из Telegram-канала/, 1],
  ] as const)("%s: the sheet's title is the chip's words over the paragraph", (mark, origin, words, text, paragraphs) => {
    render(withIntl(createElement(OwnerChip, { number: 1, mark, loaded: true })));
    expect(document.querySelector("[data-owner-chip] > button")?.textContent).toBe(words);
    cleanup();

    render(withIntl(createElement(OwnerInfoSheet, { mark, details: details({ origin }) })));
    expect(screen.getByRole("dialog", { name: words })).toBeTruthy();
    const shown = [...document.querySelectorAll("[data-owner-text]")].map((node) => node.textContent);
    expect(shown).toHaveLength(paragraphs);
    expect(shown[0]).toMatch(text);
    expect(shown[0]).toMatch(/Не переводите предоплату, пока не увидите квартиру и договор\.$/);
  });
});

describe("the chip's tip counter (BR-APP-101, homi-owner-tip)", () => {
  it("is due twice, then never; a dismissal ends it at once", () => {
    expect(ownerTipDue()).toBe(true);
    countOwnerTip();
    expect(ownerTipDue()).toBe(true);
    countOwnerTip();
    expect(ownerTipDue()).toBe(false);
    window.localStorage.clear();
    dismissOwnerTip();
    expect(ownerTipDue()).toBe(false);
    expect(window.localStorage.getItem("homi-owner-tip")).toBe("done");
  });
});
