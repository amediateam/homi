import { syntheticInitData } from "@homi/testing";
import { describe, expect, it } from "vitest";

import { parseLaunch } from "@/lib/deeplinks/parse";

const launch = (startParam?: string) => syntheticInitData({}, { startParam });

describe("parseLaunch (TMA-010 … TMA-012)", () => {
  it("l_<number> opens the listing; the source follows the suffix", () => {
    const cases: [string, number, string][] = [
      ["l_123", 123, "share"],
      ["l_123-web", 123, "web"],
      ["l_123-fb12", 123, "fb12"],
      ["l_123-tg7", 123, "tg7"],
      ["l_123-ig1234", 123, "ig1234"],
      ["l_123-ig12345", 123, "share"],
      ["l_123-fb", 123, "share"],
      ["l_123-seo", 123, "seo"],
      ["l_123-seo-example_channel-45", 123, "seo"],
      ["l_123-seoul_flats-45", 123, "share"],
      ["l_123-bot", 123, "share_bot"],
      ["l_123-bot-example_channel-45", 123, "share_bot"],
      ["l_123-bot-", 123, "share_bot"],
      ["l_123-bots", 123, "share"],
      ["l_123-bots_flats-45", 123, "share"],
    ];
    for (const [startParam, number, source] of cases) {
      expect(parseLaunch(launch(startParam), ""), startParam).toMatchObject({ listingNumber: number, source, entry: "link" });
    }
  });

  it("a post address comes from l_<n>-[seo-|bot-]<channel>-<post>", () => {
    expect(parseLaunch(launch("l_123-seo-example_channel-45"), "").postUrl).toBe("https://t.me/example_channel/45");
    expect(parseLaunch(launch("l_9-homi_rent-123456"), "").postUrl).toBe("https://t.me/homi_rent/123456");
    expect(parseLaunch(launch("l_9-seoul_flats-45"), "").postUrl).toBe("https://t.me/seoul_flats/45");
    expect(parseLaunch(launch("l_9-bot-example_channel-45"), "").postUrl).toBe("https://t.me/example_channel/45");
    expect(parseLaunch(launch("l_9-bots_flats-45"), "").postUrl).toBe("https://t.me/bots_flats/45");
    expect(parseLaunch(launch("l_9-bot"), "").postUrl).toBeNull();
    expect(parseLaunch(launch("l_9-abc-1"), "").postUrl).toBeNull();
    expect(parseLaunch(launch("l_9-web"), "").postUrl).toBeNull();
  });

  it("a filter start parameter wins over listing, radar, owner and news queries", () => {
    const param = "f_rent-ctashkent-dyunusobod-r2-m700-o-web";
    const query = "?listing=7&radar=01JD0000000000000000000001&owner=new&news=pets&map=leaflet&mapdebug";
    expect(parseLaunch(launch(param), query)).toMatchObject({
      filter: { deal: "rent", city: "tashkent", district: "yunusobod", rooms: 2, priceMax: 700, ownersOnly: true, source: "web" },
      filterParam: param,
      listingNumber: null,
      radarId: null,
      owner: null,
      news: null,
      contact: false,
      entry: "filter",
      source: "web",
      mapOverride: "leaflet",
      mapDebug: true,
    });
  });

  it("falls through on a broken filter and takes source only from a reached segment", () => {
    expect(parseLaunch(launch("f_rent-c1"), "?listing=7")).toMatchObject({ filter: null, entry: "link", listingNumber: 7 });
    expect(parseLaunch(launch("f_rent-c1"), "")).toMatchObject({ filter: null, entry: "menu" });
    expect(parseLaunch(launch("f_rent-ctashkent-r9-web"), "?listing=7")).toMatchObject({ entry: "filter", source: null, listingNumber: null });
  });

  it("refuses numbers that are not positive safe integers", () => {
    for (const startParam of ["l_abc", "l_0", "l_12345678901234567", "l_-5", "x_12"]) {
      expect(parseLaunch(launch(startParam), "").listingNumber, startParam).toBeNull();
    }
  });

  it("?listing= opens the listing when start_param has none, and start_param wins over it", () => {
    expect(parseLaunch(launch(), "?listing=7")).toMatchObject({ listingNumber: 7, source: null, entry: "link" });
    expect(parseLaunch(launch("l_42-web"), "?listing=7")).toMatchObject({ listingNumber: 42, source: "web" });
    expect(parseLaunch(launch(), "?listing=0").listingNumber).toBeNull();
  });

  it("?news= and ?map= follow their patterns", () => {
    expect(parseLaunch(launch(), "?news=pets")).toMatchObject({ news: "pets", entry: "news" });
    expect(parseLaunch(launch(), "?news=Pets!").news).toBeNull();
    expect(parseLaunch(launch(), "?news=pets&listing=5").entry).toBe("link");
    expect(parseLaunch(launch(), "?map=leaflet").mapOverride).toBe("leaflet");
    expect(parseLaunch(launch(), "?map=svg").mapOverride).toBeNull();
    expect(parseLaunch(launch(), "")).toMatchObject({ entry: "menu", listingNumber: null, news: null, source: null });
  });

  it("?map= takes gl, leaflet and auto only; ?mapdebug counts when present, with or without a value", () => {
    expect(parseLaunch(launch(), "?map=gl").mapOverride).toBe("gl");
    expect(parseLaunch(launch(), "?map=auto").mapOverride).toBe("auto");
    expect(parseLaunch(launch(), "?map=GL").mapOverride).toBeNull();
    expect(parseLaunch(launch(), "?mapdebug").mapDebug).toBe(true);
    expect(parseLaunch(launch(), "?map=gl&mapdebug=1")).toMatchObject({ mapOverride: "gl", mapDebug: true });
    expect(parseLaunch(launch(), "?map=gl").mapDebug).toBe(false);
    expect(parseLaunch(launch(), "?mapdebugger").mapDebug).toBe(false);
    expect(parseLaunch(launch(), "").mapDebug).toBe(false);
  });

  it("never throws on garbage", () => {
    expect(() => parseLaunch("%%%", "?%%")).not.toThrow();
    expect(parseLaunch("", "").entry).toBe("menu");
  });

  it("is memoised per input", () => {
    expect(parseLaunch(launch("l_1"), "")).toBe(parseLaunch(launch("l_1"), ""));
  });
});
