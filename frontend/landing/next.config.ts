import type { NextConfig } from "next";
import createNextIntlPlugin from "next-intl/plugin";

import { securityHeaders } from "./lib/security-headers";

const withNextIntl = createNextIntlPlugin("./i18n/request.ts");

const nextConfig: NextConfig = {
  experimental: {
    // Off by the developer's decision (KI-23): when on, `next dev` writes an AGENTS.md block that
    // asks coding agents to report feedback to the Next.js team.
    agentFeedback: false,
  },
  cacheComponents: true,
  partialPrefetching: true,
  cacheLife: { landing: { stale: 300, revalidate: 60, expire: 300 } },
  trailingSlash: true,
  // Let the proxy canonicalize homes while both forms of a missing path can answer 404.
  skipTrailingSlashRedirect: true,
  skipProxyUrlNormalize: true,
  async headers() {
    return [{
      source: "/:path*",
      headers: securityHeaders({
        development: process.env.NODE_ENV === "development",
        mediaUrl: process.env.NEXT_PUBLIC_CDN_URL,
        postHogKey: process.env.NEXT_PUBLIC_POSTHOG_KEY,
        postHogHost: process.env.NEXT_PUBLIC_POSTHOG_HOST,
        reportUri: process.env.CSP_REPORT_URI,
      }),
    }];
  },
  // Served through nginx as https://homi.loc in development (ADR-0008); Next rejects
  // cross-origin dev requests (HMR, RSC payloads) unless the host is listed here.
  allowedDevOrigins: ["homi.loc"],
  images: {
    // CDN hosts per environment — explicit, no wildcard (master prompt §12.5).
    remotePatterns: [
      { protocol: "https", hostname: "cdn.homi.loc" },
      { protocol: "https", hostname: "cdn.staging.homi.uz" },
      { protocol: "https", hostname: "cdn.homi.uz" },
    ],
  },
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default withNextIntl(nextConfig);
