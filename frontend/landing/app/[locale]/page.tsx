import { isLocale, type Locale } from "@homi/config";
import { cacheLife } from "next/cache";
import { notFound } from "next/navigation";
import { getTranslations } from "next-intl/server";

import { LandingFrame } from "@/components/landing/LandingFrame";
import { getLandingBrand } from "@/lib/brand";
import { getLive, getOwnerEnabled, getPins, getShowcase } from "@/lib/cached-landing-data";
import { qrAsset } from "@/lib/landing/qrAsset";
import { qrUrl } from "@/lib/links/telegram";
import { homeMetadata } from "@/lib/seo/metadata";

const ownerPaths = {
  ru: "/sdat-kvartiru/",
  uz: "/uz/kvartira-ijaraga-berish/",
  en: "/en/list-your-apartment/",
};

export async function generateMetadata({ params }: PageProps<"/[locale]">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return homeMetadata(locale, getLandingBrand());
}

async function LandingHome({ locale }: { locale: Locale }) {
  "use cache";
  cacheLife("landing");

  const site = getLandingBrand();
  const qr = { src: qrAsset(site.botUsername), href: qrUrl(site.botUsername) };
  // Rent ages belong to this render. Next revalidates after 60 s and expires the page after 300 s.
  const [live, rentPins, showcase, ownerEnabled, t] = await Promise.all([
    getLive(locale), getPins(locale, "rent", "page"), getShowcase(locale, "rent", "page"), getOwnerEnabled(locale),
    getTranslations({ locale }),
  ]);
  const labels = { qrAside: t("qr.aside"), qrTitle: t("qr.title"), qrClose: t("qr.close"), cta: t("cta") };
  return <LandingFrame locale={locale} site={site} live={live} rentPins={rentPins} showcase={showcase} qr={qr}
    labels={labels} ownersHref={ownerEnabled ? ownerPaths[locale] : null} />;
}

export default async function Page({ params }: PageProps<"/[locale]">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return <LandingHome locale={locale} />;
}
