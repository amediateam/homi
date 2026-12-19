import type { MetadataRoute } from "next";
import { cacheLife } from "next/cache";

import { getLandingBrand } from "@/lib/brand";
import { getOwnerLocales } from "@/lib/cached-landing-data";
import { sitePaths } from "@/lib/links/site";
import { isProductionSite } from "@/lib/seo/metadata";

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  "use cache";
  cacheLife("landing");

  const { siteUrl } = getLandingBrand();
  if (!isProductionSite(siteUrl)) return [];

  const ownerLocales = await getOwnerLocales();
  return [
    ...Object.values(sitePaths.home),
    ...Object.values(sitePaths.privacy),
    ...ownerLocales.map((locale) => sitePaths.owners[locale]),
  ].map((path) => ({ url: new URL(path, siteUrl).href }));
}
