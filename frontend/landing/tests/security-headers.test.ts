import { afterEach, describe, expect, it, vi } from "vitest";

import { securityHeaders } from "../lib/security-headers";
import nextConfig from "../next.config";

afterEach(() => vi.unstubAllEnvs());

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

  it.each(["*.example.test", "%2A.example.test:8443", "cdn%2a.example.test"])(
    "rejects a parsed wildcard hostname %s for photos, reports and analytics",
    (host) => {
      const origin = `https://${host}`;
      expect(() => securityHeaders({ mediaUrl: `${origin}/media` })).toThrow("NEXT_PUBLIC_CDN_URL");
      expect(() => securityHeaders({ reportUri: `${origin}/report` })).toThrow("CSP_REPORT_URI");
      expect(securityHeaders({ postHogKey: "phc_test", postHogHost: origin })).toEqual(securityHeaders());
    },
  );

  it("checks only the report hostname for wildcards", () => {
    const reportUri = "https://reports.example.test/csp?scope=*";
    expect(securityHeaders({ reportUri })[0].value).toContain(`report-uri ${reportUri}`);
  });

  it("allows only the PostHog ingestion origin and only in connect-src when configured", () => {
    const headers = securityHeaders({ postHogKey: "phc_test", postHogHost: "https://eu.posthog.com/" });
    const baseline = securityHeaders();
    expect(headers[0].value).toBe(baseline[0].value.replace("connect-src 'self'", "connect-src 'self' https://eu.i.posthog.com"));
    expect(headers.slice(1)).toEqual(baseline.slice(1));
  });

  it.each([
    { postHogHost: "https://analytics.example/" },
    { postHogKey: "phc_test" },
    { postHogKey: "phc_test", postHogHost: "https://analytics.example;script-src" },
    { postHogKey: "phc_test", postHogHost: "http://analytics.example" },
    { postHogKey: "phc_test", postHogHost: "https://*.example.test" },
    { postHogKey: "phc_test", postHogHost: "https://%2A.example.test:8443" },
  ])("keeps the policy for an incomplete or invalid PostHog configuration %o", (env) => {
    expect(securityHeaders(env)).toEqual(securityHeaders());
  });

  it("reads the PostHog configuration in Next's headers hook", async () => {
    vi.stubEnv("NEXT_PUBLIC_POSTHOG_KEY", "phc_test");
    vi.stubEnv("NEXT_PUBLIC_POSTHOG_HOST", "https://analytics.example/");
    const routes = await nextConfig.headers?.();
    expect(routes?.[0].headers[0].value).toContain("connect-src 'self' https://analytics.example;");
  });
});

it("pins the landing revalidation profile", () => {
  expect(nextConfig.cacheLife?.landing).toEqual({ stale: 300, revalidate: 60, expire: 300 });
});
