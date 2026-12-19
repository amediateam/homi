import { brand } from "@homi/config";

// Match the backend's public support username rule (SEC-REQ-019).
const TELEGRAM_USERNAME = /^[A-Za-z][A-Za-z0-9_]{4,31}$/;

function requireUsername(value: string | undefined, key: string): string {
  if (!value || !TELEGRAM_USERNAME.test(value)) {
    throw new Error(`${key} must be a Telegram username without @`);
  }
  return value;
}

function requireSiteOrigin(value: string): string {
  const url = /^https?:\/\/[^/\\?#@\s]+\/?$/i.test(value) && value === value.trim()
    ? URL.parse(value)
    : null;
  if (!url) throw new Error("NEXT_PUBLIC_SITE_URL must be an HTTP or HTTPS origin");
  return url.origin;
}

/** Resolve the public brand at the server entry point, including when pages are built. */
export function getLandingBrand() {
  const support = process.env.NEXT_PUBLIC_SUPPORT_USERNAME;
  return {
    ...brand,
    siteUrl: requireSiteOrigin(process.env.NEXT_PUBLIC_SITE_URL ?? brand.siteUrl),
    llmVendor: process.env.NEXT_PUBLIC_LLM_VENDOR?.trim() || null,
    transcriptionVendor: process.env.NEXT_PUBLIC_TRANSCRIPTION_VENDOR?.trim() || null,
    botUsername: requireUsername(
      process.env.NEXT_PUBLIC_TELEGRAM_BOT_USERNAME,
      "NEXT_PUBLIC_TELEGRAM_BOT_USERNAME",
    ),
    supportUsername: support ? requireUsername(support, "NEXT_PUBLIC_SUPPORT_USERNAME") : null,
  };
}

export const landingAssets = {
  logo: "/logo.svg",
  organizationLogo: "/logo-512.png",
  favicon: "/favicon.ico",
  icons: {
    favicon32: { url: "/favicon-32.png", sizes: "32x32" },
    favicon48: { url: "/favicon-48.png", sizes: "48x48" },
    favicon96: { url: "/favicon-96.png", sizes: "96x96" },
    app: { url: "/icon-192.png", sizes: "192x192" },
  },
  appleIcon: "/apple-touch-icon.png",
  manifestIcon: "/icon-512.png",
  og: { ru: "/og-ru.jpg", uz: "/og-uz.jpg", en: "/og-en.jpg" },
  qr: {
    forBot: (botUsername: string) => `/img/qr-${botUsername}.svg`,
    placeholder: "/img/qr-placeholder.svg",
  },
  // HOMI's own drawing of OpenStreetMap data, scripts/render-map.mjs (D26).
  map: "/img/map-tashkent.webp",
  // Neutral drawings until HOMI has photos of its own (D27).
  rooms: ["/img/room-1.svg", "/img/room-2.svg", "/img/room-3.svg", "/img/room-4.svg"],
} as const;

const publicAssets = new Set<string>([
  landingAssets.logo,
  landingAssets.organizationLogo,
  landingAssets.favicon,
  ...Object.values(landingAssets.icons).map(({ url }) => url),
  landingAssets.appleIcon,
  landingAssets.manifestIcon,
  ...Object.values(landingAssets.og),
  landingAssets.qr.placeholder,
  landingAssets.map,
  ...landingAssets.rooms,
]);

export function isLandingAsset(pathname: string): boolean {
  const botUsername = process.env.NEXT_PUBLIC_TELEGRAM_BOT_USERNAME;
  return publicAssets.has(pathname) || Boolean(botUsername && pathname === landingAssets.qr.forBot(botUsername));
}

export const mapAttributionUrl = "https://www.openstreetmap.org/copyright";
