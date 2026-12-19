import { ChevronLeft, ChevronRight } from "@homi/ui";
import Image from "next/image";
import { useTranslations } from "next-intl";
import { useEffect, useRef, useState } from "react";

import type { LandingDeal } from "../../../lib/landing-data";
import type { ShowcaseCard, ShowcaseRows } from "../../../lib/landing/showcase";
import { listingUrl, showcaseUrl } from "../../../lib/links/telegram";
import { BotLink } from "../../BotLink";
import { DemoMarker } from "../../DemoMarker";

function Card({ bot, card }: { bot: string; card: ShowcaseCard }) {
  const href = listingUrl(bot, card.number);
  const label = [card.price + card.period, card.facts, card.place].filter(Boolean).join(", ");
  const body = (
    <>
      <span className="showcase-photo">
        <Image src={card.photo} alt="" unoptimized loading="lazy" width={420} height={315}
          onError={(event) => { event.currentTarget.hidden = true; }} />
        {card.tag && <span>{card.tag}</span>}
      </span>
      <strong>{card.price}{card.period && <small> {card.period}</small>}</strong>
      <span>{card.facts}</span>
      <small>{[card.place, card.age].filter(Boolean).join(" · ")}</small>
    </>
  );
  return href
    ? <a href={href} aria-label={label}>{body}</a>
    : <BotLink botUsername={bot} tagFromLocation aria-label={label}>{body}</BotLink>;
}

export function ShowcaseCards({ bot, deal, rows }: { bot: string; deal: LandingDeal; rows: ShowcaseRows }) {
  const t = useTranslations("vit");
  const row = useRef<HTMLUListElement>(null);
  const [start, setStart] = useState(true);
  const [end, setEnd] = useState(true);

  useEffect(() => {
    const list = row.current!;
    function measure() {
      // scrollLeft can be fractional even though the two widths are rounded to pixels.
      setStart(list.scrollLeft <= 1);
      setEnd(list.scrollWidth - list.clientWidth - list.scrollLeft <= 1);
    }
    measure();
    const observer = typeof ResizeObserver !== "undefined" ? new ResizeObserver(measure) : null;
    observer?.observe(list);
    list.addEventListener("scroll", measure);
    window.addEventListener("resize", measure);
    return () => {
      observer?.disconnect();
      list.removeEventListener("scroll", measure);
      window.removeEventListener("resize", measure);
    };
  }, [rows]);

  function scroll(direction: number) {
    const list = row.current!;
    list.scrollBy({ left: direction * list.clientWidth });
  }

  return (
    <div className="showcase-cards">
      <div className="showcase-row-head">
        <div>
          <h3><a href={showcaseUrl(bot, { deal })}>{t(`row.${deal}`)} <ChevronRight aria-hidden /></a></h3>
          <DemoMarker source={rows.source} />
        </div>
        <button type="button" disabled={start} aria-label={t("prev")} onClick={() => scroll(-1)}>
          <ChevronLeft aria-hidden />
        </button>
        <button type="button" disabled={end} aria-label={t("next")} onClick={() => scroll(1)}>
          <ChevronRight aria-hidden />
        </button>
      </div>
      <ul ref={row} className="showcase-row">
        {rows.cards.map((card) => <li key={card.number}><Card bot={bot} card={card} /></li>)}
      </ul>
    </div>
  );
}
