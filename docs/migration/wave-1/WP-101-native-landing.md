# WP-101 — the landing on HOMI's own listings

Depends on: WP-100, WP-61. Decisions: DEC-154, DEC-157.

`GET /landing/live` and `/landing/pins` know the drivers `stub` and `legacy`. Without the old product the site has no live
numbers. This package adds `native` over the owner listings and tells the owner about it.

## Decided by the lead

- **N1. One class more.** `App\Services\Sources\Native\NativeLandingSource` implements `LandingSource`, bound as `native` of
  the capability `landing`. No default changes.
- **N2. Which listings.** What a search of Tashkent for long-term rent with the default filters finds: flats, not single
  rooms, because the site speaks of flats. The page, its map and its districts are about Tashkent. A listing without a
  dollar price or a number of rooms is left out, and so is one with a takedown mark (`listing_marks`).
- **N3. `live`.** `now` and `generated_at` are the time the answer was built. `day` is the last 24 hours, `week` the last 7
  days. `latest` holds the 6 newest. `sheet.all` counts all of them, `sheet.demo` those with 2 rooms in Chilonzor and
  Mirobod; `per_day` is the week divided by 7. `showcase.rent` has the districts with at least one listing, the largest
  first; `showcase.sale` is empty.
- **N4. `pins`.** The 300 newest with a shown point inside the map image. `x` and `y` are percentages of the image in Web
  Mercator, with the bounds of `frontend/landing/scripts/render-map.mjs`; a test compares the bounds of both. `is_owner`,
  `in_all` and `in_rooms` are true: there is no sample. `medians` are HOMI's fresh district medians of Tashkent for 1 to 3
  rooms; `bargains_week` counts the listings of the last 7 days at least 20 % below their median and is `null` without any
  median. `deal=sale` answers no pins, no medians and `null`.
- **N5. What never leaves** (DEC-157): the phone, the description, the true point, the owner's name. The landmark goes
  through `PhoneMasker`, and becomes `null` when a number was masked in it or `PiiMasker::forReader()` still finds a
  contact there.
- **N6.** While `owner.public` is off both methods answer empty lists and zeros (since WP-110: the channels' flats alone). The site then shows no number: the
  phone's filter sheet writes neither a zero on its button nor a zero in its radar line.
- **N7. Cache.** The answers are built at most once a minute per language and deal, as arrays. A listing that left the feed
  is gone from a new answer of the server within a minute, and from the site within an hour (`Cache-Control` lets a
  shared cache answer up to 35 minutes, the landing's own cache and a browser add about 10).
- **N8. The owner is told** beside the publish button, and in the owners' paragraph of both privacy texts, in three
  languages. The developer reads the texts before the merge.

## Texts

| Where | ru | uz | en |
|---|---|---|---|
| `own.siteNote` | После публикации квартиру увидят и на открытом сайте HOMI: фото, цену, район и ориентир. Номера телефона там нет. | E’lon chiqqach, kvartira HOMI’ning ochiq saytida ham ko‘rinadi: rasm, narx, tuman va mo‘ljal. Telefon raqami u yerda ko‘rsatilmaydi. | Once published, the flat is also shown on HOMI’s public website: a photo, the price, the district and the landmark. Your phone number is not there. |
| privacy, owners | Объявление, которое показывается в ленте, видно и на открытом сайте: фото, цена, комнаты, площадь, этаж, район, ориентир и сдвинутая точка на карте. Номера телефона и описания там нет. Снятое объявление уходит с сайта в течение часа, но поисковые системы могут хранить копию страницы дольше. | Lentada ko‘rinayotgan e’lon ochiq saytda ham ko‘rinadi: rasm, narx, xonalar, maydon, qavat, tuman, mo‘ljal va xaritadagi surilgan nuqta. Telefon raqami va tavsif u yerda yo‘q. Olib tashlangan e’lon saytdan bir soat ichida yo‘qoladi, lekin qidiruv tizimlari sahifa nusxasini uzoqroq saqlashi mumkin. | A listing shown in the feed is also visible on the public website: a photo, the price, rooms, area, floor, district, landmark and the shifted point on the map. The phone number and the description are not there. A listing taken down leaves the website within an hour, but search engines may keep a copy of the page longer. |

## Limits

Accepted by the developer on 2026-12-26 («фото оставить так»):

- **The other photos of a listing** share the random folder of the cover (`owner/<token>/1.jpg`), so somebody who reads
  the cover's address on the site can guess theirs. The site itself shows one photo, and the texts speak of one. The Mini
  App shows all of them to everybody who opens the listing.

Accepted by the lead:

- **A page that stays open** keeps what it has loaded until it is reloaded.
- **More than 1 000 listings for rent in Tashkent:** the search stops at the newest 1 000 before the rules of N2, so the
  counts stop growing there. The same limit as in the feed (WP-100).
- **The note stands beside the button for every new listing**, a single room or a flat outside Tashkent included, although
  the site shows neither today. The server does not record that the note was read.
- **A cached answer is not checked again** when it is read. It lives for 60 seconds; a change of its shape or of a rule of
  N5 raises the version in the cache key.
- **A publication time in the future** would count as new. The server sets that time itself when a listing is published.
- **`x` can differ by 0.01 %** from exact arithmetic at a tie, about 3 m; the site rounds to 0.1 %.
- **Yangi Toshkent**, the thirteenth district of HOMI's reference, stands in the site's list of districts only while
  listings are counted there; the other twelve always do.

## Done when

- With `source.landing.*`, `source.reference` and the listings on `native`, no legacy configuration and HTTP forbidden, both
  methods answer the contract with `meta.source` `native`, and no answer holds a phone, a description or a true point.
- The tests that list the landing's drivers run on three.
- The note stands beside the publish button of a new listing, and both privacy texts have the sentence.
