import type { MetadataRoute } from "next";

import { getLandingBrand } from "@/lib/brand";
import { isProductionSite } from "@/lib/seo/metadata";

export default function robots(): MetadataRoute.Robots {
  const { siteUrl } = getLandingBrand();
  return isProductionSite(siteUrl)
    ? { rules: { userAgent: "*", allow: "/" }, sitemap: new URL("/sitemap.xml", siteUrl).href }
    : { rules: { userAgent: "*", disallow: "/" } };
}
