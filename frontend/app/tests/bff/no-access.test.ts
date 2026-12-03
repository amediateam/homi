import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { POST } from "@/app/bff/no-access/route";

const API = "https://api.test/api/v1";
const INIT_DATA = "query_id=AAHomiNoAccess&user=%7B%22id%22%3A279058397%7D&auth_date=1764838800&hash=0123456789abcdef";
const REPORT = { init_data: INIT_DATA, action: "back", reason: "blocked", source: "fb12" };
let logs: unknown[][] = [];
let fetch: ReturnType<typeof vi.fn<(url: string, init: RequestInit) => Promise<Response>>>;

beforeEach(() => {
  vi.stubEnv("API_URL", API);
  vi.stubEnv("NEXT_PUBLIC_APP_ENV", "ci");
  logs = [];
  for (const level of ["log", "info", "warn", "error", "debug"] as const) {
    vi.spyOn(console, level).mockImplementation((...args: unknown[]) => void logs.push(args));
  }
  fetch = vi.fn(async () => new Response(null, { status: 204 }));
  vi.stubGlobal("fetch", fetch);
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
});

function post(body: string, headers: Record<string, string> = {}) {
  return POST(
    new NextRequest("https://app.test/bff/no-access", {
      method: "POST",
      body,
      headers: { host: "app.test", origin: "https://app.test", "content-type": "application/json", ...headers },
    }),
  );
}

async function expectDone(response: Promise<Response>) {
  const answer = await response;
  expect(answer.status).toBe(204);
  expect(await answer.text()).toBe("");
  expect(answer.headers.get("cache-control")).toBe("private, no-store");
}

describe("POST /bff/no-access (WP-90, DEC-118)", () => {
  it("forwards the report to POST /no-access without a session, with the request's X-Forwarded-For", async () => {
    await expectDone(post(JSON.stringify({ ...REPORT, extra: "dropped" }), { "x-forwarded-for": "203.0.113.7", cookie: "homi_session=7%7Ctoken" }));

    expect(fetch).toHaveBeenCalledOnce();
    const [url, init] = fetch.mock.calls[0]!;
    const headers = init.headers as Record<string, string>;
    expect(url).toBe(`${API}/no-access`);
    expect(init.method).toBe("POST");
    expect(JSON.parse(String(init.body))).toEqual(REPORT);
    expect(headers["X-Forwarded-For"]).toBe("203.0.113.7");
    expect(headers.Authorization).toBeUndefined();
    expect(headers["Content-Type"]).toBe("application/json");
  });

  it("forwards a missing source as null", async () => {
    const withoutSource: Record<string, unknown> = { ...REPORT };
    delete withoutSource.source;
    await expectDone(post(JSON.stringify(withoutSource)));
    expect(JSON.parse(String(fetch.mock.calls[0]![1].body))).toEqual({ ...withoutSource, source: null });
  });

  it.each([204, 401, 422, 429, 500, 503])("answers 204 whatever the API answered (%i)", async (status) => {
    fetch.mockResolvedValueOnce(new Response(status === 204 ? null : JSON.stringify({ code: "x" }), { status }));
    await expectDone(post(JSON.stringify(REPORT)));
  });

  it("answers 204 when the API cannot be reached", async () => {
    fetch.mockRejectedValueOnce(new TypeError("fetch failed"));
    await expectDone(post(JSON.stringify(REPORT)));
  });

  it("logs an API error with its status only, never the launch value", async () => {
    fetch.mockResolvedValueOnce(new Response(JSON.stringify({ code: "invalid_init_data" }), { status: 401 }));
    await post(JSON.stringify(REPORT), { "x-forwarded-for": "203.0.113.7" });
    fetch.mockRejectedValueOnce(new TypeError(`fetch failed ${INIT_DATA}`));
    await post(JSON.stringify(REPORT));

    expect(logs.map((args) => args.join(" "))).toEqual([
      JSON.stringify({ event: "no_access_report_failed", status: 401 }),
      JSON.stringify({ event: "no_access_report_failed", status: 0 }),
    ]);
  });

  it("logs nothing when the API takes the report", async () => {
    await post(JSON.stringify(REPORT));
    expect(logs).toEqual([]);
  });

  it.each([
    ["another origin", JSON.stringify(REPORT), { origin: "https://evil.test" }],
    ["not JSON", "init_data=x", { "content-type": "application/x-www-form-urlencoded" }],
    ["a declared length over 5 KB", JSON.stringify(REPORT), { "content-length": String(5 * 1024 + 1) }],
    ["a body over 5 KB", JSON.stringify({ ...REPORT, pad: "x".repeat(5 * 1024) }), {}],
    ["broken JSON", "{", {}],
    ["no launch value", JSON.stringify({ ...REPORT, init_data: "" }), {}],
    ["a launch value over 4 096 bytes", JSON.stringify({ ...REPORT, init_data: "я".repeat(2049) }), {}],
    ["an unknown action", JSON.stringify({ ...REPORT, action: "clicked" }), {}],
    ["an unknown reason", JSON.stringify({ ...REPORT, reason: "granted" }), {}],
    ["a source with capitals", JSON.stringify({ ...REPORT, source: "Share" }), {}],
    ["a source that is a number", JSON.stringify({ ...REPORT, source: 12 }), {}],
    ["an array", JSON.stringify([REPORT]), {}],
  ])("forwards nothing for %s and still answers 204", async (_, body, headers) => {
    await expectDone(post(body, headers));
    expect(fetch).not.toHaveBeenCalled();
  });
});
