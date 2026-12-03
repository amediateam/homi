import { type NextRequest, NextResponse } from "next/server";

import { forwardedFor, forwardedForHeaders } from "@/lib/api/forwarded";
import { sameOrigin } from "@/lib/security/sameOrigin";
import { apiBaseUrl } from "@/lib/session/server";

/**
 * The no-access screen's report (WP-90, DEC-118; `features/gates/noAccessReport.ts`): forwards `{ init_data, action,
 * reason, source }` to the public `POST /api/v1/no-access`, which verifies the launch value — a refused user has no
 * session, so nothing here reads or sends one. Every answer is `204` with no body, whatever the API answered: the
 * report is fire-and-forget. Only same-origin JSON within `MAX_BYTES` is read, and only a body of the API's shape is
 * forwarded (anything else would be its `422`). The request's `X-Forwarded-For` goes along, so the API's per-address
 * limit counts the client (WP-40). An API error or an unreachable API is one log line with the status only: never the
 * body, the launch value or an address.
 */

/** The API takes a launch value of up to 4 096 bytes; the rest of the body is a few dozen. */
const MAX_BYTES = 5 * 1024;
const INIT_DATA_MAX_BYTES = 4096;
const API_TIMEOUT_MS = 5000;

const ACTIONS = ["shown", "to_bot", "back", "post", "support"];
const REASONS = ["private", "invite", "full", "blocked", "join", "paused"];
const SOURCE = /^[a-z0-9_-]{1,64}$/;

function done(): NextResponse {
  const response = new NextResponse(null, { status: 204 });
  response.headers.set("Cache-Control", "private, no-store");
  return response;
}

function bytes(text: string): number {
  return new TextEncoder().encode(text).length;
}

/** The report to forward, or `null` when the body is not of the API's shape. */
function reportOf(body: unknown): { init_data: string; action: string; reason: string; source: string | null } | null {
  if (typeof body !== "object" || body === null) {
    return null;
  }
  const { init_data: initData, action, reason, source } = body as Record<string, unknown>;
  if (typeof initData !== "string" || initData === "" || bytes(initData) > INIT_DATA_MAX_BYTES) {
    return null;
  }
  if (typeof action !== "string" || !ACTIONS.includes(action) || typeof reason !== "string" || !REASONS.includes(reason)) {
    return null;
  }
  if (source !== null && source !== undefined && (typeof source !== "string" || !SOURCE.test(source))) {
    return null;
  }
  return { init_data: initData, action, reason, source: source ?? null };
}

export async function POST(request: NextRequest): Promise<NextResponse> {
  if (!sameOrigin(request, false) || !(request.headers.get("content-type") ?? "").startsWith("application/json")) {
    return done();
  }
  // A declared length over the limit is refused before the body is read.
  if (Number(request.headers.get("content-length") ?? 0) > MAX_BYTES) {
    return done();
  }
  const raw = await request.text();
  if (bytes(raw) > MAX_BYTES) {
    return done();
  }
  let report: ReturnType<typeof reportOf>;
  try {
    report = reportOf(JSON.parse(raw));
  } catch {
    return done();
  }
  if (report === null) {
    return done();
  }
  let status = 0;
  try {
    const response = await fetch(`${apiBaseUrl()}/no-access`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-Request-Id": crypto.randomUUID().replaceAll("-", ""),
        ...forwardedForHeaders(forwardedFor(request.headers)),
      },
      body: JSON.stringify(report),
      cache: "no-store",
      signal: AbortSignal.timeout(API_TIMEOUT_MS),
    });
    status = response.status;
  } catch {
    // Unreachable or timed out: logged below as status 0.
  }
  if (status < 200 || status >= 300) {
    console.warn(JSON.stringify({ event: "no_access_report_failed", status }));
  }
  return done();
}
