# HOMI landing

WP-61 A1 provides the landing libraries, locale catalogue and unit tests.

- `lib/brand.ts` resolves the public site, Telegram bot and optional support username. Call
  `getLandingBrand()` from the page entry point to validate the build configuration during rendering.
- `lib/links/` and `lib/analytics/visit.ts` build Telegram links and keep the visit ID within the tab.
  `components/BotLink.tsx` adds the visit after hydration.
- `listingUrl(botUsername, number)` builds card links from the configured bot and the listing number.
  If it returns `null`, use the bot link as the card's fallback.
- `lib/landing-data.ts` reads the live, pins and owner switch endpoints on the server using `API_URL` or
  `NEXT_PUBLIC_API_URL`. `lib/landing/` holds district normalization and display formats.
- The live numbers can come from `stub` fixtures, the `legacy` service or `native` owner listings for long-term rentals in Tashkent.
- `components/RichText.tsx` and `components/DemoMarker.tsx` use the landing catalogue. `lib/flags.ts`
  holds the landing's development switches.

## Import the catalogue

From `frontend/packages/i18n`, run the importer on a scratch copy of the release's `landing-i18n.js`.

```sh
node scripts/import-landing.mjs --from /path/to/copy/landing-i18n.js --release d82e3a08283c --report /path/to/landing-import.md
```

The importer writes the three locales and the key inventories to `messages/landing/`. Use `--to <dir>` for a
scratch output directory. The catalogue modules require the generated locale files before building or running the
full frontend suite. Add HOMI wording in `messages/homi-landing/` and use `getLandingMessages(locale)` from
`@homi/i18n`.

Run the A1 unit projects from `frontend/` with `pnpm --filter @homi/i18n test` and `pnpm --filter landing test`.

## A2 routes and frame

- `app/[locale]/` contains one prerendered home for each of `/`, `/uz/` and `/en/`, the localized
  error boundary and a catch-all 404. `proxy.ts` handles locale routing and the permanent redirects.
- `components/landing/` contains the header, hero, final section, footer, floating QR and dock.
  The inline language script runs during HTML parsing. It reads the browser's languages and
  `homi-landing-lang` without personalizing the server HTML.
- `lib/cached-landing-data.ts` wraps the A1 readers using the `landing` cache profile in
  `next.config.ts`. The home counters are rendered on the server.
- `lib/seo/`, `app/{manifest,robots,sitemap}.ts` and `lib/security-headers.ts` define metadata,
  indexing and the CSP. `lib/brand.ts` lists the public assets.
- The local and CI QR defaults to the neutral SVG when a bot-specific SVG is absent. Staging and
  production require the matching SVG. The lead supplies the named bitmaps before checking icons and
  share images.

The homes are prerendered. Campaign attribution from `?s=` requires JavaScript. With JavaScript
disabled, the bot links use `s_web` and lose the campaign tag.

## The first scene (B1)

- `lib/motion/display.ts` chooses the display version: `v1` (moved by the scroll), `v2` (played by a clock, with a
  `simple` form) or `static`. An inline script writes it to `data-display` on `<html>` before the first paint.
  `?v=1|2`, `?anim=on|off` and `?motion=raw` override it for a check.
- `components/landing/story/StoryStage.tsx` holds the one state of the scene, a step and a beat, and puts it on the
  section as `data-step` and `data-beat`. `lib/motion/scene.ts` has the tables that map the scroll (v1) or the time
  (v2) to it. `app/story.css` and `app/phone.css` draw each state.
- The scroll shares in `app/story.css` and in `scene.ts` describe the same 6 950 px timeline. Change them together.
  The CSS compiler writes `0s` for an omitted duration in a list of animations, so such a list needs
  `animation-duration: auto, auto`.
- `components/landing/phone/` is the phone. During the show it is a picture (`role="img"`) with an `inert` screen.
  `lib/landing/phoneMessages.ts` takes its words from the Mini App's catalogue or `phone.*` of `messages/homi-landing/`.

## The live phone (B2)

- `lib/landing/phoneView.ts` supplies `scriptedView` during the show. At `map 2` the same phone takes visitor input
  through `phoneReducer`. `components/landing/phone/phoneContext.ts` shares the view and `lib/landing/phoneFilters.ts`
  defines the filter rules.
- In `components/landing/phone/`, `PhoneMap.tsx` draws the live price buttons, `PhoneCard.tsx` draws the listing card,
  `PhoneFilters.tsx` draws the demo filters and `PhoneTabs.tsx` has the favourites and radar tile. `PhoneTaps.tsx`
  draws the scripted cursor and the demo finger. `useMapPan.ts` handles panning and `usePins.ts` loads the pins.
- `app/api/pins/route.ts` answers with `source` and `pins` from the cached reader. Each pin has `number`, `x`, `y`,
  `rooms`, `price_usd`, `delta_pct`, `tone`, `area`, `floor`, `floors_total`, `district`, `point`, `photo_url`,
  `age_min`, `is_owner`, `in_all` and `in_rooms`. Rent pins wait 600 ms after page load. Sale pins wait for that delay
  and for first use of the live map or sale view. The phone requests them once per mount.
- `e2e/live-map.spec.ts` covers the handover to the visitor, keyboard and drag controls, filters, sale pins,
  favourites and the radar tile.

## The map image

`public/img/map-tashkent.webp` is drawn from OpenStreetMap data (ODbL; the credit is on the map and in the footer).
The pins of `GET /landing/pins` are percentages of its extent: west 69.08, south 41.22, east 69.42, north 41.38 in Web
Mercator. Keep the extent and the 1 800 × 1 125 proportions when you draw it again.

1. Ask the [Overpass API](https://overpass-api.de/) for three files, with a margin around the extent. Each query starts with
   `[out:json][timeout:50];` and ends with `out geom qt;`, with `(41.21,69.06,41.39,69.44)` as the box:
   - roads: `way[highway~"^(motorway|trunk|primary|secondary|tertiary)(_link)?$"]`
   - areas: `way[natural=water]`, `relation[natural=water]` and `way[leisure=park]`
   - lines: `way[waterway~"^(river|canal)$"]` and `way[railway=rail][!service]`
2. `node scripts/render-map.mjs map.svg roads.json areas.json lines.json`
3. Photograph `map.svg` in a browser at 1.5× (2 700 × 1 688 px), then
   `magick map.png -quality 60 -define webp:method=6 public/img/map-tashkent.webp`.

## Part C

- `components/landing/` has `LiveSection.tsx` and `LiveShow.tsx` for the live pushes and counter,
  `OwnerAgentSwitch.tsx`, `OwnersBlock.tsx`, `SavingsBlock.tsx` and `Faq.tsx`.
- `components/landing/showcase/` has the search, cards and district links. The rent cards are in the server
  HTML. `app/api/showcase/route.ts` handles the GET form without JavaScript. `app/api/pins/route.ts` serves
  the sale cards with `deal=sale`, `view=showcase` and a `locale`.
- `app/[locale]/` serves the privacy and owners' pages. The owners' pages answer 404 while `owner_enabled`
  is false. `lib/links/site.ts` re-exports their localized paths from `@homi/config`.
- The privacy page shows `components/landing/AdsSection.tsx` (Meta ads, WP-63) while `meta_ads` of
  `GET /reference` is true, and then carries that section's later date.
- `components/SiteAnalytics.tsx` schedules PostHog with memory persistence and no cookies. Set
  `NEXT_PUBLIC_POSTHOG_KEY` and `NEXT_PUBLIC_POSTHOG_HOST` to enable it.
- `NEXT_PUBLIC_SITE_URL` sets the landing origin, `NEXT_PUBLIC_SUPPORT_USERNAME` the Telegram support
  contact, and `NEXT_PUBLIC_LLM_VENDOR` and `NEXT_PUBLIC_TRANSCRIPTION_VENDOR` the providers named on the
  privacy page. `API_URL` overrides the server's API base. `CSP_REPORT_URI` sets an optional CSP reporting
  endpoint. The Mini App sets its own `NEXT_PUBLIC_SITE_URL` for the owners' and privacy links.
- `e2e/{sections,showcase,pages,analytics,parity}.spec.ts` cover the sections, routes and pages, analytics
  without a key and with one, and the 47 parity scenarios.

## Run the end-to-end checks

Start the local API on stubs. Keep port 3000 free so Playwright builds and starts the landing with
`homi_ci_bot`. Run from `frontend/`:

```sh
API_URL=https://api.homi.loc/api/v1 NODE_EXTRA_CA_CERTS="$(mkcert -CAROOT)/rootCA.pem" \
  E2E_BASE_URL=https://app.homi.loc pnpm test:e2e --project=landing-desktop --project=landing-phone
```

`E2E_BASE_URL` skips the Mini App web server when running only the landing projects. Playwright can
reuse a running server on port 3000 locally. If using that option, start a production build with
the same stub API, bot and `NEXT_PUBLIC_SITE_URL=http://127.0.0.1:3000`. The API URL must be local.
Use `API_URL=http://127.0.0.1:8080/api/v1` when using the CI stub server over HTTP locally.

Add `E2E_ANALYTICS=1` for the `@analytics` tests alone, against a build with a fake PostHog key, or
`E2E_FULL=1` and `--project=landing-ios` for the phone in WebKit.

The routing spec checks the raw response HTML for legacy brand words, including each localized
404. It also compares both server-rendered counters with the stub API without following Telegram
links. The CSP spec checks documents, redirects and the three metadata routes.
