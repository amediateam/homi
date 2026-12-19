import { cacheLife } from "next/cache";
import { expect, it, vi } from "vitest";

import { getPins } from "../lib/cached-landing-data";
import * as landingData from "../lib/landing-data";

vi.mock("next/cache", () => ({ cacheLife: vi.fn() }));
vi.mock("../lib/landing-data");

it("keeps the pins for the page's time and a failure for seconds only", async () => {
  vi.mocked(landingData.getPins).mockResolvedValueOnce({ source: "stub", data: {} as landingData.LandingPinsData });
  await getPins("ru", "rent");
  expect(vi.mocked(cacheLife).mock.lastCall).toEqual(["landing"]);

  vi.mocked(landingData.getPins).mockResolvedValueOnce(null);
  await expect(getPins("ru", "rent")).resolves.toBeNull();
  expect(vi.mocked(cacheLife).mock.lastCall).toEqual([{ stale: 0, revalidate: 10, expire: 60 }]);
});

it("keeps a failed rent snapshot prerenderable on the home page", async () => {
  vi.mocked(landingData.getPins).mockResolvedValueOnce(null);
  await expect(getPins("uz", "rent", "page")).resolves.toBeNull();
  expect(landingData.getPins).toHaveBeenCalledWith("uz", "rent");
  expect(vi.mocked(cacheLife).mock.lastCall).toEqual(["landing"]);
});
