import { brand, locales, type Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import type { Metadata } from "next";
import { createTranslator } from "next-intl";

import { getLandingBrand, landingAssets } from "../brand";
import { sitePaths, type SitePage } from "../links/site";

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

export function pageMetadata(page: SitePage, locale: Locale, site: LandingBrand, availableLocales: readonly Locale[] = locales): Metadata {
  const messages = getLandingMessages(locale);
  const meta = page === "home" ? messages.meta : messages[page].meta;
  const t = createTranslator({ locale, messages: meta });
  const title = t("title", { brand: site.name });
  const description = t("desc", { brand: site.name });
  const paths = sitePaths[page];
  const canonical = paths[locale];
  const languages = Object.fromEntries(availableLocales.map((choice) => [choice, paths[choice]]));
  if (availableLocales.includes("ru")) languages["x-default"] = paths.ru;
  const images = [landingAssets.og[locale]];

  return {
    title,
    description,
    alternates: { canonical, languages },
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
