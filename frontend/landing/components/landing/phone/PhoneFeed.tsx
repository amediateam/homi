import type { Locale } from "@homi/config";
import Image from "next/image";
import { useTranslations } from "next-intl";

import { landingAssets } from "../../../lib/brand";
import { type ExampleCard, exampleCards } from "../../../lib/landing/examples";
import { formatMoney } from "../../../lib/landing/format";
import { cardTag, flatFacts, marketMark, type Words } from "../../../lib/landing/market";

export function PhoneCard({ card, locale, words, first = false }: {
  card: ExampleCard;
  locale: Locale;
  words: Words;
  first?: boolean;
}) {
  const district = useTranslations("district");
  const mark = marketMark(card.tone, card.delta_pct, words);
  const tag = cardTag(card, words);

  return (
    <div className="phone-card">
      <span className="phone-photo" data-first-photo={first ? "" : undefined}>
        <Image src={landingAssets.rooms[card.photo]} width={600} height={400} alt="" unoptimized />
        {tag && <span className="phone-tag">{tag}</span>}
      </span>
      <span className="phone-price">
        {formatMoney(card.price, locale)}<small>{words("perMonth")}</small>
        {mark && <span className="phone-mark" data-kind={mark.kind}>{mark.text}</span>}
      </span>
      <span>{flatFacts(card, locale, words)}</span>
      <span className="phone-hint">{district(card.district)} · {words("ageMinute", { n: card.minutes })}</span>
    </div>
  );
}

export function PhoneFeed({ locale, words }: { locale: Locale; words: Words }) {
  return (
    <div className="phone-feed">
      <div className="phone-feed-list">
        <div className="phone-chips">
          <span>{words("newest")}</span>
          <span>{words("filters")}</span>
          <span>{words("rooms")}</span>
        </div>
        {exampleCards.map((card, index) => (
          <PhoneCard key={card.photo} card={card} locale={locale} words={words} first={index === 0} />
        ))}
      </div>
    </div>
  );
}
