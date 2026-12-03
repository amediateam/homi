# Developer's answers of 2026-12-03: the landing intake

Conventions: [`../README.md`](../README.md). This is the record of the second question round held on 2026-12-03, for
the intake of the three legacy landing releases after the landing pin `d9bbbc696337`: `1f7feec3b575` (24 Nov 2026),
`45883ce0211e` (28 Nov) and `d82e3a08283c` (1 Dec) ([`../wave-1/baseline.md`](../wave-1/baseline.md), "The landing
pin"). The developer (development track) answered each question; answers are quoted in Russian as the option chosen.
They are **decisions of the developer**, registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md)
§8.1 as DEC-121 … DEC-124.

The landing intake was named in the first round of the day ([`2026-12-03-developer-answers.md`](2026-12-03-developer-answers.md),
"What was not asked"). The developer's words: «после зелёного e2e сливай #150 и задавай вопросы по одному с
вариантами ответа». Before the questions the integrator reported what reading the three releases showed (read only,
legacy SVN r42 … r46):

- `1f7feec3b575`: the landing calls owners — the header switch «Снять · Сдать», the block «Хозяевам» («Сдаёте
  квартиру сами?», the button «Сдать квартиру», the figures ×11 and 40 %), the line «kvadro² — сервис поиска
  жилья…» above the showcase and a fifth footer column, all leading to the backend-rendered owners' page that no
  landing sync downloads (DEC-97); the privacy page gains «Реклама в Instagram и Facebook» (`kvadro.app/go/…` into
  the bot, the click's `fbclid`, IP address and browser type kept 7 days, Meta's Conversions API at the first bot
  start through such a link and at the first radar); a 512 px logo for the structured data;
- `45883ce0211e` and `d82e3a08283c`: legacy's company profiles (Crunchbase, LinkedIn, F6S, Wikidata, YouTube) in
  the structured data's `Organization.sameAs`.

## Answers

| # | Question | Answer | Recorded as | Note |
| - | -------- | ------ | ----------- | ---- |
| 1 | The legacy landing calls owners (the header switch, the block «Хозяевам», the footer column), all leading to the page «Сдать квартиру», which HOMI does not have (DEC-97), while the owner cabinet is off (DEC-81). How does HOMI take this call into WP-61? | «Реализуем» (typed by the developer) | clarified as 1a | The options were: hidden until the page exists and the cabinet is on (recommended); at once with the bot link; not now |
| 1a | The clarification: neither HOMI nor legacy has the page (no landing sync downloads it, DEC-97). What exactly does WP-61 build? | «Призыв + своя страница (Рекомендуется)» | DEC-121 | WP-61 builds the header switch, the block, the footer column and HOMI's own page «Сдать квартиру» in ru, uz and en at legacy's addresses; the page's links open the owner cabinet of the Mini App; all of it shows only while the cabinet is on (DEC-81), otherwise the landing has none of it. The other options were the same shown always (the page inviting to the owners' waitlist while the cabinet is off), and the call alone with the bot link. The question's premise was wrong in part, see 1b |
| 1b | The review of the intake found that question 1a said legacy has no page, while legacy's recovery notes say its backend renders it (`$KVADRO_ROOT/demo/landing/docs/RECOVERY.md:84-87`), so it probably exists at `kvadro.app/sdat-kvartiru/`; HOMI has no copy (no sync downloads it, the documents hold none, legacy's checklist still lists it as not done). Does DEC-121 stand? | «Сначала копия legacy» | DEC-121, amended | Not the recommended option («Да, своя страница»). The call and the page stay behind the cabinet switch; the page's content comes first from a copy of legacy's production page that the developer brings (or lets the team open read-only) before WP-61 starts, and WP-61 describes the page from it; HOMI writes its own page only when no copy is there by then |
| 2 | The legacy privacy page describes Meta ads: the ad link goes through `kvadro.app/go/…` into the bot, the click's `fbclid`, IP address and browser type are kept 7 days, and the server reports the first bot start through such a link and the first radar to Meta's Conversions API. HOMI has none of it and plans none. What does HOMI do? | «Новый пакет сейчас» | DEC-122 | Not the recommended option («Не в Волне 1»: no `/go/`, no `fbclid`, no Conversions API, recorded as a deviation). The third option was an open question for the product owner and the lawyer |
| 3 | Where does the new Meta ads package (WP-63) go in the queue? It needs the bot's `/start` (WP-52) and the landing's privacy page (WP-61). | «После WP-52 и WP-61 (Рекомендуется)» | DEC-123 | Off by a switch until Meta's keys and the lawyer's approval are there, as the owner cabinet (DEC-81); the privacy section shows only while it is on. The other options were right after WP-52, and after the launch (WP-71) |
| 4 | The block «Хозяевам» shows two figures from kvadro's data, hard-coded in the markup: «×11 — во столько раз чаще в приложении звонят по квартирам хозяев, чем риелторов» and «40 % радаров аренды настроены без риелторов». HOMI has no such data yet. What does HOMI's block show? | «Цифры legacy как есть» | DEC-124 | Not the recommended option («Без цифр»). The option named the risk: the figures are another product's data, not verified for HOMI. The third option was HOMI's own figures computed by its server and shown only above a volume |

## What was not asked

- `Organization.sameAs` of the structured data: legacy's profiles are kvadro's, and HOMI never names the legacy brand
  (`25` §2, rule 5). WP-61 reads HOMI's own profiles from a configuration list, empty until the product owner names
  them; with the list empty there is no `sameAs`.
- The 512 px logo of `Organization.logo` is HOMI's own; the line above the showcase keeps legacy's sentence with
  HOMI's name and bot from the brand layer.
- The backend data notes of the three releases (`floor: null`, `floors_total: null` in the pins) were already taken
  by the landing intake of 2026-11-20 (WP-60).
