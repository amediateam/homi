import type { Locale } from "@homi/config";
import { getLandingMessages, getMessages } from "@homi/i18n";

/** The words of the phone replica (D28): the Mini App's own where it has them. Only these reach the browser. */
export function phoneMessages(locale: Locale) {
  const app = getMessages(locale);
  const { phone, dist, demo, rooms } = getLandingMessages(locale);
  return {
    demo,
    phone: {
      title: phone.title,
      flat: phone.flat,
      roomsShort: rooms.short,
      perMonth: phone.perMonth,
      marketSame: phone.marketSame,
      marketDelta: phone.marketDelta,
      tabSearch: app.tab.search,
      tabFavorites: app.tab.favorites,
      tabRadar: app.tab.subs,
      tabSettings: app.tab.settings,
      list: app.app.view.list,
      map: app.app.view.map,
      rent: app.deal.rent_long,
      sale: app.deal.sale,
      newest: app.sort.new,
      filters: app.sheet.title,
      reset: app.sheet.reset,
      rooms: app.sheet.rooms,
      roomsAny: app.sheet.roomsAny,
      price: app.sheet.priceMonth,
      from: app.sheet.from,
      to: app.sheet.to,
      districts: app.sheet.districts,
      who: app.sheet.who,
      anyAuthor: app.owner.any,
      noAgents: app.owner.no_agents,
      ownersOnly: app.owner.owners,
      show: app.sheet.show,
      showN: app.sheet.showN,
      flowDay: app.sheet.flowDay,
      flowWeek: app.sheet.flowWeek,
      belowMarket: app.card.belowMarket,
      owner: app.card.owner,
      ageNow: app.card.ageNow,
      ageMinute: app.card.ageMin,
      ageHour: app.card.ageHours,
      ageDay: app.card.ageDays,
      area: app.fmt.area,
      floor: app.fmt.floor,
      floorOf: app.fmt.floorOf,
    },
    district: dist,
  };
}

export type PhoneMessages = ReturnType<typeof phoneMessages>;
