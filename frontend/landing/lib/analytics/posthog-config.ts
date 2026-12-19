/** The shared browser and CSP endpoint. A partial configuration leaves analytics off. */
export function postHogOrigin(key?: string, host?: string): string | undefined {
  if (!key?.trim() || !host?.trim()) return;

  try {
    const url = new URL(host);
    if (url.protocol !== "https:" || url.username || url.password || /[\s;,*]/u.test(url.origin)) return;

    // The SDK routes PostHog Cloud aliases to their regional ingestion origins.
    const cloud = /^(app|us|eu|us-assets|eu-assets)(?:\.i)?\.posthog\.com$/u.exec(url.hostname);
    if (cloud) return `https://${cloud[1].startsWith("eu") ? "eu" : "us"}.i.posthog.com`;

    return url.origin;
  } catch {
    return;
  }
}
