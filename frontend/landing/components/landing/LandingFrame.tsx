import type { Locale } from "@homi/config";

import type { getLandingBrand } from "../../lib/brand";
import { JsonLd } from "../JsonLd";
import { Dock } from "./Dock";
import { Faq } from "./Faq";
import { FinalBlock, type QrLink } from "./FinalBlock";
import { FloatingQr } from "./FloatingQr";
import { Footer } from "./Footer";
import { Header } from "./Header";
import type { LiveSnapshot } from "./HeroCount";
import { LiveSection } from "./LiveSection";
import { OwnerAgentSwitch } from "./OwnerAgentSwitch";
import { OwnersBlock } from "./OwnersBlock";
import { type RentSnapshot, SavingsBlock } from "./SavingsBlock";
import { Story } from "./story/Story";

export function LandingFrame({ locale, site, live, rent, ownersHref, qr, labels }: {
  locale: Locale;
  site: ReturnType<typeof getLandingBrand>;
  live: LiveSnapshot;
  rent: RentSnapshot;
  ownersHref: string | null;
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
          <LiveSection locale={locale} live={live} name={site.name} botUsername={site.botUsername} />
          <OwnerAgentSwitch locale={locale} />
          {ownersHref && <OwnersBlock href={ownersHref} />}
          <SavingsBlock locale={locale} rent={rent} />
          <Faq botUsername={site.botUsername} />
          <FinalBlock locale={locale} botUsername={site.botUsername} live={live} qr={qr} />
        </main>
      </div>
      <Footer locale={locale} site={site} />
      <FloatingQr qr={qr} label={labels.qrAside} title={labels.qrTitle} closeLabel={labels.qrClose} />
      <Dock botUsername={site.botUsername} label={labels.cta} />
    </>
  );
}
