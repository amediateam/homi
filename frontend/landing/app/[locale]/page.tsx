import { isLocale, type Locale } from "@homi/config";
import { cacheLife } from "next/cache";
import { notFound } from "next/navigation";
import { getTranslations } from "next-intl/server";

import { LandingFrame } from "@/components/landing/LandingFrame";
import { getLandingBrand } from "@/lib/brand";
import { getLive } from "@/lib/cached-landing-data";
import { qrAsset } from "@/lib/landing/qrAsset";
import { qrUrl } from "@/lib/links/telegram";
import { homeMetadata } from "@/lib/seo/metadata";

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
  const [live, t] = await Promise.all([getLive(locale), getTranslations({ locale })]);
  const labels = { qrAside: t("qr.aside"), qrTitle: t("qr.title"), qrClose: t("qr.close"), cta: t("cta") };
  return <LandingFrame locale={locale} site={site} live={live} qr={qr} labels={labels} />;
}

export default async function Page({ params }: PageProps<"/[locale]">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return <LandingHome locale={locale} />;
}
