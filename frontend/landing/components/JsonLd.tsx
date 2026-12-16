import type { BrandProfile } from "@homi/config";

import { landingAssets } from "../lib/brand";

type JsonLdSite = { name: string; siteUrl: string; profiles: readonly BrandProfile[] };

export function organizationGraph(site: JsonLdSite) {
  const url = new URL("/", site.siteUrl).href;
  const organizationId = url + "#organization";

  return {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "Organization",
        "@id": organizationId,
        name: site.name,
        url,
        logo: new URL(landingAssets.organizationLogo, url).href,
        ...(site.profiles.length ? { sameAs: site.profiles.map((profile) => profile.url) } : {}),
      },
      {
        "@type": "WebSite",
        "@id": url + "#website",
        name: site.name,
        url,
        publisher: { "@id": organizationId },
      },
    ],
  };
}

export function serializeJsonLd(graph: ReturnType<typeof organizationGraph>): string {
  return JSON.stringify(graph).replace(/</g, "\\u003c");
}

export function JsonLd({ site }: { site: JsonLdSite }) {
  return <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: serializeJsonLd(organizationGraph(site)) }} />;
}
