import type { Locale } from "@homi/config";
import { getLandingMessages, getMessages } from "@homi/i18n";

/** The words of the phone replica (D28): the Mini App's own where it has them. Only these reach the browser. */
export function phoneMessages(locale: Locale) {
  const app = getMessages(locale);
  const { phone, dist, demo, rooms } = getLandingMessages(locale);
  return {
    demo,
    phone: {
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
      filters: app.sheet.title,
      reset: app.sheet.reset,
      rooms: app.sheet.rooms,
      roomsAny: app.sheet.roomsAny,
      price: app.sheet.price,
      priceMonth: app.sheet.priceMonth,
      priceUpTo: app.sheet.upto,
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
      close: app.common.close,
      favoriteAdd: app.fav.add,
      seen: app.app.saved.history,
      empty: app.feed.favEmpty,
      emptyHint: app.feed.favEmptyHint,
      newRadar: app.sheet.createTitle,
      radarSend: app.radar.send,
      radarPaused: app.subs.paused,
      theme: app.settings.theme._,
      themeValue: app.settings.theme.auto,
      graphics: app.settings.graphics._,
      graphicsValue: app.settings.graphics.auto,
      cards: app.settings.cards._,
      cardsValue: app.settings.cards.rich,
    },
    district: dist,
  };
}

export type PhoneMessages = ReturnType<typeof phoneMessages>;
