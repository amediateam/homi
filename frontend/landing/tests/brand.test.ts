import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { brand } from "@homi/config";

import { getLandingBrand } from "../lib/brand";

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_SITE_URL", undefined);
  vi.stubEnv("NEXT_PUBLIC_TELEGRAM_BOT_USERNAME", "homi_example_bot");
  vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", undefined);
  vi.stubEnv("NEXT_PUBLIC_LLM_VENDOR", undefined);
  vi.stubEnv("NEXT_PUBLIC_TRANSCRIPTION_VENDOR", undefined);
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
      llmVendor: null,
      transcriptionVendor: null,
      botUsername: "homi_example_bot",
      supportUsername: null,
    });
  });

  it("uses a configured model vendor and treats a blank display name as absent", () => {
    vi.stubEnv("NEXT_PUBLIC_LLM_VENDOR", "  Example AI  ");
    expect(getLandingBrand().llmVendor).toBe("Example AI");
    vi.stubEnv("NEXT_PUBLIC_LLM_VENDOR", "   ");
    expect(getLandingBrand().llmVendor).toBeNull();
  });

  it("reads transcription independently, including voice-only and blank configurations", () => {
    vi.stubEnv("NEXT_PUBLIC_TRANSCRIPTION_VENDOR", "  Example Speech  ");
    expect(getLandingBrand()).toMatchObject({ llmVendor: null, transcriptionVendor: "Example Speech" });
    vi.stubEnv("NEXT_PUBLIC_LLM_VENDOR", "Example AI");
    expect(getLandingBrand()).toMatchObject({ llmVendor: "Example AI", transcriptionVendor: "Example Speech" });
    vi.stubEnv("NEXT_PUBLIC_TRANSCRIPTION_VENDOR", "  ");
    expect(getLandingBrand().transcriptionVendor).toBeNull();
  });

  it("uses the public site and support username for the environment", () => {
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "https://landing.example.test");
    vi.stubEnv("NEXT_PUBLIC_SUPPORT_USERNAME", "HomiSupport");
    expect(getLandingBrand()).toMatchObject({
      siteUrl: "https://landing.example.test",
      supportUsername: "HomiSupport",
    });
  });

  it("accepts an HTTP origin with a port and an optional trailing slash", () => {
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", "http://127.0.0.1:3000/");
    expect(getLandingBrand().siteUrl).toBe("http://127.0.0.1:3000");
  });

  it.each([
    "", "landing.example.test", "ftp://landing.example.test", "https:landing.example.test",
    "https:///landing.example.test", "https://user:pass@landing.example.test", "https://@landing.example.test",
    "https://landing.example.test/path", "https://landing.example.test/.", "https://landing.example.test/?",
    "https://landing.example.test/?s=campaign", "https://landing.example.test/#", "https://landing.example.test/#main",
    "https://landing.example.test:65536", "https://landing.example.test\n", "https://landing.example.test\\",
  ])("rejects a site URL outside the origin format (%j)", (siteUrl) => {
    vi.stubEnv("NEXT_PUBLIC_SITE_URL", siteUrl);
    expect(getLandingBrand).toThrow(/NEXT_PUBLIC_SITE_URL/);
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
