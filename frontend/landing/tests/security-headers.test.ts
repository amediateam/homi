import { describe, expect, it } from "vitest";

import { securityHeaders } from "../lib/security-headers";
import nextConfig from "../next.config";

describe("landing security headers", () => {
  it.each([false, true])("returns exactly one policy (development: %s)", (development) => {
    const headers = securityHeaders({ development, mediaUrl: "https://cdn.homi.loc/media/" });
    const policies = headers.filter(({ key }) => key === "Content-Security-Policy");
    expect(policies).toHaveLength(1);
    expect(policies[0].value.split("; ")).toEqual([
      "default-src 'self'",
      "script-src 'self' 'unsafe-inline'" + (development ? " 'unsafe-eval'" : ""),
      "style-src 'self' 'unsafe-inline'",
      "img-src 'self' data: blob: https://cdn.homi.loc",
      "font-src 'self' data:",
      "connect-src 'self'",
      "worker-src 'self' blob:",
      "object-src 'none'",
      "base-uri 'none'",
      "form-action 'self' https://t.me",
      "frame-ancestors 'none'",
    ]);
    expect(headers).toContainEqual({ key: "Referrer-Policy", value: "no-referrer" });
    expect(headers).toContainEqual({ key: "X-Content-Type-Options", value: "nosniff" });
  });

  it("adds a configured report URI and prevents accidental extra policies", () => {
    expect(securityHeaders({ reportUri: "/csp-report" })[0].value.endsWith("; report-uri /csp-report")).toBe(true);
    expect(() => securityHeaders({ reportUri: "/csp-report; default-src *" })).toThrow("CSP_REPORT_URI");
    expect(securityHeaders()[0].value).toContain("img-src 'self' data: blob:;");
  });
});

it("pins the landing revalidation profile", () => {
  expect(nextConfig.cacheLife?.landing).toEqual({ stale: 300, revalidate: 60, expire: 300 });
});
