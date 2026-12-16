import { existsSync } from "node:fs";

import { afterEach, expect, it, vi } from "vitest";

import { qrAsset } from "../lib/landing/qrAsset";

vi.mock("node:fs", () => ({ existsSync: vi.fn() }));
afterEach(() => { vi.unstubAllEnvs(); });

it("uses a bot-specific SVG when present, with a local-only fallback", () => {
  vi.mocked(existsSync).mockReturnValueOnce(true).mockReturnValue(false);
  vi.stubEnv("NEXT_PUBLIC_APP_ENV", "local");
  expect(qrAsset("homi_ci_bot")).toBe("/img/qr-homi_ci_bot.svg");
  expect(qrAsset("homi_ci_bot")).toBe("/img/qr-placeholder.svg");

  for (const env of ["staging", "production"]) {
    vi.stubEnv("NEXT_PUBLIC_APP_ENV", env);
    expect(() => qrAsset("homi_ci_bot")).toThrow("Missing landing QR at public/img/qr-homi_ci_bot.svg");
  }
});
