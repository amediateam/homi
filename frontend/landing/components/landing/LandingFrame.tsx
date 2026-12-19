import type { Locale } from "@homi/config";

import type { getLandingBrand } from "../../lib/brand";
import type { ShowcaseRows } from "../../lib/landing/showcase";
import { sitePaths } from "../../lib/links/site";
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
import { Showcase } from "./showcase/Showcase";
import { Story } from "./story/Story";

export function LandingFrame({ locale, site, live, rentPins, showcase, qr, labels, ownerEnabled }: {
  locale: Locale;
  ownerEnabled: boolean;
  site: ReturnType<typeof getLandingBrand>;
  live: LiveSnapshot;
  rentPins: RentSnapshot;
  showcase: ShowcaseRows | null;
  qr: QrLink;
  labels: { qrAside: string; qrTitle: string; qrClose: string; cta: string };
}) {
  return (
    <>
      <JsonLd site={site} />
      <div className="landing-opening">
        <Header locale={locale} name={site.name} page="home" ownerEnabled={ownerEnabled} />
        <main id="main">
          <Story locale={locale} botUsername={site.botUsername} live={live} />
          <Showcase locale={locale} site={site} live={live} rent={showcase} />
          <LiveSection locale={locale} live={live} name={site.name} botUsername={site.botUsername} />
          <OwnerAgentSwitch locale={locale} />
          {ownerEnabled && <OwnersBlock href={sitePaths.owners[locale]} />}
          <SavingsBlock locale={locale} rent={rentPins} />
          <Faq botUsername={site.botUsername} />
          <FinalBlock locale={locale} botUsername={site.botUsername} live={live} qr={qr} />
        </main>
      </div>
      <Footer locale={locale} site={site} page="home" ownerEnabled={ownerEnabled} />
      <FloatingQr qr={qr} label={labels.qrAside} title={labels.qrTitle} closeLabel={labels.qrClose} />
      <Dock botUsername={site.botUsername} label={labels.cta} />
    </>
  );
}
