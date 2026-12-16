import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { brand } from "@homi/config";

import { getLandingBrand } from "../lib/brand";

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", undefined);
  vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", "homi_example_bot");
  vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", undefined);
});

afterEach(() => vi.unstubAllEnvs());

describe("landing brand", () => {
  it("uses HOMI's public defaults with no Instagram, profiles or support contact", () => {
    expect(brand).toEqual({
      name: "HOMI",
      siteUrl: "https://homi.uz",
      instagramUrl: null,
      profiles: [],
    });
    expect(getLandingBrand()).toEqual({
      ...brand,
      botUsername: "homi_example_bot",
      supportUsername: null,
    });
  });

  it("uses the public site and support username for the environment", () => {
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://landing.example.test");
    vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", "HomiSupport");
    expect(getLandingBrand()).toMatchObject({
      siteUrl: "https://landing.example.test",
      supportUsername: "HomiSupport",
    });
  });

  it.each([undefined, "", "@homi_bot", "a b_bot", "1name_bot", "abc", "x".repeat(33)])(
    "rejects a missing or invalid bot username (%s)",
    (username) => {
      vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", username);
      expect(getLandingBrand).toThrow(/NEXT_PUBLIC_TELEGRAM_BOT_USERNAME/);
    },
  );

  it("validates the optional support username too", () => {
    vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", "support/bot");
    expect(getLandingBrand).toThrow(/NEXT_PUBLIC_SUPPORT_USERNAME/);
  });
});
