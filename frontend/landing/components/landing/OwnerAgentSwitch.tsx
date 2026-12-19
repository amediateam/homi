import type { Locale } from "@homi/config";
import Image from "next/image";
import { createTranslator, useTranslations } from "next-intl";

import { landingAssets } from "../../lib/brand";
import { formatMoney } from "../../lib/landing/format";
import { flatFacts } from "../../lib/landing/market";
import { phoneMessages } from "../../lib/landing/phoneMessages";
import { RichText } from "../RichText";
import { OwnerAgentToggle } from "./OwnerAgentToggle";

// Static examples from LND-013, illustrated with the same room drawings as the first scene (D27).
const examples = {
  owner: [
    ["chilonzor", 650, 2, 60, 1, 7, 0, "ownerSays"],
    ["mirzo_ulugbek", 550, 2, 52, 3, 5, 1, "ownerTag"],
    ["yunusobod", 850, 3, 82, 4, 9, 2, "ownerSays"],
  ],
  agent: [
    ["chilonzor", 550, 2, 55, 1, 4, 3, "agentPhone"],
    ["yakkasaroy", 750, 3, 75, 5, 9, 2, "agentFee"],
    ["shayxontohur", 700, 2, 64, 2, 7, 1, "agentSeen"],
  ],
} as const;

export function OwnerAgentSwitch({ locale }: { locale: Locale }) {
  const t = useTranslations();
  const { phone } = phoneMessages(locale);
  const messages: Record<string, string> = {
    flat: phone.roomsShort, area: phone.area, floor: phone.floor, floorOf: phone.floorOf,
  };
  const facts = createTranslator({ locale, messages });

  function cards(side: keyof typeof examples) {
    return (
      <>
        <p className="section-lead">{t(`or2.lead.${side}`)}</p>
        <ul className="comparison-cards">
          {examples[side].map(([code, price, rooms, area, floor, floors_total, image, evidence]) => (
            <li key={code}>
              <Image src={landingAssets.rooms[image]} width={600} height={400} alt="" unoptimized />
              <span className="comparison-badge">{t(`or2.${side}`)}</span>
              <p className="comparison-price">{formatMoney(price, locale)} · {t(`dist.${code}`)}</p>
              <p>{flatFacts({ rooms, area, floor, floors_total }, locale, facts)}</p>
              <p className="comparison-evidence"><RichText message={`ev.${evidence}`} /></p>
            </li>
          ))}
        </ul>
      </>
    );
  }

  return (
    <section className="landing-section comparison" aria-labelledby="comparison-title">
      <div className="landing-width">
        <h2 id="comparison-title" className="sr-only">{t("or2.title")}</h2>
        <OwnerAgentToggle owner={t("or2.owner")} agent={t("or2.agent")}
          showAgentsLabel={t("or2.showAgents")} showOwnersLabel={t("or2.showOwners")}
          owners={cards("owner")} agents={cards("agent")} />
      </div>
    </section>
  );
}
