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
