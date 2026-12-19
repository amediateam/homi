import { isLocale, locales } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import type { Viewport } from "next";
import { notFound } from "next/navigation";
import { NextIntlClientProvider } from "next-intl";

import { SiteAnalytics } from "@/components/SiteAnalytics";
import { getLandingBrand } from "@/lib/brand";
import { displayBootScript } from "@/lib/motion/display";
import { darkSceneColor, landingMetadata } from "@/lib/seo/metadata";

import "../globals.css";

export const viewport: Viewport = { themeColor: darkSceneColor };

export function generateStaticParams() {
  return locales.map((locale) => ({ locale }));
}

export function generateMetadata() {
  return landingMetadata(getLandingBrand());
}

export default async function LocaleLayout({ children, params }: LayoutProps<"/[locale]">) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();

  const { errors } = getLandingMessages(locale);
  return (
    <html lang={locale} suppressHydrationWarning>
      <body>
        <script id="landing-display-boot" dangerouslySetInnerHTML={{ __html: displayBootScript }} />
        <SiteAnalytics />
        <NextIntlClientProvider locale={locale} messages={{ errors }}>
          {children}
        </NextIntlClientProvider>
      </body>
    </html>
  );
}
