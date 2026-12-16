import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const key = "homi-visit";
const load = () => import("../lib/analytics/visit");

beforeEach(() => {
  vi.resetModules();
  sessionStorage.clear();
});

afterEach(() => {
  vi.restoreAllMocks();
  sessionStorage.clear();
});

describe("landing visit ID", () => {
  it("generates ten characters from crypto and reuses valid session storage", async () => {
    const cryptoBytes = vi.spyOn(crypto, "getRandomValues");
    const { getVisitId, isVisitId } = await load();
    const id = getVisitId();
    expect(isVisitId(id)).toBe(true);
    expect(cryptoBytes).toHaveBeenCalled();
    expect(sessionStorage.getItem(key)).toBe(id);
    cryptoBytes.mockClear();
    expect(getVisitId()).toBe(id);
    expect(cryptoBytes).not.toHaveBeenCalled();
  });

  it.each(["bad", "UPPERCASE0", "12345678900"])("regenerates invalid storage (%s)", async (invalid) => {
    sessionStorage.setItem(key, invalid);
    const { getVisitId } = await load();
    const id = getVisitId();
    expect(id).toMatch(/^[a-z0-9]{10}$/);
    expect(sessionStorage.getItem(key)).toBe(id);
  });

  it("shares a fallback across the page when reading storage throws and renews it on the next page", async () => {
    vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => { throw new Error("Blocked"); });
    const cryptoBytes = vi.spyOn(crypto, "getRandomValues");
    const { getVisitId } = await load();
    const first = getVisitId();
    expect(first).toMatch(/^[a-z0-9]{10}$/);
    cryptoBytes.mockClear();
    expect(getVisitId()).toBe(first);
    expect(cryptoBytes).not.toHaveBeenCalled();

    vi.resetModules();
    const next = (await load()).getVisitId();
    expect(next).toMatch(/^[a-z0-9]{10}$/);
    expect(next).not.toBe(first);
    expect(cryptoBytes).toHaveBeenCalled();
  });

  it("reuses the generated fallback when writing storage throws", async () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => { throw new Error("Blocked"); });
    const { getVisitId } = await load();
    const id = getVisitId();
    expect(id).toMatch(/^[a-z0-9]{10}$/);
    expect(getVisitId()).toBe(id);
  });
});
