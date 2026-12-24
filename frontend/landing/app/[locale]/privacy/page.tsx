import { isLocale } from "@homi/config";
import { notFound } from "next/navigation";

import { PrivacyPage } from "@/components/landing/PrivacyPage";
import { getLandingBrand } from "@/lib/brand";
import { getReferenceSwitches } from "@/lib/cached-landing-data";
import { pageMetadata } from "@/lib/seo/metadata";

export const viewport = { themeColor: "#ffffff" };

export async function generateMetadata({ params }: PageProps<"/[locale]/privacy">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return pageMetadata("privacy", locale, getLandingBrand());
}

export default async function Page({ params }: PageProps<"/[locale]/privacy">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return <PrivacyPage locale={locale} site={getLandingBrand()} {...await getReferenceSwitches(locale)} />;
}
