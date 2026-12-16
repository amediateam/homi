import { brand } from "@homi/config";

// Match the backend's public support username rule (SEC-REQ-019).
const TELEGRAM_USERNAME = /^[A-Za-z][A-Za-z0-9_]{4,31}$/;

function requireUsername(value: string | undefined, key: string): string {
  if (!value || !TELEGRAM_USERNAME.test(value)) {
    throw new Error(`${key} must be a Telegram username without @`);
  }
  return value;
}

/** Resolve the public brand at the server entry point, including when pages are built. */
export function getLandingBrand() {
  const support = process.env.NEXT_PUBLIC_SUPPORT_USERNAME;
  return {
    ...brand,
    siteUrl: process.env.NEXT_PUBLIC_SITE_URL || brand.siteUrl,
    botUsername: requireUsername(
      process.env.NEXT_PUBLIC_TELEGRAM_BOT_USERNAME,
      "NEXT_PUBLIC_TELEGRAM_BOT_USERNAME",
    ),
    supportUsername: support ? requireUsername(support, "NEXT_PUBLIC_SUPPORT_USERNAME") : null,
  };
}
