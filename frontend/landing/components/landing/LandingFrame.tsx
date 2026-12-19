import type { Locale } from "@homi/config";
import { useTranslations } from "next-intl";

import type { getLandingBrand } from "../../lib/brand";
import { sitePaths } from "../../lib/links/site";
import { JsonLd } from "../JsonLd";
import { Dock } from "./Dock";
import { FinalBlock, type QrLink } from "./FinalBlock";
import { FloatingQr } from "./FloatingQr";
import { Footer } from "./Footer";
import { Header } from "./Header";
import type { LiveSnapshot } from "./HeroCount";
import { Story } from "./story/Story";

export function LandingFrame({ locale, site, live, qr, labels, ownerEnabled }: {
  locale: Locale;
  ownerEnabled: boolean;
  site: ReturnType<typeof getLandingBrand>;
  live: LiveSnapshot;
  qr: QrLink;
  labels: { qrAside: string; qrTitle: string; qrClose: string; cta: string };
}) {
  const t = useTranslations("own");
  return (
    <>
      <JsonLd site={site} />
      <div className="landing-opening">
        <Header locale={locale} name={site.name} page="home" ownerEnabled={ownerEnabled} />
        <main id="main">
          <Story locale={locale} botUsername={site.botUsername} live={live} />
          {/* LND-071. The sections stream wraps this link in OwnersBlock. */}
          {ownerEnabled && <a className="landing-cta" href={sitePaths.owners[locale]}>{t("cta")}</a>}
          <FinalBlock locale={locale} botUsername={site.botUsername} live={live} qr={qr} />
        </main>
      </div>
      <Footer locale={locale} site={site} page="home" ownerEnabled={ownerEnabled} />
      <FloatingQr qr={qr} label={labels.qrAside} title={labels.qrTitle} closeLabel={labels.qrClose} />
      <Dock botUsername={site.botUsername} label={labels.cta} />
    </>
  );
}
