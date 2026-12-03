import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { reportNoAccess } from "@/features/gates/noAccessReport";
import { tg } from "@/lib/telegram";

const fetchSpy = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();

beforeEach(() => {
  fetchSpy.mockResolvedValue(new Response(null, { status: 204 }));
  vi.stubGlobal("fetch", fetchSpy);
  vi.spyOn(tg, "initData").mockReturnValue("query_id=AAHomi&user=%7B%22id%22%3A1%7D&auth_date=1&hash=abc");
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  fetchSpy.mockReset();
});

describe("reportNoAccess (WP-90, DEC-118)", () => {
  it("posts the launch value, the action, the reason and the source as JSON with keepalive", () => {
    reportNoAccess("to_bot", "join", "fb12");

    expect(fetchSpy).toHaveBeenCalledOnce();
    const [url, init] = fetchSpy.mock.calls[0]!;
    expect(url).toBe("/bff/no-access");
    expect(init).toMatchObject({ method: "POST", keepalive: true, credentials: "same-origin" });
    expect((init.headers as Record<string, string>)["Content-Type"]).toBe("application/json");
    expect(JSON.parse(String(init.body))).toEqual({
      init_data: "query_id=AAHomi&user=%7B%22id%22%3A1%7D&auth_date=1&hash=abc",
      action: "to_bot",
      reason: "join",
      source: "fb12",
    });
  });

  it("sends a null source as null", () => {
    reportNoAccess("shown", "private", null);
    expect(JSON.parse(String(fetchSpy.mock.calls[0]![1].body))).toMatchObject({ source: null });
  });

  it("sends nothing outside Telegram", () => {
    vi.spyOn(tg, "initData").mockReturnValue("");
    reportNoAccess("shown", "private", null);
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it("swallows a rejected request and a fetch that throws at once", async () => {
    fetchSpy.mockRejectedValueOnce(new TypeError("Failed to fetch"));
    expect(() => reportNoAccess("support", "full", null)).not.toThrow();
    await Promise.resolve();

    fetchSpy.mockImplementationOnce(() => {
      throw new TypeError("keepalive not supported");
    });
    expect(() => reportNoAccess("post", "full", null)).not.toThrow();
    expect(fetchSpy).toHaveBeenCalledTimes(2);
  });
});
