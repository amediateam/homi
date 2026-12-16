import { brand, type Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import type { Metadata } from "next";

import { homePaths } from "../../i18n/routing";
import { getLandingBrand, landingAssets } from "../brand";

type LandingBrand = ReturnType<typeof getLandingBrand>;

export const darkSceneColor = "#0e0e10";

const ogLocale = { ru: "ru_RU", uz: "uz_UZ", en: "en_US" } satisfies Record<Locale, string>;

export function isProductionSite(siteUrl: string): boolean {
  return process.env.NEXT_PUBLIC_APP_ENV === "production" && siteUrl === brand.siteUrl;
}

export function landingMetadata(site: LandingBrand): Metadata {
  return {
    metadataBase: new URL("/", site.siteUrl),
    icons: {
      icon: [{ url: landingAssets.favicon }, ...Object.values(landingAssets.icons)],
      apple: landingAssets.appleIcon,
    },
    manifest: "/manifest.webmanifest",
  };
}

export function homeMetadata(locale: Locale, site: LandingBrand): Metadata {
  const { title, desc: description } = getLandingMessages(locale).meta;
  const canonical = homePaths[locale];
  const images = [landingAssets.og[locale]];

  return {
    title,
    description,
    alternates: { canonical, languages: { ...homePaths, "x-default": homePaths.ru } },
    openGraph: {
      type: "website",
      siteName: site.name,
      title,
      description,
      url: canonical,
      locale: ogLocale[locale],
      images,
    },
    twitter: { card: "summary_large_image", title, description, images },
    robots: { index: isProductionSite(site.siteUrl), follow: true },
  };
}
