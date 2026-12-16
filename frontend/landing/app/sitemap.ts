import type { MetadataRoute } from "next";

import { homePaths } from "@/i18n/routing";
import { getLandingBrand } from "@/lib/brand";
import { isProductionSite } from "@/lib/seo/metadata";

export default function sitemap(): MetadataRoute.Sitemap {
  const { siteUrl } = getLandingBrand();
  if (!isProductionSite(siteUrl)) return [];
  return Object.values(homePaths).map((path) => ({ url: new URL(path, siteUrl).href }));
}
