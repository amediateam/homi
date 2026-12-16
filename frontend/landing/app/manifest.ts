import { defaultLocale } from "@homi/config";
import type { MetadataRoute } from "next";

import { getLandingBrand, landingAssets } from "@/lib/brand";
import { darkSceneColor } from "@/lib/seo/metadata";

// DEV-042 is off. The manifest describes the Russian home page.
export default function manifest(): MetadataRoute.Manifest {
  const { name } = getLandingBrand();
  const { url: src, sizes } = landingAssets.icons.app;
  return {
    name,
    short_name: name,
    lang: defaultLocale,
    start_url: "/",
    scope: "/",
    display: "standalone",
    background_color: "#ffffff",
    theme_color: darkSceneColor,
    icons: [
      { src, sizes, type: "image/png" },
      { src: landingAssets.manifestIcon, sizes: "512x512", type: "image/png" },
    ],
  };
}
