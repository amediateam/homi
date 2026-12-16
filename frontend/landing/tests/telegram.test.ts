import { describe, expect, it, vi } from "vitest";

import * as search from "@homi/search";

import { botStartUrl, listingUrl, qrUrl, readSourceTag, showcaseUrl } from "../lib/links/telegram";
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
    ["s=123-45_6789", "s_web"],
    ["s=123-45_678", "s_web_123-45_678"],
  ])("attributes %s as %s", (query, payload) => {
    expect(botStartUrl(bot, readSourceTag(new URLSearchParams(query)))).toBe(`${base}?start=${payload}`);
  });

  it("cuts a tag to 40 characters and adds at most 13 characters for the visit", () => {
    const tag = "A".repeat(39) + ".ZZ";
    const result = botStartUrl(bot, readSourceTag(new URLSearchParams({ s: tag })), visit);
    const payload = new URL(result).searchParams.get("start");
    expect(payload).toBe(`s_web_${"a".repeat(39)}---v${visit}`);
    expect(payload).toHaveLength(59);
    expect(botStartUrl(bot, "123456789", visit)).toBe(`${base}?start=s_web--v${visit}`);
    expect(botStartUrl(bot, "hero", "invalid")).toBe(`${base}?start=s_web_hero`);
  });

  it("passes listing links through unchanged and keeps QR links plain", () => {
    const link = `${base}?startapp=l_123456789-web`;
    expect(listingUrl(link)).toBe(link);
    expect(qrUrl(bot)).toBe(base);
  });

  it.each([
    null,
    "",
    "javascript:alert(1)",
    "https://t.me.example/homi_example_bot?startapp=l_123-web",
    `${base}?startapp=l_0-web`,
    `${base}?startapp=l_12`,
    `${base}?startapp=l_12-web&start=s_web`,
  ])("rejects malformed listing URLs (%s)", (link) => {
    expect(listingUrl(link)).toBeNull();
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
