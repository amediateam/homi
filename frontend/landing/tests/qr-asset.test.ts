import { statSync } from "node:fs";

import { afterEach, expect, it, vi } from "vitest";

import { qrAsset } from "../lib/landing/qrAsset";

vi.mock("node:fs", () => ({ statSync: vi.fn() }));
afterEach(() => { vi.unstubAllEnvs(); });

it("uses a regular bot-specific SVG and falls back locally for a missing file or directory", () => {
  vi.mocked(statSync, { partial: true })
    .mockReturnValueOnce({ isFile: () => true })
    .mockReturnValueOnce(undefined)
    .mockReturnValueOnce({ isFile: () => false });
  vi.stubEnv("NEXT_PUBLIC_APP_ENV", "local");
  expect(qrAsset("homi_ci_bot")).toBe("/img/qr-homi_ci_bot.svg");
  expect(qrAsset("homi_ci_bot")).toBe("/img/qr-placeholder.svg");
  expect(qrAsset("homi_ci_bot")).toBe("/img/qr-placeholder.svg");
});

it.each(["staging", "production"])("requires a regular bot-specific file in %s", (env) => {
  vi.mocked(statSync, { partial: true })
    .mockReturnValueOnce(undefined)
    .mockReturnValueOnce({ isFile: () => false });
  vi.stubEnv("NEXT_PUBLIC_APP_ENV", env);
  expect(() => qrAsset("homi_ci_bot")).toThrow("Missing landing QR at public/img/qr-homi_ci_bot.svg");
  expect(() => qrAsset("homi_ci_bot")).toThrow("Missing landing QR at public/img/qr-homi_ci_bot.svg");
});
