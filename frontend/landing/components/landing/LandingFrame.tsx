import type { Locale } from "@homi/config";

import type { getLandingBrand } from "../../lib/brand";
import type { ShowcaseRows } from "../../lib/landing/showcase";
import { JsonLd } from "../JsonLd";
import { Dock } from "./Dock";
import { FinalBlock, type QrLink } from "./FinalBlock";
import { FloatingQr } from "./FloatingQr";
import { Footer } from "./Footer";
import { Header } from "./Header";
import type { LiveSnapshot } from "./HeroCount";
import { Showcase } from "./showcase/Showcase";
import { Story } from "./story/Story";

export function LandingFrame({ locale, site, live, rent, qr, labels }: {
  locale: Locale;
  site: ReturnType<typeof getLandingBrand>;
  live: LiveSnapshot;
  rent: ShowcaseRows | null;
  qr: QrLink;
  labels: { qrAside: string; qrTitle: string; qrClose: string; cta: string };
}) {
  return (
    <>
      <JsonLd site={site} />
      <div className="landing-opening">
        <Header locale={locale} name={site.name} />
        <main id="main">
          <Story locale={locale} botUsername={site.botUsername} live={live} />
          <Showcase locale={locale} site={site} live={live} rent={rent} />
          <FinalBlock locale={locale} botUsername={site.botUsername} live={live} qr={qr} />
        </main>
      </div>
      <Footer locale={locale} site={site} />
      <FloatingQr qr={qr} label={labels.qrAside} title={labels.qrTitle} closeLabel={labels.qrClose} />
      <Dock botUsername={site.botUsername} label={labels.cta} />
    </>
  );
}
