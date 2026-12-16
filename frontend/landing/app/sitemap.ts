import type { MetadataRoute } from "next";

import { homePaths } from "@/i18n/routing";
import { getLandingBrand } from "@/lib/brand";

export default function sitemap(): MetadataRoute.Sitemap {
  const { siteUrl } = getLandingBrand();
  return Object.values(homePaths).map((path) => ({ url: new URL(path, siteUrl).href }));
}
