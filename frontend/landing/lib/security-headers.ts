import { postHogOrigin } from "./analytics/posthog-config";

/** The origin the page may show photos from; `undefined` when none is configured. */
export function mediaOrigin(value?: string): string | undefined {
  if (!value) return;
  const url = new URL(value);
  if (url.protocol !== "https:" || url.hostname.includes("*") || /[\s;,]/u.test(url.origin)) {
    throw new Error("NEXT_PUBLIC_CDN_URL must have a valid HTTPS origin");
  }
  return url.origin;
}

function reportEndpoint(value?: string): string | undefined {
  if (!value) return;
  // A report URI is one CSP token. Reject characters that could start another directive or policy.
  const url = URL.parse(value, "https://localhost");
  if (!url || url.hostname.includes("*") || /[\s;,]/u.test(value) || !/^(?:https?:\/\/|\/(?![\/\\]))/u.test(value)) {
    throw new Error("CSP_REPORT_URI must be a single HTTP(S) or root-relative URI");
  }
  return value;
}

export function securityHeaders(env: {
  development?: boolean;
  mediaUrl?: string;
  postHogKey?: string;
  postHogHost?: string;
  reportUri?: string;
} = {}) {
  const media = mediaOrigin(env.mediaUrl);
  const analytics = postHogOrigin(env.postHogKey, env.postHogHost);
  const report = reportEndpoint(env.reportUri);
  const policy = [
    "default-src 'self'",
    "script-src 'self' 'unsafe-inline'" + (env.development ? " 'unsafe-eval'" : ""),
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:" + (media ? ` ${media}` : ""),
    "font-src 'self' data:",
    "connect-src 'self'" + (analytics ? ` ${analytics}` : ""),
    "worker-src 'self' blob:",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self' https://t.me",
    "frame-ancestors 'none'",
    ...(report ? [`report-uri ${report}`] : []),
  ].join("; ");

  return [
    { key: "Content-Security-Policy", value: policy },
    { key: "Referrer-Policy", value: "no-referrer" },
    { key: "X-Content-Type-Options", value: "nosniff" },
  ];
}
