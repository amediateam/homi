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
  error boundary and a catch-all 404. The three owner addresses answer 404 until the owners' pages ship.
  `proxy.ts` handles locale routing and the permanent redirects. The privacy addresses answer 404.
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

## Run the A2 end-to-end checks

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

The routing spec checks the raw response HTML for legacy brand words, including each localized
404. It also compares both server-rendered counters with the stub API without following Telegram
links. The CSP spec checks documents, redirects and the three metadata routes.
