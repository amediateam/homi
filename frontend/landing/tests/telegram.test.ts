import { describe, expect, it, vi } from "vitest";

import * as search from "@homi/search";

import {
  botStartUrl, listingUrl, ownerAppUrl, ownerBotUrl, qrUrl, readSourceTag, showcaseUrl, supportUrl,
} from "../lib/links/telegram";
import type { LandingDeal } from "../lib/landing-data";

const bot = "homi_example_bot";
const base = `https://t.me/${bot}`;
const visit = "abcd0123xy";

describe("landing Telegram links", () => {
  it.each([
    ["s=Insta_1&utm_source=tg", "s_web_insta_1"],
    ["utm_source=tg", "s_web_tg"],
    ["s=&utm_source=tg", "s_web_tg"],
    ["utm_source=chatgpt.com", "s_web_chatgpt-com"],
    ["s=..a..", "s_web_a"],
    ["s=!!...", "s_web"],
    ["s=campaign--l123", "s_web_campaign-l123"],
    ["s=x--vabcdefghij", "s_web_x-vabcdefghij"],
    ["s=a---b", "s_web_a-b"],
    ["s=123-45_6789", "s_web"],
    ["s=123-45_678", "s_web_123-45_678"],
  ])("attributes %s as %s", (query, payload) => {
    expect(botStartUrl(bot, readSourceTag(new URLSearchParams(query)))).toBe(`${base}?start=${payload}`);
  });

  it("cuts a tag to 40 characters and adds at most 13 characters for the visit", () => {
    const tag = "A".repeat(41);
    const result = botStartUrl(bot, readSourceTag(new URLSearchParams({ s: tag })), visit);
    const payload = new URL(result).searchParams.get("start");
    expect(payload).toBe(`s_web_${"a".repeat(40)}--v${visit}`);
    expect(payload).toHaveLength(59);
    expect(botStartUrl(bot, "123456789", visit)).toBe(`${base}?start=s_web--v${visit}`);
    expect(botStartUrl(bot, "hero", "invalid")).toBe(`${base}?start=s_web_hero`);
  });

  it("collapses hyphens before cutting and trims a hyphen left at the cut", () => {
    const tag = `${"a".repeat(37)}---bcd`;
    expect(botStartUrl(bot, tag, visit)).toBe(`${base}?start=s_web_${"a".repeat(37)}-bc--v${visit}`);
    expect(botStartUrl(bot, `${"a".repeat(39)}.ZZ`, visit)).toBe(`${base}?start=s_web_${"a".repeat(39)}--v${visit}`);
  });

  it.each([1, 123456789, Number.MAX_SAFE_INTEGER])("builds listing links for %s with the configured bot", (number) => {
    expect(listingUrl(bot, number)).toBe(`${base}?startapp=l_${number}-web`);
  });

  it.each([0, -1, 1.5, NaN, Infinity, Number.MAX_SAFE_INTEGER + 1])("rejects invalid listing numbers (%s)", (number) => {
    expect(listingUrl(bot, number)).toBeNull();
  });

  it("keeps QR links plain", () => {
    expect(qrUrl(bot)).toBe(base);
  });

  it("opens the owner form with the exact Mini App and bot payloads", () => {
    expect(ownerAppUrl(bot)).toBe(`${base}?startapp=owner_new`);
    expect(ownerBotUrl(bot)).toBe(`${base}?start=owner_new`);
    expect(supportUrl("ExampleSupport")).toBe("https://t.me/ExampleSupport");
  });

  it("encodes showcase searches and canonicalizes district aliases", () => {
    expect(showcaseUrl(bot, { deal: "rent", district: "yunusobod", rooms: 2, priceMax: 700, ownersOnly: true }))
      .toBe(`${base}?startapp=f_rent-ctashkent-dyunusobod-r2-m700-o-web`);
    expect(showcaseUrl(bot, { deal: "sale", district: "chilanzar" }))
      .toBe(`${base}?startapp=f_sale-ctashkent-dchilonzor-web`);
    expect(showcaseUrl(bot, { deal: "sale" })).toBe(`${base}?startapp=f_sale-ctashkent-web`);
  });

  it("keeps the longest permitted showcase filter within Telegram's 64-character bound", () => {
    const link = showcaseUrl(bot, {
      deal: "sale",
      district: "mirzo_ulugbek",
      rooms: 4,
      priceMax: 9999999,
      ownersOnly: true,
    });
    const payload = new URL(link).searchParams.get("startapp");
    expect(payload).toBe("f_sale-ctashkent-dmirzo_ulugbek-r4-m9999999-o-web");
    expect(payload?.length).toBeLessThanOrEqual(64);
  });

  it("falls back to the plain attributed start for invalid filters", () => {
    expect(showcaseUrl(bot, { deal: "rent", district: "fixture_unknown" }, "Hero"))
      .toBe(`${base}?start=s_web_hero`);
    expect(showcaseUrl(bot, { deal: "rent", rooms: 5 })).toBe(`${base}?start=s_web`);
    expect(showcaseUrl(bot, { deal: "weekly" as LandingDeal })).toBe(`${base}?start=s_web`);
  });

  it("falls back if the encoder throws for a valid district", () => {
    const encode = vi.spyOn(search, "encodeLaunchFilter").mockImplementationOnce(() => {
      throw new RangeError("Invalid launch parameter");
    });
    try {
      expect(showcaseUrl(bot, { deal: "rent", district: "chilanzar" }, "Hero")).toBe(`${base}?start=s_web_hero`);
      expect(encode).toHaveBeenCalledWith(expect.objectContaining({ district: "chilonzor", source: "web" }));
    } finally {
      encode.mockRestore();
    }
  });
});
