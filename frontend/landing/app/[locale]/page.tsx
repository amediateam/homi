import { isLocale, type Locale } from "@homi/config";
import { cacheLife } from "next/cache";
import { notFound } from "next/navigation";
import { getTranslations } from "next-intl/server";

import { JsonLd } from "@/components/JsonLd";
import { Dock } from "@/components/landing/Dock";
import { FinalBlock } from "@/components/landing/FinalBlock";
import { FloatingQr } from "@/components/landing/FloatingQr";
import { Footer } from "@/components/landing/Footer";
import { Header } from "@/components/landing/Header";
import { Hero } from "@/components/landing/Hero";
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

  return (
    <>
      <JsonLd site={site} />
      <div className="landing-opening">
        <Header locale={locale} name={site.name} />
        <main id="main">
          <Hero locale={locale} botUsername={site.botUsername} live={live} />
          <FinalBlock locale={locale} botUsername={site.botUsername} live={live} qr={qr} />
        </main>
      </div>
      <Footer locale={locale} site={site} />
      <FloatingQr qr={qr} label={t("qr.aside")} title={t("qr.title")} closeLabel={t("qr.close")} />
      <Dock botUsername={site.botUsername} label={t("cta")} />
    </>
  );
}

export default async function Page({ params }: PageProps<"/[locale]">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  return <LandingHome locale={locale} />;
}
