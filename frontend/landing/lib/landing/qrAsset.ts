import "server-only";

import { existsSync } from "node:fs";
import { join } from "node:path";

import { landingAssets } from "../brand";

export function qrAsset(botUsername: string): string {
  const path = landingAssets.qr.forBot(botUsername);
  if (existsSync(join(process.cwd(), "public", path.slice(1)))) return path;

  const env = process.env.NEXT_PUBLIC_APP_ENV;
  if (env === "staging" || env === "production") {
    throw new Error(`Missing landing QR at public${path}`);
  }
  return landingAssets.qr.placeholder;
}
