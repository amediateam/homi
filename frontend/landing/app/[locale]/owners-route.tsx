import type { Locale } from "@homi/config";
import { notFound } from "next/navigation";

import { OwnersPage } from "@/components/landing/OwnersPage";
import { getLandingBrand } from "@/lib/brand";
import { getOwnerLocales } from "@/lib/cached-landing-data";
import { pageMetadata } from "@/lib/seo/metadata";

// Each static slug below [locale] also matches the other two prefixes. Reject those
// and a disabled cabinet before sending either the page or its canonical address.
export function ownersRoute(locale: Locale) {
  async function requirePage(params: Promise<{ locale: string }>) {
    if ((await params).locale !== locale) notFound();
    const availableLocales = await getOwnerLocales();
    if (!availableLocales.includes(locale)) notFound();
    return availableLocales;
  }

  return {
    async generateMetadata({ params }: PageProps<"/[locale]">) {
      const availableLocales = await requirePage(params);
      return pageMetadata("owners", locale, getLandingBrand(), availableLocales);
    },
    async Page({ params }: PageProps<"/[locale]">) {
      const availableLocales = await requirePage(params);
      return <OwnersPage locale={locale} site={getLandingBrand()} availableLocales={availableLocales} />;
    },
  };
}
