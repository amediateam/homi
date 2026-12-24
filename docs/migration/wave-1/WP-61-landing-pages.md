# WP-61 — Landing pages

| Field | Value |
| ----- | ----- |
| Stage | E |
| Status | WAITING: parts A1, A2, B1, B2 and C built (#242, #245, #250, #255, #256); production track: the landing at `https://homi.uz` and `https://staging.homi.uz` (its env keys are written since 2026-12-24, the PostHog key is owed), the deploy, Lighthouse on staging and the checklist with screenshots (steps 16, 17); the logo file and the artwork made from it. The Russian texts, the owners' page and `faq.a8` included, are accepted (DEC-149); the Uzbek ones are read before the launch, the English after it. The privacy texts are approved in Russian by the head of HOMITECH, no lawyer is asked (DEC-141), and their publication is owed (WP-70). The two QR files of the bots are merged (#295); scanning each with a phone is owed |
| Depends on | WP-60, WP-20, WP-62, WP-80 (`owner_enabled` of `GET /reference`) |
| Size | about 8 600 changed lines, L — the legacy landing is one 154 KB script plus its styles (*the landing intake added the showcase, the count under the first button and the hint bar: about 900; the landing intake of 2026-12-03 the call to owners, the owners' page and the brand's profiles: about 700*). Three PRs: part A = steps 1–9 (routing, texts, links, head, headers, data loader, frame: a complete simple page). Part B = steps 10–12 (display versions, hero and phone, live map). Part C = steps 13–17 (sections with the showcase, privacy, analytics, scenarios). Production works after each part |
| Behaviour reference | `03b` at legacy landing release `d82e3a08283c` (the landing intake of 2026-12-03; `d9bbbc696337` before it): §1 (LND-001 … LND-039, LND-065 … LND-072), §1.5, §1.6 (the 47 parity scenarios), §3.1 (BR-LND-001 … BR-LND-030), §4.1 (LB-LND-001 … LB-LND-020), §5.1; `04` §6.1 (payloads the bot accepts); `25` §3.6, §3.7, §3.9, §4.4, §7; task files KV-FE-100, KV-FE-102 … KV-FE-113. Not used: KV-FE-101 and KV-FE-114 … KV-FE-129 (SEO, Wave 3) |
| Needs from the production track | (1) The landing app served at `https://homi.uz` and `https://staging.homi.uz` (vhost, TLS, the Node process of `frontend/landing`); staging answers with `X-Robots-Tag: noindex` on every path. (2) Env of the landing app per environment. Keys that `frontend/landing/.env.example` already has keep their names: `NEXT_PUBLIC_APP_ENV`, `NEXT_PUBLIC_API_URL`, `NEXT_PUBLIC_CDN_URL` (the media host of the CSP and of the snapshot photos), `NEXT_PUBLIC_APP_URL`, `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME`. New: `NEXT_PUBLIC_SITE_URL`, `API_URL` (server-side address of the API, the name WP-21 uses in `frontend/app`; falls back to `NEXT_PUBLIC_API_URL`), `NEXT_PUBLIC_SUPPORT_USERNAME`, `NEXT_PUBLIC_POSTHOG_KEY`, `NEXT_PUBLIC_POSTHOG_HOST` (HOMI's own project of that environment, DEC-47). (3) nginx adds no second `Content-Security-Policy` header and keeps HSTS, `nosniff` and `Referrer-Policy` consistent with the app's values (below). (4) The media host serves the snapshot proxy of WP-60. Nothing else |

## Goal

`homi.uz` shows the full legacy landing under the HOMI brand in Russian, Uzbek and English: the scene in which
channel posts become one card inside a phone, the phone demo that turns into a live price map, live pushes, the
owner and agent switch, the savings block, the showcase «Квартиры прямо сейчас», the FAQ, the final block with the QR
code, and the privacy pages; while HOMI's owner cabinet is on, also the call to owners and the owners' page «Сдать
квартиру» (*added by the landing intake of 2026-12-03*). Every button leads into HOMI's bot with the source tag and the visit id, every showcase
link into HOMI's Mini App; every number comes from `GET /api/v1/landing/*`.

## Scope

In:

- Routes `/`, `/uz/`, `/en/`, the privacy pages, the localised 404 and error pages; language selection and switching.
- Catalogues for the landing and privacy texts; plural and number rules.
- Head metadata, icons, manifest, Open Graph images, `Organization` and `WebSite` structured data, `robots.txt` and
  a sitemap of the landing's own pages.
- Security headers with a Content-Security-Policy; site analytics with HOMI's PostHog project; the visit id.
- Link builders for HOMI's bot and Mini App.
- The data loader for `GET /api/v1/landing/live` and `/landing/pins`; the demo marker.
- Every block and behaviour of the table "LND items" marked "in".
- The showcase «Квартиры прямо сейчас» of legacy landing release `67b3942a8340` (LND-065, DEC-95): «Снять /
  Купить», the search form with its phone sheet, the ten freshest listings, the Tashkent districts with counts and
  the lead line; cards open the listing in the Mini App, the search form and the district links open the Mini App's
  feed with that filter through the launch parameter of WP-62. The count under the first button (LND-066) and the
  language hint bar of `/` (LND-067, DEC-96) (*added by the landing intake*).
- The owners' page «Сдать квартиру» in three languages (DEC-91, LND-068): the target of «Отправить хозяину» in the
  Mini App's survey (WP-82), which links it with `?s=tenant`; once it is built, `brand.links.owners` of the Mini App
  points at it. Legacy's Mini App links `/sdat-kvartiru/`, `/uz/kvartira-ijaraga-berish/` and
  `/en/list-your-apartment/` (`$KVADRO_ROOT/demo/app/src/features/radar/FoundSheet.jsx:80-92` at r38), but the page is
  not part of the static legacy landing: legacy's own backend checklist lists it as not done
  (`$KVADRO_ROOT/docs/api.md:1483-1484` at r47; `:1411-1412` at r38), and the landing sync never downloads a backend-rendered page, so no sync can
  bring it (Q-LND-012) (*corrected by the landing intake; the intake of `index-YX9bFVws.js` had expected a sync to
  bring the page*). Since legacy landing release `1f7feec3b575` the landing itself links it three times — the header
  switch «Снять · Сдать» (LND-070), the block «Хозяевам» (LND-071) and a footer column «Хозяевам» (LND-018) — and
  legacy's recovery notes name the backend renderer, still outside the mirror (`03b` LND-068). DEC-121 settles it:
  step 1 asks the developer for a copy of legacy's production page in three languages, and this package describes
  HOMI's page from that copy, or writes **HOMI's own page** when no copy is there by then (DEV-070); it builds the
  three links and the line «… — сервис поиска
  жилья …» above the showcase (LND-072); the page and the three links exist only while the owner cabinet is on
  (`owner_enabled` of `GET /reference`, DEC-81), otherwise the landing has none of them and the three addresses
  answer the 404 page (fix of LB-LND-020). The block «Хозяевам» shows legacy's figures ×11 and 40 % (DEC-124)
  (*added by the landing intake of 2026-12-03*).
Out:

- SEO pages, their path parser, sitemap entries, interlinking, `hreflang` to SEO pages, CSV exports, the footer
  link blocks into SEO pages (LND-018: since legacy landing release `67b3942a8340` the footer's link columns of
  rent, rent by district, sale and prices), the listing pages `obyavlenie/<id>/` (URL-063) and «О сервисе»
  `o-servise/` (LND-069, URL-065) — Wave 3 (KV-FE-101, KV-FE-114 … KV-FE-129).
- The Mini App side of the showcase's filter links — WP-62.
- The landing data itself — WP-60. The `/start` payload handling in the bot — WP-52.
- The final legal wording of the privacy text, the owner cabinet's paragraphs included — WP-70
  (*added by the owner-cabinet plan*).
- Meta ads (DEC-122, DEC-123): the link `/go/<code>`, the click records, the Conversions API and the privacy section
  «Реклама в Instagram и Facebook» of legacy landing release `1f7feec3b575` (`03b` LND-003, URL-067) — WP-63, after
  this package, behind its own switch (*added by the landing intake of 2026-12-03*).
- The debug and benchmark overlays of the legacy script (`?bench=1`, `?debug=vh`): development tools, not rebuilt.

## Decisions that bind this package

| # | Decision | Consequence here |
| - | -------- | ---------------- |
| 1 | DEC-38, `25` §7 | The whole legacy landing, without the SEO pages. A block is left out only when the table "LND items" says why |
| 2 | DEC-32, `25` §2 rule 3 | Rebuilt from the audit. No legacy script or stylesheet is copied; the generated `miniapp.css` and `miniapp-i18n.js` of legacy (LND-036) have no successor — the phone is built from `@homi/ui` tokens and `@homi/i18n` keys |
| 3 | DEC-40, `25` §2 rule 5 | Name, logo, bot, support contact, site address and legal texts come from one brand layer. No legacy brand word, handle or host may reach a page (test) |
| 4 | DEC-36 and answer 5 of the developer | Defects of the table "Defects" are fixed. A defect whose fix is a `DEV` row is built behind a flag in `lib/flags.ts`, off: DEV-039, DEV-040, DEV-042 (DEV-038 is the default since DEC-96, without a flag) |
| 5 | DEC-44, `25` §3.7 | next-intl, as in the Mini App, with the catalogues of `@homi/i18n`. Unlike the Mini App the default language has no prefix (`/`), because that is the legacy address shape |
| 6 | DEC-47, `25` §3.9 | HOMI's own PostHog project per environment; an absent key means no analytics code is loaded |
| 7 | `25` §4.4, RK-27 | When an answer has `meta.source = stub`, the block that shows it carries the "demo data" marker of WP-20 |
| 8 | `25` §4.1 | The API answers `503 source_unavailable` → the page renders without that block's numbers; it never fails |
| 9 | DEC-08 (answered 2026-12-16, ADR-0023) | A policy without nonces, set in `next.config.ts`, with `'unsafe-inline'` scripts as a recorded residual risk; documents prerendered and cached; the hash-based option is not viable (D17) |
| 10 | DEC-49 | No new package beyond the approved batch. `next-intl` is in `frontend/landing/package.json` since WP-03; `posthog-js` (installed by WP-03 for `app` only) is added to it at the same exact version, with the `@homi/*` workspace packages the landing imports — a `package.json` and lockfile change the PR names for the first developer; a QR generator is **not** added (static files, see "Brand") |
| 11 | DEC-46, `25` §9 | Functional parity; the checklist is run in ru, uz and en at 1 366 × 860 and 390 × 844 |
| 12 | DEC-95, DEV-067 | The whole showcase; its links lead into HOMI's Mini App (cards `l_<number>-web`, search and districts `f_…` of WP-62), not to SEO pages |
| 13 | DEC-96 | The language of `/` as legacy since `d9bbbc696337`: no redirect by the browser language; the hint bar instead |
| 14 | DEC-121 (supersedes DEC-97), DEV-070 | The owners' page (from a copy of legacy's production page the developer brings, else HOMI's own) and the call to owners of legacy landing release `1f7feec3b575` — the header switch, the block «Хозяевам», the footer column «Хозяевам» — all of them only while `owner_enabled` of `GET /reference` is true (DEC-81) (*added by the landing intake of 2026-12-03*) |
| 15 | DEC-124 | The block «Хозяевам» shows legacy's figures «×11» and «40 %» as fixed texts of the catalogue, with legacy's wording (*added by the landing intake of 2026-12-03*) |
| 16 | DEC-40, `25` §2 rule 5 | `Organization.sameAs` lists HOMI's own profiles from `brand.profiles` (`@homi/config`), empty until the product owner names them; while it is empty the structured data has no `sameAs`. Legacy's profiles (`03b` LND-033, landing releases `45883ce0211e` and `d82e3a08283c`) are never copied (*added by the landing intake of 2026-12-03*) |

## Decided by the lead (2026-12-16)

On 2026-12-15 a Codex read-only check compared this specification with the code it builds on (WP-20 … WP-23, WP-32,
WP-52, WP-60, WP-62, WP-80) and with the installed Next.js. The lead spot-checked it against the sources:

- the bot's visit suffix and nine-digit rule in `backend/app/Telegram/DeepLinks/StartPayloadParser.php`;
- the inputs of `frontend/packages/i18n/scripts/import-legacy.mjs`;
- `owner_enabled` in `ReferenceResource.php`;
- the docs path;
- the legacy text file `landing-i18n.js` of landing release `d82e3a08283c`:
  - 158 keys per language;
  - JSON after `window.LANDING_TEXTS = `;
  - plural arrays;
  - the entities `&nbsp;` and `&#8209;`;
  - the tags `<br>` and `<b>`;
  - 27 brand mentions.

The decisions below bind the build and override the sections after them where the two differ. DEC-08 (rendering and
CSP) is D17.

**Split and order**

- **D1. Part A is two PRs.** The wave allows 1 500 … 3 000 changed lines per PR, and Codex estimates part A at
  3 000 … 4 000.
  - **A1** holds the libraries, the catalogue and their unit tests, and no route:
    - the workspace packages and the brand layer;
    - the importer and the landing catalogue, and `RichText`;
    - the links and the visit id;
    - the formats and the districts;
    - the data loader and the owner switch reader;
    - the flags and the demo marker.
  - **A2** holds the application surface:
    - routes, `proxy.ts`, the frame and blocks of step 9;
    - head, robots, sitemap and manifest;
    - the headers and the CSP;
    - the 404 and error pages;
    - the assets;
    - the Playwright landing server and the e2e specs.

    A2 starts after DEC-08 is answered.
- **D2. The installed docs.** Next.js is 16.5.1, and its docs are in `node_modules/next/dist/docs/app/` without number
  prefixes. Read the paths of "Next.js: read first" accordingly: `01-getting-started` is `getting-started`,
  `02-guides` is `guides`, `03-api-reference/03-file-conventions` is `api-reference/file-conventions`, and so on.

**Packages**

- **D3. The landing's packages.** The landing depends on `@homi/api-client`, `@homi/config`, `@homi/i18n`,
  `@homi/search`, `@homi/types` and `@homi/ui`, and on `@homi/testing` for tests. These are workspace links under
  decision 10, added by the lead's first commit.
  - `next-intl` stays at 4.16.2. The Mini App has 4.16.3, but aligning them is a dependency change this package does
    not need.
  - `posthog-js` is added in step 15 (part C), at the Mini App's exact version at that time: 1.457.5 today, not the
    1.434.15 of WP-03.

**Brand and assets**

- **D4. Assets are placeholders for now** (developer, 2026-12-15: «Заглушки сейчас»).
  - The files are neutral HOMI placeholders, as in the Mini App: a text logo, plain icons, OG images with the name.
  - They carry the file names of "Brand", and only `lib/brand.ts` names them, so the product owner's files replace
    them without a code change.
  - A bot's QR file is a placeholder until the product owner supplies the real ones. The build still fails when the
    file for `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME` is missing.
  - The assets belong to A2.
- **D5. No profiles.** `brand.profiles` is empty, so the structured data has no `sameAs` (decision 16).
- **D6. No public rollout yet.** The production track does not point `homi.uz` at this landing until both hold:
  - the product owner's assets have replaced the placeholders;
  - part C is merged.

  Staging may serve it before that.

**Texts**

- **D7. The importer.** `packages/i18n/scripts/import-landing.mjs` follows the importer of WP-20. It reads a **copy**
  of `landing-i18n.js` as text and parses the JSON after `window.LANDING_TEXTS = `; it never runs the file. It writes
  `messages/landing/{ru,uz,en}.json`, `keys.json` and `leaf-and-prefix.json`. Rules:
  1. A dotted key becomes a nested path; a key that is also the prefix of other keys moves to `<key>._`.
  2. A plural array becomes an ICU plural on `n`:
     - ru `[one, few, many]`, with the third form also as `other`;
     - en `[one, other]`;
     - uz `[other]`.
  3. Numeric entities and `&nbsp;` become their characters (U+00A0, U+2011 …). Any other named entity stops the
     import.
  4. `<br>` and `<b>…</b>` become tags that `t.rich` of the installed next-intl renders. Any other tag stops the
     import.
  5. Characters ICU treats specially are escaped, and `{name}` placeholders stay arguments. Every changed value is
     reported.
  6. Otherwise values stay byte-identical; uz keeps U+02BB and U+02BC.

  The lead runs it on a scratch copy of the release, and only the generated JSON is committed (DEC-32). The privacy
  texts are imported in part C, with the privacy pages.
- **D8. The landing catalogue stands apart.** Landing messages never merge into the Mini App's tree, because their
  key names overlap (`own.*`).
  - `@homi/i18n` exports `getLandingMessages(locale)`: the generated `landing` layer with a hand-written override layer
    `messages/homi-landing/{ru,uz,en}.json` over it.
  - The override layer rewrites every value that matches a `brand-words.json` pattern.
  - The catalogue test scans the merged landing messages as well.

**Links**

- **D9. Bot links follow "Links into Telegram", with two additions:**
  - A tag is dropped when the payload would hold nine digits in a row once `-` and `_` are removed: the bot treats
    such a payload as unknown (`StartPayloadParser.php`).
  - The visit suffix `--v<id>` is added only after hydration. The server HTML, and a page without JavaScript, carry
    `s_web[_<tag>]`.
- **D10. One guarded wrapper for showcase links.** `encodeLaunchFilter` is called only through one wrapper in
  `lib/links/telegram.ts`.
  - A district code first passes through `lib/landing/districts.ts`.
  - An invalid value, or any throw, gives the plain bot link `s_web[_<tag>]`.

**Data**

- **D11. Districts.** `lib/landing/districts.ts` holds two things:
  - the showcase's twelve Tashkent codes, in the legacy order;
  - the alias map `chilanzar → chilonzor`.

  Counts, pins, savings rows and links all go through it. A code that is neither canonical nor an alias stays out of
  district filters and savings rows; a card may still show the API's district name.
- **D12. The data loader.** `lib/landing-data.ts` works as "Data" says. It uses:
  - a server-only typed client, `createTypedClient(createApiClient(…))`;
  - the page's locale;
  - a 3 s abort;
  - a runtime shape check, where a failure counts as `null`;
  - `API_URL`, falling back to `NEXT_PUBLIC_API_URL` as in `frontend/app/lib/session/server.ts`.

  In A1 its functions are plain async functions. A2 wraps them in the cache that DEC-08 settles.
- **D13. The owner switch reader.** The landing has its own reader of the switch, not the Mini App's reference store.
  Any failure gives `false`. How long a cached `true` may live is set with DEC-08 in A2.
- **D14. An invalid `?lang=` counts as absent.** There is no redirect, and the hint bar behaves as for a bare `/`.
- **D15. No privacy or owners' links before part C.** Until part C ships those pages:
  - no page links them;
  - the sitemap lists only the three home pages;
  - the owners' addresses answer the 404 page, as when the switch is off.

  The 404 page's link to the privacy page comes in part C.

**Rendering and CSP (DEC-08, answered by the developer on 2026-12-16)**

- **D17. Option A of ADR-0023.** The facts below come from the spike, the lead's re-checks and a Codex security
  review; the ADR holds the measured table.
  - **The CSP.** The policy of "Head, robots, headers" applies, set in `next.config.ts`, with no nonce:
    `script-src 'self' 'unsafe-inline'`, plus `object-src 'none'`, `base-uri 'none'`,
    `form-action 'self' https://t.me` and `frame-ancestors 'none'`.
  - **Caching.** Documents are prerendered and cached. The landing's data and documents share one cache profile,
    `{ stale: 300, revalidate: 60, expire: 300 }`. Because `expire` is 300, the owner switch and the numbers reach
    visitors within five minutes in Next (up to about ten with a shared cache in front, H5); this replaces "with the
    same cache" of "Data". D13's bound is settled by the same profile.
  - **The 404.** It comes from routing (`notFound()` and the catch-all) and is not decided in `proxy.ts`. Its body is
    blank without JavaScript, which is a known gap: the specification asks for the status.
  - **Hashes.** SRI with `script-src 'self'` blocks every inline script, because Next's inline Flight scripts change
    with the data. KV-FE-006 and Q-SEC-013 are answered.
  - **A2's tests.**
    - The header test sees exactly one policy string.
    - The `csp` e2e spec fails on any violation.
    - JSON-LD escapes `<`.
    - A unit test pins the cache profile.

**Part A2 (lead, 2026-12-16)**

- **D18. The QR file outside staging and production.** A `NEXT_PUBLIC_APP_ENV` of `staging` or `production` needs
  `img/qr-<bot username>.svg`, and the build fails without it. Any other environment (local, CI) falls back to
  `img/qr-placeholder.svg`. This keeps machine-specific bot names out of the repository (ADR-0022), and keeps local
  builds working.
- **D19. The CI bot.** The landing builds and runs in CI with `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME=homi_ci_bot`, set in
  `.github/workflows/frontend.yml` (the build), in `frontend-e2e.yml`, and in the landing web server of
  `frontend/playwright.config.ts`. Playwright's landing projects run against `http://127.0.0.1:3000`.
- **D20. Privacy addresses come with part C.** `/privacy`, `/privacy/`, `/privacy.html` and their locale forms answer
  the 404 page in A2. Their redirects and the page arrive with part C (D15).
- **D21. Placeholder images.**
  - The build writes SVG and code only.
  - The lead renders the bitmap placeholders (`logo-512.png`, the favicons, `apple-touch-icon.png`, `icon-192.png`,
    `icon-512.png`, `og-{ru,uz,en}.jpg`) from text with ImageMagick and commits them under the names of "Brand" (D4).
  - The lead also adds the env keys of the field table to `frontend/landing/.env.example`.

**Part B (lead, 2026-12-17)**

- **D22. Part B is two PRs.** Part B passes the wave's 3 000-line bound as one PR.
  - **B1** holds steps 10 and 11: the display versions, the posts scene, the phone replica, the steps, the lock phase,
    the theme colour, the map image and the `pins` route handler. The map step shows the rent pins, and nothing in the
    phone answers a tap yet.
  - **B2** holds step 12: the live map with its card, drag, filters, feed, favourites, radar tile and sale pins, the demo
    finger, the v2 tap cursor and the «Попробуйте сами» hint.
- **D23. One phone, one state.** The phone is one React component driven by one state: `feed` → `filters` → `map` →
  `lock` (B2 adds `live` after `map`), each with its beats (the sheet opens, two rooms, the two districts, «Без
  риелторов»). In v1 the scroll progress gives the state, in v2 a clock does, through the same pure function and table
  (`lib/motion/scene.ts`). Changes inside the phone are short CSS transitions between states, not scrubbed by the
  scroll: this departs from legacy on purpose, and every step label shows the same screen. The posts, the hero, the
  captions and the phone's own movement stay scroll-driven in v1 (CSS scroll timelines).
- **D24. Who gets which version.** The inline script writes `data-display` on `<html>`:
  - `v2` for `?v=2`, or a coarse pointer without `?v=1`; with `data-simple` when BR-LND-019 asks for it;
  - `v1` for the rest, when motion is allowed and both `animation-timeline: view()` and `timeline-scope` are
    supported. Legacy also runs v1 without the lock phase when only `timeline-scope` is missing; that is one Chrome
    version (115), and it gets the static layout here;
  - `static` otherwise, and in a window lower than 500 px (a small or a zoomed one), where the pinned scene would cut
    its own text; a window that gets that low later switches too. A page without JavaScript has no attribute and is laid out as `static`.

  The page itself never reads `searchParams`, so it stays prerendered (D17).
- **D25. The phone's scale is CSS.** `--ps` comes from `svh` and `vw` lengths (`tan(atan2(…))` gives the ratio), with a
  fixed value where that is not supported. Nothing measures the viewport in JavaScript, so there is no toolbar jitter to
  settle (LND-025). The ranges of legacy stay: 0.36 … 0.8 in the scene, 0.3 … 0.58 in landscape on a phone.
- **D26. The map image is HOMI's own.** Legacy's image is not copied (DEC-32, Q-APP-025). `scripts/render-map.mjs` of the
  landing draws one from OpenStreetMap data (ODbL, credited in the footer and on the map) at legacy's extent:
  west 69.08, south 41.22, east 69.42, north 41.38, Web Mercator, 1 800 × 1 125 points. The bounds were fitted to the
  roads of legacy's image and checked on streets left out of the fit: no quadrant is off by one pixel or more.
  KV-BE-155 needs the same bounds to place HOMI's own pins.
- **D27. The example photos are drawings.** The four photos of the posts and the photos of the phone's example cards are
  neutral SVG drawings of rooms, named only in `lib/brand.ts` (D4).
- **D28. The phone's words.** They come from the Mini App's catalogue, picked on the server by
  `lib/landing/phoneMessages.ts`; only that subset reaches the browser (D8). Words the Mini App does not have (the flat
  titles, «/мес», the example card) are `phone.*` keys of `messages/homi-landing`.
- **D29. Both deals' pins come through `app/api/pins`.** The rent pins are not in the cached HTML either: 150 pins are
  about 40 KB that most visitors never see. The answer holds the fields the phone draws, and no medians. `proxy.ts` lets
  the route pass.
- **D30. The scroll hold of v2** stops wheel, touch and key scrolling while the posts fly, for at most five seconds. It ends at
  once when the page is hidden. A swipe that has begun cannot be cancelled by an event, so `<html>` also gets
  `overflow: hidden` for that time. Since the page now really stops, the show starts when the phone's top passes 40 % of
  the viewport, not legacy's 60 %: at 60 % the visitor would watch it with half of the phone below the screen. Reached
  from below, the steps play without the flight and the hold.
- **D31. No count-up in the hero.** The number is in the server HTML and on the first screen, so counting it up would
  take a painted number away and bring it back. The final block, which is reached by scrolling, gets it in part C.
- **D32. The dock waits for the end of the first scene.** Legacy shows it for a moment while the posts fly, between the
  hero's button and the steps, and hides it again. Here it comes once the scene is behind (BR-LND-022: never over the
  phone), and the floating QR by the same rule.
- **D33. `@homi/ui` is marked free of side effects** (`"sideEffects": ["*.css"]`). The landing uses four of its icons and
  got its dialogs and toasts too: the page's own script went from 39 KB to 15 KB (gzip).
- **D34. Map copy.** «Карта» in the phone carries «© OpenStreetMap» besides the footer's link, since the image is drawn
  from its data.
- **D35. The phone is not a lazy chunk.** The table of blocks and the fix of LB-LND-010 name one. The phone's first card
  is in the server HTML (the page without JavaScript shows it), and the page's whole own script is 15 KB, so a second
  request would win nothing. The live map of B2 is the part to load lazily.
- **D36. Faded layers of v1 stay reachable.** The steps and the lock text are faded by opacity only: screen readers
  keep them (LND-007), and a layer that the Tab key reaches is scrolled into view.
- **D37. One phone, one set of screens.** The show sets the phone's state with `scriptedView` in
  `lib/landing/phoneView.ts`. The screen is `inert` during the show. In v1, v2 and simple, the show ends at the live
  beat `map 2`. The visitor takes over the same map through `phoneReducer`.
- **D38. The live map is not a lazy chunk either.** D35 expected a lazy chunk. D37 makes the live map a state of
  the same phone. The page's own script is 21 KB gzip (15 KB after B1), so a second request would win nothing.
- **D39. Pins are buttons.** Every shown pin is a `<button>` named by price and rooms. Tab follows map order.
  Enter or Space selects a pin. Escape closes its card and returns focus to the pin. The `inert` screen keeps all
  controls out of reach during the show. Legacy's pins take no keyboard input (LND-008).
- **D40. Four rooms means four or more.** The rooms filter treats four as open-ended, also in a range that ends
  at four (BR-LND-011, `lib/landing/phoneFilters.ts`).
- **D41. Display-only rows.** The filter sheet shows legacy's deal, city, housing, term, zones, metro, tenants
  and below-market rows. The map shows «Где я». These controls are disabled with the `phone.displayOnly`
  explanation. A tap opens nothing (BR-LND-017, `03b` lines 505–510, 536–537 and 1683).
- **D42. The weekly forecast keeps legacy's words without «≈».** `03b` line 1714 writes «≈». Legacy's catalogue
  (`messages/legacy/{ru,uz,en}.json`, line 163) leaves it out. The catalogue wins.
- **D43. One sale request per phone.** `usePins` asks for sale pins once per mounted phone, failures included.
  A request already started keeps running when the visitor leaves for the list or the lock screen.
- **D44. A real listing without an allowed photo shows none.** This also holds when the image fails to load.
  The room drawings are for the examples only (`components/landing/phone/PhoneCard.tsx`).

- **D45. The showcase search works without JavaScript.** `components/landing/showcase/ShowcaseSearch.tsx` renders
  an inline GET form for rent. `app/api/showcase/route.ts` answers `303` with the same filter the interactive form
  would use, through WP-62's encoder in `lib/links/telegram.ts`. Valid filters and the fallback both go to
  `https://t.me/<configured bot>`. The form inputs cannot change that destination.
- **D46. Sale cards come from a projection of the pins route.** `/api/pins/?deal=sale&locale=ru&view=showcase`
  returns `source` and the formatted `cards`. `lib/landing/showcase.ts` uses the snapshot time to format ages and
  leaves it out of the answer. Rent rows are in the cached HTML through `getShowcase(locale, "rent", "page")`.
  `app/api/pins/route.ts` answers `400` with `no-store` for an unsupported deal or view before reading the cache.
- **D47. Freshness.** The home's `landing` cache profile in `next.config.ts` sets `stale: 300`, `revalidate: 60`
  and `expire: 300` seconds. `lib/cached-landing-data.ts` computes rent card ages on the server inside the home
  render and sale card ages at route time. Successful sale answers carry `Cache-Control: public, max-age=60`.
- **D48. Missing pins and missing counts degrade apart** (BR-LND-024). `ShowcaseDeals` hides the card row when it
  has no cards. `ShowcaseDistricts` keeps the district links and leaves out counts it has not received. The search
  stays available in both cases. Both components are in `components/landing/showcase/`.
- **D49. The phone's search sheet is a native `<dialog>`.** `components/landing/showcase/ShowcaseSearch.tsx` adds
  one history entry, keeping the address and the router's state. Back closes it and returns focus to the pill on
  the frame after Next handles `popstate`. Forward reopens it.
- **D50. The savings block reads its medians from the rent pins.** On a failed read, with DEV-039 off,
  `lib/landing/savings.ts` uses Chilonzor's $500, $600 and $650 for one, two and three rooms. Those are all the
  fallback prices that `03b` gives (BR-LND-008). The other districts have no fallback rows.
- **D51. The landing's owner links wait for `owner_enabled`.** The header's `OwnerTabs`, the button in `OwnersBlock`
  and the footer column show only while it is true. `app/[locale]/owners-route.tsx` answers 404 otherwise.
  `app/sitemap.ts` checks the switch per locale. A failed read leaves out that locale's owners' entry, and the
  same check limits the owners' page's language choices and `hreflang` alternates (no `x-default` when the Russian
  read fails), so no language link leads to a 404.
- **D52. The privacy pages** (`app/[locale]/privacy/page.tsx`, `components/landing/PrivacyPage.tsx`, the `privacy`
  catalogue layer of `@homi/i18n`) carry the approved Russian text and no pending mark (DEC-141, DEC-153; #287); it is not
  published yet. They
  follow the bot's privacy text in `backend/app/Telegram/Rendering/PrivacyText.php`. The landing cannot read the
  bot's configuration, so it names the text and speech-to-text providers separately from `NEXT_PUBLIC_LLM_VENDOR`
  and `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`. With both blank, the page says no model is used. It describes the bot's
  analytics in both states and points to the bot's `/privacy` for the current state.
- **D53. The owners' page is HOMI's own.** No copy of legacy's page came (DEC-121, DEV-070).
  `components/landing/OwnersPage.tsx` has texts accepted in Russian on 2026-12-24 (DEC-149). Its language switch drops `s`
  and `lang` and keeps the rest of the query and the fragment (`lib/landing/langHint.ts`).
- **D54. Analytics.** `components/SiteAnalytics.tsx` schedules PostHog 1.5 s after `load` through
  `lib/analytics/posthog.ts`, with memory persistence and cookieless mode. A key and a valid ingestion host are
  required. The ingestion origin enters `connect-src` only with a key. `lib/analytics/posthog-config.ts` refuses
  wildcard hosts. The pageview keeps `s` only if it passes `isSourceTag` in `lib/links/telegram.ts`. Step 15 asks
  for the keyless browser check in `e2e/analytics.spec.ts`. Since 2026-12-25 the `@analytics` run covers the landing
  too, on a build with a fake key: one pageview and a click, no cookies, no storage, nothing of the visitor's search.
  The guard over PostHog's `localStorage` probe spans the load of its code, not only `init()`: the module probes when it
  is evaluated on a page that has loaded. Before an event
  leaves, every URL is cut down: a path outside the landing's public pages becomes `/404`, fragments go, referrers
  keep their origin, and search-term and campaign properties are removed in every form (`ph_keyword`, `utm_*`, click
  ids, their `$initial_` and `$session_entry_` copies).
- **D55. The Mini App links the landing's owners' and privacy pages.** `frontend/app/lib/brand/index.ts` uses
  the Mini App's own `NEXT_PUBLIC_SITE_URL` and the paths of `sitePaths` in `@homi/config`. A blank or invalid
  origin hides the links.
- **D56. An empty snapshot gives the first scene's lock screen no pushes.** `components/landing/story/Story.tsx`
  shows one marked example only when the live read failed and DEV-039 is off. See the `null` row under "Data" and
  row 6 of "Defects" (LB-LND-006). The separate `#live` block has its own no-JavaScript example in the block table.
- **D57. The final block counts up once, in view.** It shares `components/landing/CountUp.tsx` with `#live`.
  `lib/landing/counter.ts` gives it 1.2 s and ease-out cubic (BR-LND-007). With reduced motion and in the server
  HTML the number is shown at once. The hero stays still (D31).
- **D58. The parity scenarios are numbered** `SCN-01` … `SCN-47` in the order of the unnumbered table of
  `03b` §1.6. A scenario tied to a device runs only on its Playwright project (`e2e/parity.spec.ts`).

**For the production track**

- **D16. One Referrer-Policy.** The landing sends `no-referrer` ("Head, robots, headers"). The nginx templates
  `infra/{production,staging}/nginx/*homi.conf` send `strict-origin-when-cross-origin`. Only one policy may stand: the
  production track drops nginx's header on the landing hosts. A2's PR names this.

## Fix round A1 (2026-12-16)

A Codex review of the A1 diff (`af8f5fc4`, `6832552d`) found no High finding: six Medium, five Low, five mutations the
tests would miss, and one Mini App note. The lead decided them below. They bind the round and override the
sections after them where the two differ.

**Links**

- **F1. Listing links are built, not passed through.** A card's link is
  `https://t.me/<configured bot>?startapp=l_<number>-web`, built from the pin's or the latest row's `number` (a
  positive safe integer) and the bot of `lib/brand.ts`. The data's `link` is not used. A number that is not a positive
  safe integer gives no link, and the card falls back to the bot link (spec "Behaviour to reproduce": a pin without
  `link`).
- **F2. A tag cannot carry a bot suffix.** After the rule of BR-LND-001, runs of `-` collapse to one `-`, so no tag can
  hold `--`. The bot reserves `--v<visit>` and `--l<number>` (`StartPayloadParser.php`), so `?s=campaign--l123` must not
  ask for a listing, and `?s=x--vabcdefghij` must not forge a visit. This departs from legacy on purpose.

**Data**

- **F3. No redirects.** The landing's API reads pass `redirect: "error"`, so a redirect counts as a failure (`null`, and
  the owner switch `false`).
- **F4. Field values are checked, not only types.**
  - A pin's `x` and `y` lie in 0 … 100.
  - Timestamps (`now`, `generated_at`, `seen_at`) carry an explicit offset (`Z` or `±hh:mm`).
  - A `photo_url` that is not an absolute `https:` URL becomes `null`, so the card hides the image. The host allow-list
    for images is the CSP's `img-src` (A2).
- **F5. The owner switch needs a whole reference answer.** `true` counts only when the response is a success with a
  valid `meta.source`, `data` is an object, and `owner_enabled` is exactly `true`.
- **F6. One row per canonical district.** When an alias and its canonical code both appear:
  - showcase counts are summed;
  - for the same district and room count, the median with the larger `n` is kept.
- **Declined: a byte cap on the API body.** The landing reads only HOMI's own API. That API bounds what it takes from
  legacy (WP-60: 2 MiB), and the 3 s abort covers a stalled body. A cap belongs in `@homi/api-client` for every app if
  it is ever needed.

**Texts**

- **F7. An entity cannot make ICU syntax.** The importer stops on an entity that decodes to `{`, `}`, `<` or `>`.
- **F8. English place names follow the reference** (fix of LB-LND-011). Every English value that names a Tashkent
  district with a spelling other than the reference's English name gets an override in `messages/homi-landing/en.json`.
  Examples are `Shaykhantakhur` → `Shaykhantahur`, and `Chilonzor` → `Chilanzar` in the FAQ. Take the names from
  `backend/resources/fixtures/v1/reference/default.en.json`. A test pins each override against the reference names.
- **Declined: a link renderer in `RichText`.** No landing message has a link today (D7's whitelist is `b` and `br`).
  Part C adds one, with a destination from trusted configuration, when a message needs it.
- **Declined: symlinked output files of the importer.** Only the lead runs it, into the repository.

**Tests the review showed could not fail**

- **F9.** Two fresh visit ids differ (with a real `crypto`). The English plural test checks the English words
  themselves. The Mini App's `own` tree is exactly the Mini App's: the landing keys never leak into it. `getPins` and
  `getOwnerEnabled` time out like `getLive`. A valid `legacy` answer keeps `source: "legacy"`.

**For the production track**

- **F10.** `NEXT_PUBLIC_SUPPORT_USERNAME` of the landing must equal the backend's support username: the Mini App takes
  support from `GET /reference`. A2's PR names this next to D16.

## Fix round A2 (2026-12-16)

Codex's review of the A2 diff (with A1's F1–F9 files attached) found no High, five Medium and ten Low. The lead
decided:

- **H1 (Medium, indexing).** `index` in the head, `Allow` in `robots.txt` and the sitemap's pages need **both**
  `NEXT_PUBLIC_APP_ENV=production` and a site URL equal to `brand.siteUrl`. A staging build whose
  `NEXT_PUBLIC_SITE_URL` is unset (so it defaults to `https://homi.uz`) stays `noindex` and `Disallow: /`. This is
  stricter than the robots row of "Head, robots, headers", which tested the site URL alone.
- **H2 (Medium, stored-language redirect).** When the inline script of step 3 decides to redirect to the stored
  language, it hides the document (`visibility: hidden` on `<html>`) before `location.replace`, so the Russian page
  never paints while the destination loads.
  - The document shows again on `pageshow` with `persisted` (a return from the back-forward cache).
  - After a three-second fallback, so a failed navigation never leaves a blank page.
  - The e2e test delays the destination and asserts that the Russian hero is never visible.
- **H3 (Medium, `/ru/…`).** The permanent redirect of `/ru/…` adds `lang=ru` unless the query already holds a valid
  `lang`. The path prefix ranks above the stored choice (BR-LND-004), so a stored `en` must not override an explicit
  `/ru/`.
- **H4 (Medium, campaign tag without JavaScript) — declined.** The homes are prerendered and the server never sees
  `?s=` (D17). Without JavaScript, the bot links carry `s_web` and the campaign tag is lost. The suggested POST
  fallback costs more than it brings: no-JS visitors from a campaign are rare. Recorded as a known limit in
  `frontend/landing/README.md`.
- **H5 (Medium, freshness with a shared cache) — documented, not coded.** Next serves a stale entry for up to five
  minutes. A shared cache in front that honours `s-maxage=60, stale-while-revalidate=240` may store such an entry and
  keep it for up to five more minutes. The bound is therefore five minutes in Next, and up to about ten minutes with
  such a cache. ADR-0023 and D13's wording are corrected. For the production track: no shared cache in front of the
  landing's documents, or accept ten minutes.
- **H6 (Low, framework redirects without CSP) — declined.** Next's own slash normalisation answers before
  `headers()`. A redirect carries no document, so no policy is needed on it.
- **H7 (Low).** `NEXT_PUBLIC_SITE_URL` must be an `http:` or `https:` origin without credentials, path, query or
  hash. Anything else fails the build, as an invalid bot username does.
- **H8 (Low).** The QR check of D18 requires a regular file, not a directory.
- **H9 (Low).** `updated_at` and the other timestamps of the landing data must be real calendar dates.
  `2026-02-30T08:45:00Z` reads as invalid (`null`), not as March 2.
- **H10 (Low).** Count fields (the live counters, `showcase` counts, `n`) must be non-negative safe integers. Price
  and median fields keep their decimal rule.
- **H11 (Low).** `import-landing.mjs` fails the import on a character reference without its `;` (`&copy`, `&#8209`),
  as F7 does for references that decode to `{ } < >`.
- **H12 (Low, API host guard before the build) — declined.** The landing build reads only the public landing methods.
- **H13 (Low, tests).** Unit tests of the home:
  - non-stub data shows no demo marker;
  - `null` live data hides both counters, and stub data shows the marker;
  - a `503` from the loader (through `getLive` returning `null`) renders the page without numbers.
- **H14 (Low).** In A2 the owners' routes answer the 404 without reading the switch, because there is no page yet
  (D15). Step 14 adds the read together with the page. Remove the A2 read and its helper if nothing else uses it.
- **H15 (Low, tests).** The e2e test fetches every local image the head of each home names (the og image of its
  locale, the icons, the apple icon, the manifest icons, `logo-512.png`) and asserts `200` and an `image/*` content
  type.

## Design

### Next.js: read first

Next.js 16.4 differs from earlier versions; state nothing from memory. Before each step read the named files under
`frontend/landing/node_modules/next/dist/docs/01-app/`:

| Topic | Files |
| ----- | ----- |
| Locale segment, redirect by language | `02-guides/internationalization.md`, `03-api-reference/03-file-conventions/dynamic-routes.md`, `03-api-reference/04-functions/generate-static-params.md` |
| `proxy.ts` (the docs say the `middleware` convention is deprecated and renamed to `proxy`) | `01-getting-started/16-proxy.md`, `03-api-reference/03-file-conventions/proxy.md` |
| Redirects, trailing slash, headers | `02-guides/redirecting.md`, `03-api-reference/05-config/01-next-config-js/{redirects,trailingSlash,headers}.md` |
| Server and Client Components, lazy chunks | `01-getting-started/05-server-and-client-components.md`, `02-guides/lazy-loading.md`, `02-guides/server-and-client-boundary.md` |
| Fetching and caching with `cacheComponents` (it is on in `next.config.ts`) | `01-getting-started/06-fetching-data.md`, `08-caching.md`, `09-revalidating.md`, `03-api-reference/01-directives/use-cache.md`, `03-api-reference/04-functions/cacheLife.md`, `03-api-reference/05-config/01-next-config-js/cacheComponents.md`, `02-guides/public-static-pages.md` |
| Metadata, icons, manifest, Open Graph, robots, sitemap, JSON-LD | `01-getting-started/14-metadata-and-og-images.md`, `03-api-reference/04-functions/generate-metadata.md`, `generate-viewport.md`, `03-api-reference/03-file-conventions/01-metadata/{app-icons,manifest,opengraph-image,robots,sitemap}.md`, `02-guides/json-ld.md` |
| 404 and error pages | `01-getting-started/10-error-handling.md`, `03-api-reference/03-file-conventions/{not-found,error}.md` |
| Content-Security-Policy | `02-guides/content-security-policy.md` — it states that nonces require dynamic rendering, and describes the variant without nonces and the experimental hash-based option |
| A class on `<html>` before the first paint | `02-guides/preventing-flash-before-hydration.md`, `02-guides/scripts.md`, `03-api-reference/02-components/script.md` |
| Images, fonts, CSS | `01-getting-started/{11-css,12-images,13-fonts}.md`, `03-api-reference/02-components/{image,font}.md` |
| Environment variables, analytics, third-party code | `02-guides/environment-variables.md`, `02-guides/analytics.md`, `02-guides/third-party-libraries.md` |
| Tests | `02-guides/testing/` |

How next-intl leaves the default language without a prefix and plugs into `proxy.ts` on this Next.js version is to
be read in the next-intl documentation before step 3 (`UNVERIFIED` here, as in `25` §3.7).

### Routes

```text
frontend/landing/
├── app/
│   ├── [locale]/
│   │   ├── layout.tsx          html lang, fonts, display-version script, analytics mount, demo marker
│   │   ├── page.tsx            the landing
│   │   ├── privacy/page.tsx    the privacy page
│   │   ├── <owners' page>/     the owners' page (step 14, DEC-121); its three localised segments by the routing of step 3
│   │   ├── not-found.tsx       localised 404, noindex
│   │   └── error.tsx
│   ├── robots.ts  sitemap.ts  manifest.ts
│   └── global-not-found.tsx    404 for paths that match no route (experimental; read not-found.md first)
├── components/landing/         one file per block (below)
├── lib/                        brand, flags, links, analytics, landing-data, landing, motion, seo
├── i18n/                       routing.ts, request.ts, navigation.ts (as in frontend/app)
├── proxy.ts
├── public/                     icons, og images, brand and demo images, QR files
└── tests/  e2e/
```

| Address | Answer |
| ------- | ------ |
| `/`, `/uz/`, `/en/` | the landing in ru, uz, en; `<html lang>` accordingly (LND-001, LND-002) |
| `/privacy/`, `/uz/privacy/`, `/en/privacy/` | the privacy page |
| `/sdat-kvartiru/`, `/uz/kvartira-ijaraga-berish/`, `/en/list-your-apartment/` | the owners' page in ru, uz, en, keeping `?s=` (LND-068, DEC-121), while `owner_enabled` is true; while it is false, and until step 14 builds the page, the HTML 404 of the last row. `brand.links.owners` of the Mini App points at it once it is built; the survey's block uses it only while `owner_enabled` is true (WP-82) (*added by the landing intake of 2026-12-03*) |
| `/uz`, `/en`, `/privacy` | permanent redirect to the slashed address, query kept (LND-038) |
| `/ru/…` | permanent redirect to the same path without the prefix |
| `/index.html`, `/privacy.html` | permanent redirect to `/` and `/privacy/`, query kept |
| anything else | `404` as an HTML page in the language of the prefix, `noindex,follow`, with links to `/`, the bot and the privacy page — never JSON (fix of LB-LND-013) |

Language of `/` (BR-LND-004 as legacy has it since landing release `d9bbbc696337`, DEC-96): (1) `?lang=ru|uz|en`;
(2) the path prefix; (3) the stored choice; otherwise `/` is Russian. The browser languages no longer choose the
page: they only show the hint bar.

- Steps 1 and 3 end on the page of that language: `proxy.ts` redirects a request for `/` with `?lang=uz|en` to
  `/uz/` or `/en/`, keeping `s`, `utm_source` and other parameters and dropping `lang`; `?lang=ru` serves ru without
  a redirect and hides the hint bar, and an unknown value is ignored, as legacy; a small inline script on `/`
  redirects before the first paint when a stored choice differs. Legacy translates the page in place instead; the
  visible result is the same, and the address says the language (HOMI's own, as before).
- Hint bar (LND-067, BR-LND-029): on `/` without `?lang=` and without a stored choice, when the browser languages
  resolve to uz or en by the old rule — `uz` or `ru` wins; `kk`, `ky`, `tg`, `tk`, `be` count as `ru`; `en` only when
  none of those appears anywhere in the list — `components/landing/LangHint.tsx` shows one line under the header
  «Oʻzbek tilida ochish · Open in English» with links to `/uz/` and `/en/` that keep the current query (without
  `lang`) and hash, as the menu's addresses do (fix of LB-LND-019: legacy's links are bare and lose `?s=` and
  `utm_source`). It is decided in the browser (the
  server HTML of `/` is the same for everyone and is cached; *integrator's choice*), so the bar is in the HTML with
  `hidden` and the inline script of step 3 unhides it; a link of the bar stores nothing, so the bar shows again on the next visit to `/`; a
  choice in the language menu stores the choice and hides the bar. Styles: centred under the header over the post
  cloud, as wide as its text and at most the viewport less 32 px, its own white background, `#0e0e10` over the dark
  first scene, more compact at 400 px and below. A visitor or crawler whose browser languages do not resolve to uz or en gets ru without the bar.
- Step 3: the choice is kept in `localStorage` under `homi-landing-lang` — not in a cookie, because the privacy text
  says the site sets none.
- A language switch (menu or footer buttons) is a navigation to the address of that language with the query and
  hash kept; it stores the choice (BR-LND-005). All addresses in the page are root-relative (fix of LB-LND-001); the
  uz and en pages are rendered from the same components (fix of LB-LND-003).
- The flag `dev038RootAlwaysRu` of the first version of this specification is dropped: DEV-038 is what legacy does
  now (*changed by the landing intake*).

### Texts and formats

- The landing keys (106 at the audit; 146 at legacy landing release `d9bbbc696337`, with 32 `vit.*`, 4 `foot.*`
  and 4 `faq.*` keys added) and the privacy texts live in `@homi/i18n` under `messages/landing/{ru,uz,en}.json` and
  `messages/privacy/{ru,uz,en}.json`, with the legacy key names (LND-028). They are imported once from the legacy
  catalogue file with the importer pattern of WP-20, then brand words are rewritten by the `messages/homi` layer.
  The keys of the phone demo are the Mini App keys already in the package (WP-20).
- No text reaches the DOM as raw HTML: `components/RichText.tsx` maps the few allowed tags (`br`, `b`, links) to
  elements.
- `lib/landing/format.ts`: plurals — ru three forms, en two, uz one; numbers — `ru-RU` grouping for ru and uz,
  `en-GB` for en; money `$` + number (BR-LND-006); ages «только что», «N мин назад», «N ч назад», «N дн. назад»
  relative to the `now` of the data, never the visitor's clock (BR-LND-013, BR-LND-014); the Uzbek weekday and month
  names of the lock-screen date written out by hand.
- English place names follow one convention, the one of the reference data (fix of LB-LND-011).

### Brand

`frontend/landing/lib/brand.ts`. The constants shared with the Mini App (`name`, the site address, the support
contact, the optional Instagram address) move to `@homi/config` as `brand`, and `frontend/app/lib/brand` of WP-20
imports them from there, so there is one definition. Per-environment values come from the env keys of the field
table. A test fails when a string of `brand-words.json` (`@homi/i18n`, WP-20) appears in the rendered HTML of any
route or under `frontend/landing` outside `lib/brand.ts`.

The brand also holds `profiles`, the list of HOMI's own public profiles for `Organization.sameAs` (empty until the
product owner names them; an empty list writes no `sameAs`), and the structured data's `Organization.logo` is HOMI's
`logo-512.png` (legacy added its own for that purpose in landing release `1f7feec3b575`, `03b` LND-033, LND-035) (*added by the landing intake of 2026-12-03*).

Assets under `public/`: `logo.svg`, `logo-512.png`, `favicon.ico`, `favicon-32.png`, `favicon-48.png`, `favicon-96.png`,
`apple-touch-icon.png`, `icon-192.png`, `icon-512.png`, `og-{ru,uz,en}.jpg` — HOMI's, from the product owner. Every
page links the icons of 32, 48, 96 and 192 px (*since legacy landing release `65998117d6ec`, landing intake*). The QR code of the final block encodes
`https://t.me/<bot username>`; it is a static file per bot (`img/qr-<bot username>.svg`, produced once outside the
repository for the staging and the production bot) chosen by `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME`; a missing file
fails the build.

Demo assets, which legacy ships as files: the four post photos, the six owner and agent card photos, and the static
Tashkent map image. The pins of the data are positioned in per cent on **that** map image (1 800 × 1 125), so HOMI
needs an image of the same extent. These are images, not code; using them needs the product owner's permission
(they show third parties' flats). Until it is given, part B uses neutral placeholders for the photos; the map image
has no substitute and is requested first.

### Links into Telegram

`lib/links/telegram.ts`, used through `components/BotLink.tsx`:

| Link | Format | Rule |
| ---- | ------ | ---- |
| Bot buttons: hero, final block, dock, the radar «+» in the phone | `https://t.me/<bot>?start=s_web[_<tag>][--v<visit>]` | BR-LND-001: tag = the lower-cased `?s=`, else `?utm_source=`; every run of characters outside `[a-z0-9_-]` becomes `-`, leading and trailing `-` are trimmed, the rest is cut to 40 (`utm_source=chatgpt.com` → `s_web_chatgpt-com`; since legacy landing release `67b3942a8340`); an empty tag is no tag; at most 59 characters (LND-030) |
| Listing links in the live demo | the `link` of the data: `https://t.me/<bot>?startapp=l_<number>-web` | not tagged (BR-LND-017) |
| Showcase cards (LND-065) | the pin's `link`: `https://t.me/<bot>?startapp=l_<number>-web` | DEC-95; legacy links its listing page `obyavlenie/<id>/` (URL-063) |
| Showcase search and district links (LND-065) | `https://t.me/<bot>?startapp=` + `encodeLaunchFilter({ deal, city: "tashkent", district, rooms, priceMax, ownersOnly, source: "web" })` of `@homi/search` (WP-62) | DEC-95, DEV-067; legacy links its SEO area page with `?rooms=&max=&owners=1` (BR-LND-026, URL-064). The form is a real `<form>`; without JavaScript its submit goes to a route handler `app/api/showcase/route.ts` of the landing that answers `303` with the same link (*integrator's choice*) |
| QR | `https://t.me/<bot>` | no payload, as legacy. Flag `dev040AttributedQr` (DEV-040, off) would add `s_web_qr` |
| Support, Instagram, OpenStreetMap | plain links from the brand layer | Instagram is hidden when the brand has none |

- Visit id (BR-LND-002): ten characters of `[a-z0-9]` from `crypto.getRandomValues`, kept in `sessionStorage` under
  `homi-visit`, one per tab session; regenerated when invalid; a blocked storage gives a new id per page view.
- Payloads are built and validated when the link is rendered; nothing is cut silently (fix of item 4 of
  LB-LND-007). A missing bot username fails the build.
- The bot parses these payloads in WP-52 (handlers BOT-027, BOT-028, BOT-029 of `04`).
- The showcase's district links use the reference's canonical district codes (WP-62 P4). The legacy landing data
  also carries aliases such as `chilanzar` (the reference has `chilonzor`) and test codes such as `fixture_unknown`:
  this package decides whether an alias maps to a canonical code. `encodeLaunchFilter` throws on a value outside its
  grammar and on a parameter over 64 characters (WP-62 P3), so a code from runtime data is checked against the
  grammar before the call, and a throw never reaches a visitor.

### Data

`lib/landing-data.ts` (server only) calls `GET /api/v1/landing/live` and `GET /api/v1/landing/pins?deal=rent` (and
`deal=sale`) through `@homi/api-client` with `Accept-Language` of the page, validates the shape against the
generated types of `@homi/types`, and returns `{ data, source }` or `null`.

- The calls are made on the server and cached with the mechanism the caching docs describe for `cacheComponents`,
  with a lifetime of five minutes; the browser never calls the API (no CORS, WP-60).
- The numbers are in the server HTML: counters, the savings block, the first pushes, the count under the first
  button and the showcase's district counts are readable without JavaScript.
- `live.showcase.{rent,sale}` is a list of `{district_code, count}` (added on stubs by the landing intake); the
  showcase takes its twelve districts from its own list (the legacy order, names from the `dist.*` texts) and shows
  a count only for a code the list has. An empty list → names without numbers, as legacy without the block.
- `null` (the API answered `503`, timed out after 3 s, or the shape check failed): flag `dev039NoPlaceholderNumbers`
  off (legacy, LB-LND-006) → the legacy fallback values are shown — the hard-coded medians of the savings block and
  one example push; counters stay hidden. Flag on (DEV-039) → no numeric claim at all.
- `source = stub` → the demo marker next to each block fed by that answer.
- The owners' switch: `lib/landing-data.ts` also reads the public `GET /api/v1/reference` with the same cache and
  takes `owner_enabled` (WP-80, DEC-81). True → the header switch, the block «Хозяевам», the footer column and the
  owners' page are rendered; false, an error, a timeout or a shape error → none of them, and the owners' addresses
  answer the 404 page (DEC-121: a failed read hides the call rather than lead to a page that may be off;
  *integrator's choice*). A change of the switch reaches the landing within the five minutes of the cache (*added by the landing intake of 2026-12-03*).
- The sale pins are fetched when the visitor first chooses «Продажа» or the live map opens, or «Купить» in the
  showcase: a route handler `app/api/pins/route.ts` of the landing passes the request to the API on the server, with
  the same cache.

### Blocks

Each block is one component under `components/landing/`. "Server" means its text is in the server HTML.

| Block | Component | Content and rules |
| ----- | --------- | ----------------- |
| Header (LND-004, LND-070) | `Header`, `LanguageMenu`, `LangHint`, `OwnerTabs` | logo wordmark (brand), a globe button with the language code, `aria-label` of the pattern «RU — Язык: Русский», a `role=menu` with three `menuitemradio` «Русский», «Oʻzbekcha», «English»; outside click or Escape closes, Escape returns focus; under it on `/` the hint bar (LND-067, see "Routes"). While `owner_enabled` is true, next to the language button the switch «Снять · Сдать» (LND-070, BR-LND-030; `top.*` keys): a `nav` labelled «Снять или сдать» with two links, «Снять» → the landing of the page's language (`/`, `/uz/`, `/en/`) and «Сдать» → the owners' page of that language; the current one has `aria-current="page"` (on the landing «Снять», on the owners' page «Сдать»); the links are built on the server in the page's language, so nothing rewrites them in the browser (legacy's `landing.js` does) (*added by the landing intake of 2026-12-03*) |
| Hero (LND-005, LND-066) | `Hero`, `HeroCount` | seven example channel posts gather into one card; `h1` «Аренда и продажа квартир в Ташкенте» (`hero.kicker`, since `67b3942a8340`), slogan, lead, the CTA «Открыть в Telegram», caption; under the CTA «Бесплатно» and, with data, « · N новых квартир за сутки» (or «за неделю») by the counter rule of the final block (BR-LND-028, BR-LND-007), counting up over 1.2 s except under reduced motion. Server |
| Phone demo (LND-006) | `PhoneDemo` (lazy chunk) | a static replica of the Mini App: top bar «Аренда · Ташкент», tabs, chips, feed with the first card, favourites, radar, settings, tab bar, filter sheet, static map, lock-screen wall; `role=img` with a label; every control inert until the live phase |
| Steps (LND-007) | `Steps` | «Как приложение. Прямо в Telegram.» — three steps feed → filters → map; a progress bar on narrow screens. Server |
| Hints (LND-009, LND-010) | `DemoFinger`, `ScrollCue` | the demo finger on a five-second cycle, stops at the first touch; «Попробуйте сами»; «Листайте дальше» |
| Lock phase (LND-011) | `LockPhase`, `Push` | v1 only: up to four pushes from `latest`, oldest first, the first at 12 % of the phase and then every 17 %, removed when scrolling back (BR-LND-014) |
| Live map (LND-008) | `LiveMap`, `LiveFeed`, `LiveFilters`, `LiveRadarTile` | price pins on the static map; which pins show and the declutter (BR-LND-010); demo filters on rooms, price, district, owner (BR-LND-011); tones (BR-LND-012); card facts `<rooms> · <area> м² · <floor>/<total> эт.` (BR-LND-013); sheet footer «≈N в день» or a weekly number (BR-LND-015); radar tile (BR-LND-016); a listing tap opens its `link`, a tap on a display-only control opens nothing, a 5 px drag is not a click (BR-LND-017) |
| «Узнавайте первым» (LND-012) | `LiveSection` | a lock-screen phone with clock and date in Asia/Tashkent, pushes dripping one per second while at least 35 % visible, ages refreshed every 30 s, the counter; shown where the lock phase does not run. Without JavaScript one example push. Server |
| Owner and agent (LND-013) | `OwnerAgentSwitch` | the heading is a `role=switch` «Хозяин» ◐ «Риелтор»; three cards per side with evidence lines; the sets slide 200 ms out and 380 ms in, not at all under reduced motion; card facts re-rendered per language |
| Owners (LND-071) | `OwnersBlock` | only while `owner_enabled` is true, between the owner and agent switch and the savings block (DEC-121): the pill «Хозяевам» (`own.kicker`), `h2` «Сдаёте квартиру сами?», «Разместите её у нас бесплатно. Жильцы откликнутся в боте, а номер увидят только те, кому вы его дадите.» (`own.text`), the button «Сдать квартиру» → the owners' page of the language (`own.cta`), and two facts: «×11» with «во столько раз чаще в приложении звонят по квартирам хозяев, чем по квартирам риелторов» (`own.calls`) and «40%» with «Радаров аренды настроены «без риелторов»» (`own.radars`) — legacy's figures as fixed texts, DEC-124. Server (*added by the landing intake of 2026-12-03*) |
| Savings (LND-014) | `SavingsBlock` | BR-LND-008: `cheap = round to 10 (median × 0.8)`; yearly saving `(median − cheap) × 12`; defaults two rooms and `chilonzor`; room buttons 1, 2, 3; district buttons ordered by the sum of `n`, descending; a district without the chosen rooms selects the first entry. The weekly line when `bargains_week` ≥ 100 (BR-LND-009). Rent only. Server |
| Showcase (LND-065) | `Showcase`, `ShowcaseSearch`, `ShowcaseCards`, `ShowcaseDistricts`, `AboutLine` | after the dark scene. Above its heading the line `about.line` (LND-072): legacy's sentence «… — сервис поиска жилья: объявления об аренде и продаже из Telegram-каналов в одном месте, квартиры от хозяев — отдельно. На сайте, в Telegram-боте @… и в приложении.» with HOMI's name and bot from the brand layer, shown whatever the owners' switch (*added by the landing intake of 2026-12-03*). «Квартиры прямо сейчас», the lead with the day or week count (the counter rule; «N новых квартир за сутки — …»), «Снять / Купить» (`aria-pressed`) switching the cards, the district counts, the budget options and the link target (BR-LND-024). Search form: district (the twelve Tashkent districts), rooms 1 … 4, budget «до $N» — rent 300, 500, 700, 1 000, 1 500; sale 50 000, 80 000, 100 000, 150 000, 250 000 — and «только хозяева»; a submit opens the WP-62 link (BR-LND-026). At 760 px and below the form is a pill that opens a sheet with a history step, closed by Back, Escape, the cross and a tap on its backdrop, and when the viewport grows; focus moves into the sheet and back to the pill; the page does not scroll behind it (BR-LND-027). Cards: the ten freshest pins with a photo by `age_min`, price with «/мес» for rent, the facts line as the live map's, the district name (from the `dist.*` texts by code, else the pin's `district` name, else nothing — no `point`, BR-LND-025), «N ч назад» computed on the server at render time as `age_min` plus the minutes between the pins' `generated_at`
and the render (fix of LB-LND-018: legacy adds the minutes from `live.json`'s `now` to the visitor's clock; *integrator's
choice*), the tag «Ниже рынка» for the tone `good`, else «Хозяин» when `is_owner`, else none (BR-LND-025); scrolled by two buttons, disabled at either end (BR-LND-025). District links with «N квартир» (BR-LND-024); the row's heading link «Свежая аренда в Ташкенте» / «Свежая продажа в Ташкенте» opens the Mini App's feed of that deal in Tashkent (`f_<deal>-ctashkent-web`, DEC-95). The rent cards and the counts are in the server HTML (legacy loads them when the block is within two screens; HOMI's page has them from the server, see "Data"); the sale pins come through the `pins` route handler on the first «Купить»; no data → no cards, no numbers; the search and the districts still work. A client island for the switch, the sheet and the card row |
| FAQ (LND-015) | `Faq` | ten `<details>` in two columns, the first open (`faq.q0` … `faq.q9`; eight at the audit, two added in `67b3942a8340`); no `FAQPage` structured data. Legacy's «Вы видите мои данные?» (`faq.a8`) still says «Имя, телефон и контакты не храним», which its own privacy text no longer supports since `b1b9a919ecc4` (`03b` LND-003): the `homi` layer gives an answer that matches HOMI's privacy text, approved with it by WP-70 (*added by the landing intake*). Server |
| Final block (LND-016) | `FinalBlock` | «Бесплатно · N новых квартир за сутки» (or «за неделю»; BR-LND-007: `day` when ≥ 100, else `week` when ≥ 100, else no number; count-up 1.2 s), `h2` «Найдите квартиру сегодня», the CTA, the QR with «Откройте на телефоне» on desktop. Server |
| Footer (LND-017) | `Footer` | «© 2026 kvadro² [brand → HOMI]», language buttons with `aria-pressed`, links «Поддержка», «Instagram», «Конфиденциальность», «Карта: © OpenStreetMap»; the large wordmark, `aria-hidden`. Legacy's footer has, since `67b3942a8340`, link columns into its SEO pages and «О сервисе» (LND-018, LND-069): they come with the SEO pages in Wave 3, so the HOMI footer keeps the row of this table. The one exception is legacy's fifth column «Хозяевам» with «Сдать квартиру» (since `1f7feec3b575`; `foot.owners`, `foot.owners.list`): shown, with its link to the owners' page of the language, while `owner_enabled` is true (DEC-121) (*added by the landing intake of 2026-12-03*) |
| Floating QR (LND-019) | `FloatingQr` | only at `min-width: 1200px` with hover and a fine pointer, after the first scene; expands into the final block's QR panel when that block is more than half visible; «Скрыть QR-код» hides it for the page view (BR-LND-023) |
| Dock (LND-020) | `Dock` | a sticky bottom «Открыть в Telegram»; shown after the first-screen CTA has gone; hidden on the steps, while the phone fills the screen, and when the final block shows (BR-LND-022) |

### Display versions and motion

| Version | When | Behaviour |
| ------- | ---- | --------- |
| v1 (LND-022) | a mouse device, scroll timelines supported, motion allowed | scroll-driven scene with smoothing; the phone chrome collapses in the 42–58 % range; `?motion=raw` disables the smoothing |
| v2 (LND-023) | `?v=2`, or a coarse pointer without `?v=1` (BR-LND-018) | time-driven show: trigger at 60 % of the viewport, an intro of about 2.6 s, a scroll hold with a 5 s safety limit, never replays |
| Simple v2 | BR-LND-019: reduced motion, Android with at most 4 cores or 2 GB, viewport height under 500, no `Element.animate`, no IntersectionObserver, or an intro measured under about 30 fps; `?anim=on` or `?anim=off` forces it | no intro, plain reveal |
| Static (LND-024) | reduced motion, or no scroll timelines on a mouse device | every block visible, no animation; «Узнавайте первым» shown |

- The version class on `<html>` is set by an inline script before the first paint, without a hydration warning.
- Responsive rules of LND-025: the phone scales to the viewport, with a separate range for landscape phones; the
  language menu stays inside a 320 px viewport.
- Theme colour (LND-026, BR-LND-021): `#0e0e10` while the dark first scene is under the browser toolbar, `#ffffff`
  afterwards. The legacy landing has one theme; there is no light and dark variant to check.
- The map image is requested about 600 ms after `load`; the phone demo is a lazy chunk (fix of LB-LND-010).
- The dark scene's lag in v2 is measured from the block right after it, which is the showcase since
  `67b3942a8340`.
- Links have the soft underline of legacy since `65998117d6ec`: 1 px in the text colour at 30 %, offset `.24em`, the
  full colour on hover; the showcase's district links set only the underline on hover, keeping that thickness and
  colour.
- Lite rules: on `Save-Data` or a `2g` connection the photos of the hero posts are not requested.

### Head, robots, headers

| Item | Value |
| ---- | ----- |
| Title, description | catalogue keys of the legacy head (LND-033: `meta.title`, `meta.desc`), brand replaced; since `67b3942a8340` they say «Аренда и продажа квартир в Ташкенте — сервис поиска жилья» |
| Canonical | the page's own address without query; `/` is the ru page |
| `hreflang` | `ru`, `uz`, `en` and `x-default` = ru, on the landing and on the privacy pages |
| Open Graph, Twitter | `og:url`, title, description, `og:image` = `og-<locale>.jpg`, `og:locale` `ru_RU`, `uz_UZ`, `en_US`; `twitter:card summary_large_image` |
| Structured data | one `@graph` with `Organization` and `WebSite` on the landing; none on the privacy pages; serialised so that a `</script>` in a value is inert. `Organization.logo` is HOMI's `logo-512.png`; `Organization.sameAs` is `brand.profiles`, left out while it is empty (DEC-40; legacy lists its bot, Instagram, Crunchbase, LinkedIn, F6S, Wikidata and YouTube since `d82e3a08283c`) (*added by the landing intake of 2026-12-03*) |
| Manifest | one, in Russian, HOMI name and icons (legacy; LB-LND-014). Flag `dev042LocaleManifest` (DEV-042, off) |
| `robots.txt`, sitemap (LND-035) | production: allow all, sitemap with the three landing pages, the three privacy pages and, while `owner_enabled` is true, the three owners' pages. Any other `NEXT_PUBLIC_SITE_URL`: disallow all, and `noindex` in the head |

Security headers from `lib/security-headers.ts`, set in `next.config.ts` (fix of LB-LND-009: no hand-pinned hashes,
a narrow `img-src`):

```text
default-src 'self';
script-src 'self' 'unsafe-inline';            // 'unsafe-eval' only in development (DEC-08, ADR-0023)
style-src 'self' 'unsafe-inline';
img-src 'self' data: blob: https://<media host>;
font-src 'self' data:;
connect-src 'self' https://<PostHog host>;
worker-src 'self' blob:;  object-src 'none';  base-uri 'none';  form-action 'self' https://t.me;  frame-ancestors 'none'
```

(`https://t.me` in `form-action` because the showcase's search form without JavaScript posts to the landing's
`showcase` route handler, whose `303` leads to `t.me`, and browsers apply `form-action` to a form's redirect; *added by
the landing intake*), plus `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, and `report-uri` when `CSP_REPORT_URI` is
set (WP-70 decides the endpoint). The landing does not call the API from the browser, so the API host is not in
`connect-src`. `posthog-js` is bundled, so no script host is added.

### Analytics

`components/SiteAnalytics.tsx`, mounted once in the layout (LND-031): the visit id at once; PostHog imported and
started 1.5 s after `load`, never on `Save-Data` or `2g`, without cookies and without local persistence, with the
super-properties `site` (the site host), `visit` and `env`; nothing is loaded when the key is empty. Events keep the
legacy names (autocapture of clicks plus the page view). Option names are confirmed against the installed
`posthog-js` version, as WP-32 does for the Mini App.

### The owners' page

`app/[locale]/<owners' page>/page.tsx` (LND-068, DEC-121, DEV-070) (*added by the landing intake of 2026-12-03*). Legacy's page is rendered by its backend and
no copy of it is in the mirror or the documents (`03b` LND-068, Q-LND-012). Its content (DEC-121): step 1 asks the
developer for a copy of the production page in ru, uz and en (saved pages, or leave to open them read-only); with a
copy, the first PR describes the page here from it (its blocks, texts and links, brand words replaced) and the list
below is replaced by that description; without a copy by then, the text is HOMI's own as below. Either way the texts
are the `owners.*` keys of `messages/landing/{ru,uz,en}.json`, approved by the product owner in PR C, and state only
what the owner cabinet does as built (WP-80 … WP-89) and what the privacy text says (WP-70); a claim of legacy's page
that HOMI's cabinet does not make true is left out.

- Rendered while `owner_enabled` is true; otherwise `notFound()` gives the 404 page. One page per language at
  legacy's three addresses; the header (with «Сдать» current), the language menu and the footer of the landing; the
  language switch leads to the owners' page of the other language.
- Content, top to bottom: `h1` «Сдать квартиру» and a lead in the words of the block «Хозяевам» (free, seekers answer
  in the bot, the number goes only to those the owner gives it); three steps — open the cabinet in the Mini App, the
  place, questionnaire and photos, publish; the two contact modes «Через HOMI» and «Показывать номер» in one
  sentence each (DEC-72); «Отклики» arrive in the bot and the app; a link to the privacy page.
- The main button «Разместить квартиру» opens `https://t.me/<bot>?startapp=owner_new` (TMA-046: the payload is
  matched exactly, so it carries no source tag); a second link opens the bot with `?start=owner_new` (WP-88) for a
  visitor without the Mini App.
- `?s=` stays in the address, so the page view carries it (LND-031), and reaches no link; `?s=tenant` of the
  survey (WP-82) changes nothing on the page (legacy's meaning of it is unknown, Q-LND-012; *integrator's choice*).
- Head: the page's own title and description from the catalogue, canonical without query, `hreflang` ru, uz, en and
  `x-default` among the three addresses, `og:image` of the landing; no structured data.

### Privacy pages

`app/[locale]/privacy/page.tsx` (LND-003): title «Конфиденциальность — kvadro² [brand → HOMI]» / «Maxfiylik — …» /
«Privacy — …», the line «Обновлено <дата>», the sections «Сайт kvadro.app [site → homi.uz]», «Бот и приложение
kvadro² [brand → HOMI] в Telegram», «Как удалить свои данные», «Авторам объявлений», «Вопросы», and «← На главную».

- One page per language at the language's address; the language switch and the home link are navigations. On a new
  domain there is no legacy address to keep, so the one-address page with a script-chosen language (LB-LND-008,
  BR-LND-020) is not rebuilt; `/privacy.html` redirects.
- The contact is a plain link from the brand layer; nothing depends on a CDN rewriting an e-mail address
  (LB-LND-016, LND-039).
- The text is the legacy text adapted to what HOMI really does — the same adaptations as the bot text of WP-56
  (no support bot of its own, listings shown from another service and not stored, HOMI's own PostHog project, the
  real LLM vendor, a site without cookies that passes a visit number into the bot). The vendor is not fixed
  (DEC-55): the page takes its display name from the brand layer (`brand.llmVendor`, a build-time value that the
  production track changes together with `BRAND_LLM_VENDOR` of the bot text, WP-56) and prints the sentence that
  no language model is used while it is empty. The text is marked "pending legal review"; WP-70 delivers the final
  wording as the answer to Q-SEC-021, approved by the head of HOMITECH (DEC-141). The page and the bot text are changed together.
- Since the owner cabinet (DEC-69) the text has the owner paragraphs, the same facts as the bot text of WP-56: the
  owner's number is kept in plain text with his listing, to be shown to him and given to a seeker he answers or, in
  «Показывать номер» mode, to a seeker who taps (DEC-72); the photos are kept while the listing is shown or paused; the
  form until the owner deletes it, or 180 days after he last changed a draft; number, texts and photos are erased 90
  days after the listing left the feed for good (WP-84). «Отклики»: a request keeps the seeker's answers and his
  Telegram first name, which the owner sees; those texts are erased 90 days after the request closed, and the request
  with the listing or with either user (DEC-76, WP-85). One sentence names the relay: a request on a listing of another
  service is passed to that service with the first name and the answers only (DEC-71, WP-87). Erased cabinet data leaves
  the database backups after up to 21 days, deleted photos the media storage after up to 30 days and the edge cache
  after up to an hour, as the bot text says (WP-56). The paragraphs are final before the cabinet or the relay is
  switched on for real users (gate 1 of `25` §5, DEC-81); until then they are marked "pending legal review" with the
  rest (*added by the owner-cabinet plan*).
- Legacy's own text has, since landing release `b1b9a919ecc4` (dated «15 ноября 2026»), the owner who lists a flat
  himself (the number itself, the questionnaire and the photos are kept), «Отклики», «Имя бот не хранит» and the
  mark «Проверенный хозяин · номер подтверждён»; since `d9bbbc696337` the sentence that a user blocked in the support
  bot keeps only his Telegram ID with the block mark after deleting his data. HOMI's paragraphs above already state
  HOMI's facts; whether HOMI keeps a block mark after erasure is decided by WP-59 and WP-56 and written by WP-70
  (*added by the landing intake*).
- Since `1f7feec3b575` (dated «23 ноября 2026») legacy's text has the section «Реклама в Instagram и Facebook»
  (`03b` LND-003). This package does not write it: WP-63 adds HOMI's section, shown only while its switch is on
  (DEC-122, DEC-123) (*added by the landing intake of 2026-12-03*).

## Files

All paths under `frontend/`.

- `landing/next.config.ts`, `landing/proxy.ts`, `landing/package.json`, `landing/i18n/{routing,request,navigation}.ts`
- `landing/app/[locale]/{layout,page,not-found,error}.tsx`, `landing/app/[locale]/privacy/page.tsx`, the owners' page
  `landing/app/[locale]/<owners' page>/page.tsx`,
  `landing/app/{robots,sitemap,manifest}.ts`, `landing/app/api/{pins,showcase}/route.ts`; the template `app/layout.tsx`,
  `app/page.tsx` removed
- `landing/components/{RichText,BotLink,JsonLd,SiteAnalytics,DemoMarker}.tsx`
- `landing/components/landing/{Header,LanguageMenu,LangHint,Hero,HeroCount,PhoneDemo,Steps,DemoFinger,ScrollCue,LockPhase,Push,LiveMap,LiveFeed,LiveFilters,LiveRadarTile,LiveSection,OwnerAgentSwitch,OwnersBlock,OwnerTabs,AboutLine,SavingsBlock,Showcase,ShowcaseSearch,ShowcaseCards,ShowcaseDistricts,Faq,FinalBlock,Footer,FloatingQr,Dock}.tsx`
- `landing/lib/{brand,flags,locales,security-headers,landing-data}.ts`, `landing/lib/links/telegram.ts`,
  `landing/lib/analytics/{visit,posthog}.ts`, `landing/lib/landing/{format,pins,filters,savings,counter,showcase,langHint}.ts`,
  `landing/lib/motion/{capabilities,v1Scroll,v2Show,simple,themeColor}.ts`, `landing/lib/seo/metadata.ts`
- `landing/public/…` (brand and demo assets, QR files)
- `packages/i18n/messages/{landing,privacy}/{ru,uz,en}.json`, `packages/i18n/scripts/import-landing.mjs`
- `packages/config/src/brand.ts` (with `profiles`); `app/lib/brand/index.ts` (imports the shared constants)
- `landing/tests/*.test.ts(x)`, `landing/e2e/*.spec.ts`; the `landing` projects in `frontend/vitest.config.ts` and
  `frontend/playwright.config.ts`
- Shared file, separate small PR: `landing/.env.example` (adds `NEXT_PUBLIC_SITE_URL`, `API_URL`,
  `NEXT_PUBLIC_SUPPORT_USERNAME` and uncomments the two PostHog keys; the five existing keys keep their names) and
  the frontend key list of `docs/infrastructure/environments.md`

## Steps

Part A.

1. Read the Next.js files of the table, the next-intl routing documentation, the specifications of WP-20 (i18n
   package, tokens, demo marker, flags), WP-60 (data), WP-62 (the launch filter) and WP-52 (payloads). List the
   assets to ask for; send the request to the product owner. Ask the developer for a copy of legacy's owners' page
   in three languages (DEC-121, Q-LND-012): with one, describe the page in this specification in the first PR; without
   one, the PR says so and step 14 writes HOMI's own. Ask the product owner for HOMI's public profiles (`brand.profiles`) and for `logo-512.png` with the other assets.
2. Workspace wiring: `posthog-js` at the version WP-03 pinned and the `@homi/*` workspace packages in
   `landing/package.json` (`next-intl` is there since WP-03; the Composer package registry is not affected); the
   Vitest project; the Playwright projects `landing-desktop` and `landing-phone` that WP-03 declared empty — set
   `landing-desktop` to 1 366 × 860 (WP-03 wrote 1440 × 900) and add a `webServer` entry that builds and starts
   `landing` on port 3000, because WP-03 starts only `app`; `lib/flags.ts` with the three flags (four before DEC-96).
3. Routes and `proxy.ts`: the table of addresses, the language order, the redirects, the 404 page, the hint bar;
   unit tests of the language resolver and of `langHint.ts`; `e2e/routing.spec.ts`.
4. Catalogues: the importer, the landing and privacy messages, the brand overrides; `RichText`; `format.ts` with
   its tests; the brand-word test.
5. `@homi/config` brand constants; `lib/brand.ts`; `lib/links/telegram.ts`, `BotLink`, the visit id; tests of every
   payload rule.
6. Head: metadata builder, structured data, icons, manifest, Open Graph images, `robots.ts`, `sitemap.ts`; tests.
7. Security headers; the header test; a Playwright run that fails on any CSP violation. Record the decision on
   DEC-08 in the PR.
8. `landing-data.ts` with validation, cache, fallback, demo marker; tests on synthetic fixtures.
9. Frame: `Header`, `LanguageMenu`, `LangHint`, `FinalBlock`, `Footer`, `FloatingQr`, `Dock`, and the hero texts with `HeroCount`, without
   motion; `e2e/landing-language.spec.ts`. `make ci-frontend`; PR A; deploy; check on staging and production.

Part B.

10. Display versions: the inline switch, capabilities, v1, v2, simple, static, theme colour; tests.
11. `Hero` with the posts scene, `PhoneDemo`, `Steps`, hints, `LockPhase`.
12. Live map: `pins.ts`, `filters.ts`, the four components, the sale request; tests. PR B; deploy.

Part C.

13. `LiveSection`, `OwnerAgentSwitch`, `OwnersBlock` (behind `owner_enabled`), `AboutLine`, `SavingsBlock` (`savings.ts`, `counter.ts`), the showcase (`showcase.ts`, its
    four components, the `showcase` route handler; WP-62's encoder), `Faq`.
14. Privacy pages in three languages; the owners' page (DEC-121, DEV-070: from legacy's copy if step 1 got one, else
    HOMI's own) with its texts in three languages,
    and, in the same step so that no link ever leads to a missing page (LB-LND-020), the three links to it behind
    `owner_enabled`: `OwnerTabs` in the header, the button of `OwnersBlock` (built in step 13 without its link until
    then, *integrator's choice*) and the footer column «Хозяевам»; the sitemap entries.
15. `SiteAnalytics`; a Playwright test that no request leaves for PostHog without a key and that no cookie is set.
16. The scenario suite: the 47 parity scenarios of `03b` §1.6 as Playwright cases on the stub driver, each mapped to
    its expected result or to the defect fix that changes it; Lighthouse on staging.
17. `make ci-frontend`; PR C; deploy; the checklist with screenshots; the reviewer signs.

## Behaviour to reproduce

### LND items

| # | Item | Id | In this package |
| - | ---- | -- | --------------- |
| 1 | Landing, ru | LND-001 | in — steps 3, 9 |
| 2 | Landing, uz and en | LND-002 | in — step 3 |
| 3 | Privacy policy | LND-003 | in — step 14 |
| 4 | Header: logo and language menu | LND-004 | in — step 9 |
| 5 | First scene: posts become one card | LND-005 | in — step 11 |
| 6 | Phone with the Mini App demo | LND-006 | in — step 11 |
| 7 | «Как приложение. Прямо в Telegram.» steps | LND-007 | in — step 11 |
| 8 | Live price map in the phone | LND-008 | in — step 12 |
| 9 | Demo finger and tap cursor | LND-009 | in — step 11 |
| 10 | «Попробуйте сами» hint and «Листайте дальше» cue | LND-010 | in — step 11 |
| 11 | Lock-screen phase (v1) | LND-011 | in — step 11 |
| 12 | «Узнавайте первым» section | LND-012 | in — step 13 |
| 13 | «Хозяин ◐ Риелтор» switch | LND-013 | in — step 13 |
| 14 | Savings block | LND-014 | in — step 13 |
| 15 | FAQ | LND-015 | in — step 13 |
| 16 | Final block | LND-016 | in — step 9 |
| 17 | Footer row | LND-017 | in — step 9 |
| 18 | Footer SEO link blocks | LND-018 | partly: the column «Хозяевам» in step 14, behind `owner_enabled` (DEC-121); the SEO columns are out, the pages they link to are Wave 3 |
| 19 | Floating QR | LND-019 | in — step 9 |
| 20 | Dock | LND-020 | in — step 9 |
| 21 | Display versions v1 / v2 | LND-021 | in — step 10 |
| 22 | v1 scroll-driven scene | LND-022 | in — step 10 |
| 23 | v2 time-driven show and simple version | LND-023 | in — step 10 |
| 24 | Static layout | LND-024 | in — step 10 |
| 25 | Responsive behaviour | LND-025 | in — step 10 |
| 26 | Browser theme colour | LND-026 | in — step 10 |
| 27 | Language selection and switching | LND-027 | in — step 3 |
| 28 | Client-side texts, plurals and numbers | LND-028 | in — step 4 (rendered on the server) |
| 29 | Server-side localisation of `/uz/` and `/en/` | LND-029 | in — step 3 (one locale route) |
| 30 | Links into the bot with source tag and visit id | LND-030 | in — step 5 |
| 31 | Analytics without cookies | LND-031 | in — step 15 |
| 32 | Landing data loading | LND-032 | in — step 8 |
| 33 | Head metadata and structured data | LND-033 | in — step 6 |
| 34 | CSP, inline-script hashes, version stamps | LND-034 | in — step 7 (policy rebuilt; build hashes replace the stamps) |
| 35 | `robots.txt`, manifest, icons, og images | LND-035 | in — step 6 |
| 36 | Files generated outside the repository | LND-036 | replaced: the data comes from WP-60, the phone styles and texts from the shared packages |
| 37 | Debug and benchmark query parameters | LND-037 | partly: `?v=`, `?anim=`, `?motion=` in step 10; the debug overlays are not rebuilt |
| 38 | Landing HTTP routing | LND-038 | in — step 3 |
| 39 | Cloudflare e-mail obfuscation | LND-039 | not applicable: plain contact link |
| 40 | SEO pages, their shared parts and backend needs (25 items) | LND-040 … LND-064 | out: SEO, Wave 3 |
| 41 | Showcase «Квартиры прямо сейчас» | LND-065 | in — step 13 (DEC-95: links into the Mini App) |
| 42 | Count under the first button | LND-066 | in — step 9 |
| 43 | Language hint bar | LND-067 | in — steps 3, 9 (DEC-96) |
| 44 | Owners' page «Сдать квартиру» | LND-068 | in — steps 1, 14, behind `owner_enabled`: from a copy of legacy's page, else HOMI's own (DEC-121, DEV-070) |
| 45 | «О сервисе» `o-servise/` | LND-069 | out: a backend page linked from the footer columns, Wave 3 with LND-018 |
| 46 | Header switch «Снять · Сдать» | LND-070 | in — step 14, behind `owner_enabled` (DEC-121) |
| 47 | Block «Хозяевам» | LND-071 | in — steps 13 and 14, behind `owner_enabled`, legacy's figures (DEC-121, DEC-124) |
| 48 | Line «… — сервис поиска жилья …» above the showcase | LND-072 | in — step 13, HOMI's name and bot |

Totals: 47 landing items — 43 in, 2 partly (LND-018, LND-037), 1 out (LND-069), 1 not applicable (LND-039), with
LND-036 counted as in through its replacements; 25 SEO items out (*the landing intake added LND-065 … LND-069, the
landing intake of 2026-12-03 LND-070 … LND-072*).

### Defects

| # | Defect | Id | What is done |
| - | ------ | -- | ------------ |
| 1 | Relative addresses break after a language switch | LB-LND-001 | fixed: root-relative addresses, the switch is a navigation |
| 2 | `/` is translated in the browser | LB-LND-002 | the language of `/` is resolved before rendering; `?lang=` and a stored choice end in a redirect; the browser languages only show the hint bar, as legacy since `d9bbbc696337` (DEC-96, DEV-038 without a flag) |
| 3 | `/uz/` and `/en/` made by text substitution | LB-LND-003 | fixed: one locale route |
| 4 | Point medians listed as districts | LB-LND-004 | fixed in WP-60; a test here proves no `pt:` code can be rendered |
| 5 | Data versioning does not match reality | LB-LND-005 | fixed: no constant version key; `generated_at` of WP-60 |
| 6 | Hard-coded numbers shown as live | LB-LND-006 | legacy kept as the fallback; "no placeholder numbers" is DEV-039, flag off |
| 7 | Attribution gaps | LB-LND-007 | silent truncation fixed by validation; the QR payload is DEV-040, flag off |
| 8 | Privacy page: one address, language by script | LB-LND-008 | pages per language (no legacy address to keep on `homi.uz`) |
| 9 | CSP with hand-pinned hashes, wide `img-src` | LB-LND-009 | fixed: policy from one builder, narrow `img-src` |
| 10 | Monolithic, unminified assets | LB-LND-010 | fixed: build output, lazy phone chunk |
| 11 | Inconsistent English place names | LB-LND-011 | fixed: one convention |
| 12 | Unsigned photo copies kept without end | LB-LND-012 | fixed in WP-60: proxy with a one-day cache |
| 13 | Unknown paths answer JSON | LB-LND-013 | fixed: HTML 404 |
| 14 | Manifest in Russian only | LB-LND-014 | legacy kept; per-language manifest is DEV-042, flag off |
| 15 | Debug switches public | LB-LND-015 | the overlays are not rebuilt; the display switches stay |
| 16 | Dependence on a CDN e-mail rewrite | LB-LND-016 | fixed by construction: plain link |
| 17 | Showcase cards: four and more rooms read «4‑комн.»; data written into `innerHTML` | LB-LND-017 | `innerHTML`: fixed by construction (components set text and attributes; photo addresses come from WP-60 on the media host). The four-room label for five and more: legacy kept, as on the live map (BR-LND-013); whether such flats occur is Q-LND-013 (*integrator's choice*) |
| 18 | Showcase ages mix two files and the visitor's clock | LB-LND-018 | fixed: one clock, the server's at render time, against the pins' `generated_at` (see the showcase row) |
| 19 | The hint bar's links lose the source tag | LB-LND-019 | fixed: the links keep the query without `lang` |
| 20 | The call to owners leads to a page that may not exist | LB-LND-020 | fixed: the three links and the owners' page exist together and only while `owner_enabled` is true (DEC-121, DEV-070) (*added by the landing intake of 2026-12-03*) |

### Scenarios

The 47 parity scenarios of `03b` §1.6 are the scenario list (40 at the audit; seven added by legacy landing releases
`67b3942a8340` and `d9bbbc696337`); each is a Playwright case and a checklist line.

| Group | Scenarios | Expected |
| ----- | --------- | -------- |
| Full scene | `{ru,uz,en}-desktop`, `{ru,uz,en}-phone-v1`, `{ru,uz,en}-desktop-live` | the scene at each step label; the same screens and first card in the phone |
| v2 | `ru-phone-v2-hero`, `ru-desktop-v2-hero` | the timed show runs once |
| Live demo | `live-phone-v1`, `deal-sale`, `deal-sale-phone-v1`, `sheet-filters`, `sheet-toggles`, `sheet-sale`, `pin-card`, `pin-other`, `sub-switch` | pins, footer numbers and the radar line as computed from the fixture; a pin card opens its `link` |
| Blocks | `owner-agent`, `qr-close` | the switch changes sets and lead; the QR stays hidden after closing |
| Showcase | `vit-sale`, `vit-sale-uz-phone`, `vit-search`, `vit-sheet-phone` | «Купить» swaps the cards, counts and budgets, the row scrolls by its buttons; the search with district `yunusobod`, two rooms, up to $700 and «только хозяева» opens the WP-62 link `f_rent-ctashkent-dyunusobod-r2-m700-o-web` (legacy: `/arenda/tashkent/yunusobod/?rooms=2&max=700&owners=1`); on a phone the pill opens the sheet and Back closes it |
| Static | `{ru,uz,en}-desktop-static`, `{ru,uz,en}-phone-static` | every block visible, no animation |
| Language | `browser-uz`, `browser-en`, `browser-en-phone`, `browser-kk`, `browser-en-menu-uz`, `query-lang-en`, `stored-lang-uz`, `menu-lang-uz`, `menu-lang-en-from-uz` | the final language and address of BR-LND-004 and BR-LND-005: a browser in uz or en stays on the ru `/` with the hint bar (also on a phone), `kk` without it, a menu choice of uz opens `/uz/` without it; after a switch every image and link answers `200` |
| Attribution | `source-tag` (`/?s=Insta_1`), `source-tag-chatgpt` (`/?utm_source=chatgpt.com`) | every bot button carries `s_web_insta_1--v<visit>`, or `s_web_chatgpt-com--v<visit>` |
| Privacy | `privacy-ru`, `privacy-uz`, `privacy-en-browser`, `privacy-stored-uz` | the page of the address or of `?lang=`: a browser in English on the ru page stays on the ru page (legacy since `d9bbbc696337` no longer follows the browser language there); `?lang=uz` on the ru page redirects to `/uz/privacy/`; a stored choice of uz on the ru page redirects there too, as on `/` |

Edge cases: fewer than four `latest` items → as many pushes; `medians` empty → no district row; a pin photo that
answers `404` → the card hides the image; a pin without `link` → the bot link; `is_owner: null` → kept by "без
риелторов", dropped by "только хозяева"; rooms of five and more use the four-room title; storage blocked → the
choice is not remembered and nothing throws; a background tab during the intro or the QR morph ends in a consistent
state; `?lang=xx` is ignored; the showcase without pins of a deal shows no cards and keeps its search and districts;
a pin without a photo is not a showcase card; a pin with `floor: null` drops the floor from its facts line; without
JavaScript the search form still reaches the Mini App through the route handler (legacy's form then sends `?d=` to
`arenda/tashkent/` whatever the page's language, `03b` LND-065).

## Tests

| # | Layer | Test | Cases |
| - | ----- | ---- | ----- |
| 1 | Unit (Vitest) | language resolver, `langHint.ts` | the three steps of BR-LND-004; unknown `?lang`; the hint bar for the browser lists with uz, en, `kk`, `ky`, `tg`, `tk`, `be` (`en` only without the others), not with a stored choice or `?lang=`, hidden after a menu choice; its links keep `?s=` and `utm_source` and drop `lang` (LB-LND-019) |
| 2 | Unit | `format.ts` | plurals 1, 2, 5, 21 in ru; en two forms; uz one; number grouping per locale; ages from the data `now`; the non-breaking hyphen of «2‑комн.»; Uzbek date names |
| 3 | Unit | `telegram.ts`, `visit.ts` | `?s=Insta_1`, `?utm_source=tg`, `?utm_source=chatgpt.com` → `chatgpt-com`, `?s=..a..` → `a`, a tag of only invalid characters → no tag, 40-character tag, the 59-character bound, visit format, `startapp` links untouched, the showcase links through WP-62's encoder, missing username throws |
| 4 | Unit | `savings.ts`, `counter.ts` | median 600 → cheap 480, «$1 440»; district order; missing rooms → first entry; `day` 120; `day` 80 and `week` 450; both small → hidden |
| 5 | Unit | `pins.ts`, `filters.ts` | the demo filter semantics; declutter leaves no overlap in the fixtures; owner tri-state |
| 5a | Unit | `showcase.ts` | the ten freshest pins with a photo; ages from the pins' `generated_at` and the render time (LB-LND-018); budgets per deal; the district counts by code with an empty list; the facts line without a floor |
| 6 | Unit | `landing-data.ts` | valid answers; `503`; timeout; a shape error; `source = stub` sets the marker; a `pt:` code never reaches the savings rows; `owner_enabled` true, false, and a failed `GET /reference` read as false (*added by the landing intake of 2026-12-03*) |
| 7 | Unit | metadata, structured data, security headers | canonical without query; four `hreflang` links; `og:image` per locale; an injected `</script>` is inert; exactly one policy string per environment; `Organization.logo` is HOMI's; no `sameAs` with `brand.profiles` empty, the list with two profiles (*added by the landing intake of 2026-12-03*) |
| 8 | Component (Testing Library) | `LanguageMenu`, `LangHint`, `OwnerTabs`, `OwnerAgentSwitch`, `OwnersBlock`, `Showcase`, `Faq`, `SavingsBlock`, `FloatingQr` | roles, keyboard, `aria` states, reduced motion; the showcase sheet's focus and history step |
| 9 | Static | brand-word test over the built HTML of every route; catalogue key parity across ru, uz, en | |
| 10 | End to end (Playwright, stub driver, projects 1 366 × 860 and 390 × 844) | `routing`, `landing-language`, `landing-versions`, `landing-hero`, `landing-live-map`, `landing-sections`, `landing-showcase`, `landing-owners`, `privacy`, `analytics`, `csp` | the 47 scenarios; `landing-owners`: with the stub's `owner_enabled` true the switch, the block and the footer column lead to the owners' page of each language, whose button carries `startapp=owner_new`; with it false none of them is in the page and the three addresses answer `404` (*added by the landing intake of 2026-12-03*); zero CSP violations with analytics on; no cookie set; no request to PostHog without a key; the API down → the page still answers `200` |
| 11 | Performance | Lighthouse on staging | LCP ≤ 2.5 s and CLS ≤ 0.1 on a mobile profile for `/` (budget owned by WP-70) |

## Acceptance checklist

Run in ru, uz and en, at 1 366 × 860 and 390 × 844, on staging and on production; screenshots in the PR.

- [ ] `/`, `/uz/`, `/en/` open the landing in their language; `/uz` redirects to `/uz/`; an unknown path shows the
      HTML 404 in the language of its prefix.
- [ ] A browser set to Uzbek or English stays on the Russian `/` and sees the hint bar «Oʻzbek tilida ochish · Open in
      English»; a browser in Kazakh does not; `/?lang=en` lands on `/en/`; a stored choice opens its page; a choice in
      the menu hides the bar.
- [ ] The language menu and the footer buttons switch the language by navigation; afterwards every image and link
      on the page works.
- [ ] Header: logo, language button with code, menu with three languages, closes on Escape and outside click.
- [ ] Hero: the posts gather into one card; heading, slogan, lead, the CTA and caption are in the page's language;
      «Бесплатно · N новых квартир за сутки» under the CTA when the data has 100 or more.
- [ ] The phone shows the Mini App replica; the three steps follow the scene; the finger hint stops on touch.
- [ ] v1 on a mouse device, v2 on a touch device, the simple version on a weak device, the static layout under
      reduced motion — each behaves as the table says and is chosen without a flash.
- [ ] The lock phase shows up to four pushes built from live data; scrolling back removes them.
- [ ] The live map shows price pins; the filters change the pin set and the footer number; «Продажа» loads the sale
      pins; a pin card opens the listing in HOMI's Mini App.
- [ ] «Узнавайте первым» shows the lock-screen phone with Tashkent time and dripping pushes, and the counter by the
      100 rule.
- [ ] The owner and agent switch changes the three cards and the lead.
- [ ] The savings block computes the yearly saving for the chosen rooms and district; the weekly line appears only
      with at least 100.
- [ ] The showcase shows ten fresh listings with photos, «Снять / Купить» swaps cards, counts and budgets, a card
      opens the listing in HOMI's Mini App, and the search and every district link open the Mini App's feed with that
      search (WP-62); on a phone the search is a sheet that Back closes.
- [ ] The FAQ has ten questions, the first open.
- [ ] The final block shows the counter line, the heading, the CTA and, on desktop, the QR; the QR opens HOMI's bot.
- [ ] The floating QR appears on wide screens after the first scene, morphs into the final block, and stays closed
      after «Скрыть QR-код».
- [ ] The dock appears and hides as the rules say.
- [ ] Every bot button opens HOMI's bot with `s_web`, the tag of `?s=` and the visit id; the bot answers with its
      welcome (WP-52).
- [ ] The footer shows HOMI's copyright, the language buttons, support, privacy and the OpenStreetMap credit.
- [ ] The privacy page exists in three languages, names HOMI, and its language buttons navigate.
- [ ] No page contains a brand word, handle or host of the legacy product.
- [ ] Locally, with the landing features on `stub`, the demo marker is visible next to the live blocks; on staging
      and production (`legacy`) it is not.
- [ ] With the API stopped on staging the landing still loads, without live numbers or with the fallback.
- [ ] Head: title, description, canonical, `hreflang`, Open Graph image per language; the manifest and icons load.
- [ ] No cookie is set; no CSP violation appears in the console; PostHog receives the page view with `site`,
      `visit`, `env` in HOMI's project.
- [ ] Staging is `noindex`; production serves `robots.txt` and the sitemap of six pages, nine with the owners' page.
- [ ] With the owner cabinet on: the header switch «Снять · Сдать», the block «Хозяевам» with «×11» and «40%», and
      the footer column «Хозяевам» lead to the owners' page of the page's language; the owners' page (from legacy's copy or HOMI's own) exists in
      three languages at legacy's addresses, keeps `?s=tenant`, its button opens the owner form in the Mini App, and
      «Отправить хозяину» of the Mini App's survey opens it (DEC-121).
- [ ] With the owner cabinet off: none of the three links is in the page and the owners' addresses answer the 404
      page (DEC-121).
- [ ] The line «HOMI — сервис поиска жилья …» above the showcase names HOMI's bot; the structured data has HOMI's
      logo and `sameAs` only with HOMI's profiles (*added by the landing intake of 2026-12-03*).
- [ ] The 47 scenario cases, the unit and component tests and `make ci-frontend` are green.

## Handoff

### Build A1 (Codex, 2026-12-16)

#### Changed files

- `frontend/packages/config/src/brand.ts` — shared HOMI name, canonical site, Instagram and typed profiles.
- `frontend/packages/config/src/index.ts` — public export for the shared brand.
- `frontend/app/lib/brand/index.ts` — use the shared name and Instagram value in the Mini App.
- `frontend/packages/i18n/scripts/import-landing.mjs` — validate and convert the copied landing dictionary, write the catalogue and inventories, report each changed value.
- `frontend/packages/i18n/tests/fixtures/landing-i18n.sample.js` — synthetic import copy and rejection samples.
- `frontend/packages/i18n/tests/import-landing.test.ts` — exercise the CLI and D7 conversions and rejection rules.
- `frontend/packages/i18n/src/landing-messages.ts` — merge the generated locale with the landing's HOMI overrides.
- `frontend/packages/i18n/src/index.ts` — export `getLandingMessages` and `LandingMessages`.
- `frontend/packages/i18n/messages/homi-landing/ru.json` — Russian demo label and hint.
- `frontend/packages/i18n/messages/homi-landing/uz.json` — Uzbek demo label and hint.
- `frontend/packages/i18n/messages/homi-landing/en.json` — English demo label and hint.
- `frontend/packages/i18n/tests/landing-catalogue.test.ts` — test key parity, scan every message value for legacy branding and check the Mini App owner tree.
- `frontend/landing/lib/brand.ts` — resolve and validate the environment's public brand.
- `frontend/landing/lib/flags.ts` — define the three development switches with off defaults.
- `frontend/landing/lib/analytics/visit.ts` — generate and reuse a visit ID with a per-page fallback for blocked storage.
- `frontend/landing/lib/links/telegram.ts` — build bot, QR and showcase links and validate listing links for passthrough.
- `frontend/landing/lib/landing/format.ts` — number and USD formatting, age units against a supplied clock and the Tashkent date.
- `frontend/landing/lib/landing/districts.ts` — Tashkent showcase order and canonical district lookup.
- `frontend/landing/lib/landing-data.ts` — read and validate live, pins and owner-switch responses on the server.
- `frontend/landing/components/RichText.tsx` — render catalogue emphasis and line breaks as React elements.
- `frontend/landing/components/BotLink.tsx` — render an attributed bot link and add its visit after mount.
- `frontend/landing/components/DemoMarker.tsx` — render the localized marker beside stub data.
- `frontend/landing/tests/brand.test.ts` — check shared defaults, environment overrides and username validation.
- `frontend/landing/tests/districts.test.ts` — check district order, the alias and excluded codes.
- `frontend/landing/tests/telegram.test.ts` — test attribution, listing passthrough, QR defaults and the guarded showcase encoder.
- `frontend/landing/tests/visit.test.ts` — test crypto, stored ID reuse, regeneration and blocked storage.
- `frontend/landing/tests/BotLink.test.tsx` — check the server and first client href and the href after mount.
- `frontend/landing/tests/RichText.test.tsx` — check rendered elements and text interpolation.
- `frontend/landing/tests/DemoMarker.test.tsx` — check SSR markup, the hint and visibility by source.
- `frontend/landing/tests/format.test.ts` — check number grouping, USD, age thresholds, Uzbek dates, the room-label hyphen and the imported ICU plurals.
- `frontend/landing/tests/fixtures/landing-data.ts` — synthetic, contract-shaped responses with nullable floors, an alias and a point median.
- `frontend/landing/tests/landing-data.test.ts` — mocked fetch coverage for both endpoints and the owner switch.
- `frontend/landing/README.md` — document the A1 layout and import command.
- `docs/migration/wave-1/WP-61-landing-pages.md` — record the A1 implementation and pending checks.

#### Decisions and coverage

| Decision | Implementation | Unit coverage |
| --- | --- | --- |
| D3 | Existing workspace links in `frontend/landing/package.json:14` and next-intl pin at `:21`. A1 uses the installed packages, including the API client at `frontend/landing/lib/landing-data.ts:3` and next-intl at `frontend/landing/components/RichText.tsx:1`. | `landing-data.test.ts:37` exercises the typed client, `telegram.test.ts:54` exercises the shared search encoder and `RichText.test.tsx:9` exercises next-intl. |
| D5 | Empty typed profiles in `frontend/packages/config/src/brand.ts:7`. Environment resolution in `frontend/landing/lib/brand.ts:14`. | `frontend/landing/tests/brand.test.ts:16` checks profiles and defaults. |
| D7 | `frontend/packages/i18n/scripts/import-landing.mjs:21` parses JSON only. Entity and tag handling starts at `:31`, plural conversion at `:71`, nested paths at `:86` and reporting at `:157`. `frontend/landing/components/RichText.tsx:3` maps the two rich tags. | `frontend/packages/i18n/tests/import-landing.test.ts:14` covers the importer, including plain text preservation and the CLI. `frontend/landing/tests/RichText.test.tsx:9` checks the DOM output. |
| D8 | `frontend/packages/i18n/src/landing-messages.ts:21` merges each locale's generated and override layers. `frontend/packages/i18n/src/index.ts:9` exports the landing API. | `frontend/packages/i18n/tests/landing-catalogue.test.ts:16` checks parity, brand patterns, the demo override and Mini App isolation. `frontend/landing/tests/format.test.ts:46` checks generated messages through next-intl. |
| D9 | `frontend/landing/lib/links/telegram.ts:12` reads attribution, checks the nine-digit rule and bounds the payload. `frontend/landing/lib/analytics/visit.ts:26` supplies the visit and `frontend/landing/components/BotLink.tsx:13` adds it after mount. | `frontend/landing/tests/telegram.test.ts:12`, `visit.test.ts:16`, `BotLink.test.tsx:13` and the missing-username cases in `brand.test.ts:39`. |
| D10 | `frontend/landing/lib/links/telegram.ts:41` canonicalizes the district and guards the shared encoder call. | `frontend/landing/tests/telegram.test.ts:54` covers the expected payloads, the length bound, invalid input and encoder failure. |
| D11 | `frontend/landing/lib/landing/districts.ts:2` takes the order from the landing audit's Tashkent district links and the spellings from the stub reference. `frontend/landing/lib/landing-data.ts:131` normalizes card districts and filters counts and medians. Unknown card codes become null on the district object so the name remains available. | `frontend/landing/tests/districts.test.ts:5`, `landing-data.test.ts:37`, `:58` and `:74`, and `telegram.test.ts:54`. |
| D12 | `frontend/landing/lib/landing-data.ts:146` selects the API URL, sets the locale and aborts after three seconds. Shape checks at `:80` and `:123` gate the public reads at `:170` and `:188`. The source feeds `frontend/landing/components/DemoMarker.tsx:5`. | `frontend/landing/tests/landing-data.test.ts:36` exercises valid answers, source metadata, nullable floors, 503, shape errors and the abort. `frontend/landing/tests/DemoMarker.test.tsx:21` covers marker rendering. |
| D13 | `frontend/landing/lib/landing-data.ts:203` reads the public reference's boolean owner switch and returns false for failed or malformed responses. | `frontend/landing/tests/landing-data.test.ts:118` covers true, false, malformed data and a failed reference request. |

#### Installed rich-text behavior

The local `frontend/landing/node_modules/next-intl/dist/esm/development/index.react-client.js:1` delegates to
`use-intl`. The installed `frontend/node_modules/.pnpm/use-intl@4.15.1_@types+react@19.3.3_react@19.3.1/node_modules/use-intl/dist/esm/development/initializeConfig-Ii9ZQd7L.js:167`
assigns `t.rich` to its base translator. Its `format-message/index.js:1` imports `intl-messageformat`, whose
`frontend/node_modules/.pnpm/intl-messageformat@12.1.5/node_modules/intl-messageformat/index.js:120` invokes
the React renderer for a tag node. In
`frontend/node_modules/.pnpm/@formatjs+icu-messageformat-parser@3.5.23/node_modules/@formatjs/icu-messageformat-parser/index.js:1546`,
`<br/>` parses as a literal string. The paired `<br></br>` parses as a tag node, so the importer emits that form.

#### Lead checks

- Real importer run — **not run**. The lead's scratch copy of release `d82e3a08283c` is required. Generate the
  landing JSON before running the full suite or build. The generated modules are static imports of `@homi/i18n`.
- Brand-word check — **not run**. Expect matches after the real import until the lead adds the three sets of HOMI
  value overrides. Verify the generated `count.what` and `rooms.short` assertions against the real release.
- `pnpm --filter @homi/i18n test`, `pnpm --filter landing test`, lint, typecheck and `make ci-frontend` —
  **not run** under the delegated execution rules. The importer and API paths were traced by reading their sources,
  installed packages and contract fixtures.
- `rg -n 'dangerouslySetInnerHTML|\.innerHTML' frontend/landing/{app,components,lib,tests}` — exit 1, no matches.
- A2 needs to call `getLandingBrand()` while the landing builds so a missing or invalid username fails the build.
  A2 also owns the cached reads, routes and page-level checks. Confirm locale-specific age key wiring when rendering
  the age units from `formatAge`.

#### Round 2

- `frontend/packages/i18n/messages/homi-landing/{ru,uz,en}.json` adds nine brand overrides per locale from release
  `d82e3a08283c`, using HOMI and `@{bot}`.
- `frontend/packages/i18n/tests/landing-catalogue.test.ts` checks override keys, ICU arguments and the same two bot
  keys in every locale. `demo.label` and `demo.hint` are the two hand-written additions.
- `frontend/landing/tests/brand-words.test.ts` scans landing source and asset files for legacy brand patterns.
- `frontend/landing/components/RichText.tsx` defaults the ICU `bot` argument to an empty string.
  `frontend/landing/tests/RichText.test.tsx` renders `about.line` from the merged catalogue with a bot username.
  A2 passes `getLandingBrand().botUsername` as `values.bot` to `RichText` for `about.line` and as the `bot`
  argument when translating `faq.a0`.
- `frontend/landing/lib/landing/format.ts` emits an unpadded Uzbek day. `frontend/landing/tests/format.test.ts`
  covers 1 January, 13 October and 10 October.
- Lead checks from `frontend/`: `pnpm --filter @homi/i18n test`, `pnpm --filter landing test`,
  `pnpm --filter @homi/config test` and `pnpm --filter app test`, followed by `make ci-frontend` from the root.
  **Not run** in this round. The lead owns verification.

#### Fix round

- **F1** — `frontend/landing/lib/links/telegram.ts:35` builds a listing URL from the configured bot and a positive
  safe integer. `frontend/landing/lib/landing-data.ts:139` drops the API link from the card and
  `frontend/landing/README.md:9` documents the fallback. `frontend/landing/tests/telegram.test.ts:45` covers valid
  and invalid numbers. `frontend/landing/tests/landing-data.test.ts:94` covers pins with missing and different-bot links.
- **F2** — `frontend/landing/lib/links/telegram.ts:15` collapses hyphen runs before the length and digit checks and
  trims any hyphen at the cut. `frontend/landing/tests/telegram.test.ts:13` covers the listing and visit suffix
  examples, plus three consecutive hyphens. The tests at `:29` and `:39` cover the payload bound and operation order.
- **F3** — `frontend/landing/lib/landing-data.ts:186` sets `redirect: "error"` through the landing's fetch wrapper.
  `frontend/landing/tests/landing-data.test.ts:217` checks the fetch option and mocked redirect fallbacks for live,
  pins and reference.
- **F4** — `frontend/landing/lib/landing-data.ts:52` validates timestamp offsets, `:58` validates coordinates,
  and `:62` filters photo URLs. `frontend/landing/tests/landing-data.test.ts:155` covers both coordinate bounds,
  `:169` and `:178` cover offsetless timestamps, and `:183` covers HTTP, relative and other invalid photo values.
- **F5** — `frontend/landing/lib/landing-data.ts:237` checks the reference source before accepting a boolean switch.
  `frontend/landing/tests/landing-data.test.ts:256` covers a string switch, and `:261` covers missing and invalid source metadata.
- **F6** — `frontend/landing/lib/landing-data.ts:158` sums counts by canonical district, and `:166` keeps the
  largest median sample per district and room count. `frontend/landing/tests/landing-data.test.ts:111` and `:134`
  cover alias and canonical collisions for counts and medians.
- **F7** — `frontend/packages/i18n/scripts/import-landing.mjs:41` rejects entities that decode to ICU syntax.
  `frontend/packages/i18n/tests/import-landing.test.ts:60` checks each of the four characters before any output is written.
- **F8** — `frontend/packages/i18n/messages/homi-landing/en.json:14` and `:18` apply the reference spellings
  for Chilanzar in the FAQ and Shaykhantahur in the district list.
  `frontend/packages/i18n/tests/landing-catalogue.test.ts:82` compares the full `dist` tree with the reference
  fixture, and `:89` verifies that each override changes only the district name.
- **F9** — `frontend/landing/tests/visit.test.ts:37` compares two fresh IDs from real crypto.
  `frontend/landing/tests/format.test.ts:62` pins the English plural words.
  `frontend/packages/i18n/tests/landing-catalogue.test.ts:134` checks exact Mini App owner trees in all locales.
  `frontend/landing/tests/landing-data.test.ts:223` covers the pins and owner switch timeouts.
  `frontend/landing/tests/landing-data.test.ts:88` checks that a valid live answer keeps its legacy source.

- **Lead checks** — From `frontend/`, run `pnpm --filter @homi/i18n test` and `pnpm --filter landing test`, then
  `make ci-frontend` from the root. **Not run** under the delegated verification rules. Reimporting release
  `d82e3a08283c` with the stricter entity check is also **not run**. It needs the lead's scratch copy.
- **A2 PR note (F10)** — Record next to D16 that the landing's `NEXT_PUBLIC_SUPPORT_USERNAME` must match the
  backend support username returned by `GET /reference` for the Mini App.

### As built A1 (lead, 2026-12-16)

- **Catalogue.** The lead ran `import-landing.mjs` on a scratch copy of `landing-i18n.js` of landing release
  `d82e3a08283c`. The result has 158 keys per language, as legacy. After the fix round, a second run produced the same
  files byte for byte. Brand words appear in nine keys per language. Each of the 27 overrides differs from the
  generated value only by the name (`HOMI`) and the bot handle (`@{bot}`); the lead checked this by reversing the two
  substitutions. The English layer also holds two F8 place-name overrides (`dist.shayxontohur`, `faq.a2`); the
  reference test pins those, not the reversal check.
- **Real stub answers.** The lead saved the local API's answers of `/landing/live`, `/landing/pins?deal=rent|sale` and
  `/reference` and fed them through the loader in a throwaway test. Results:
  - live: `stub` source, 5 latest rows, showcase 12 and 11 rows;
  - rent pins: 6, all 6 photos kept, 4 medians;
  - sale pins: 2, both photos kept;
  - owner switch: `false` as served, and `true` with `owner_enabled` set to true.

  The timestamps carry `+00:00`, and the stub photos are `https://cdn.homi.loc/…`, which is also the media base of CI
  (`backend/.env.example`). The legacy translator already drops a pin outside 0 … 100
  (`LandingPinsTranslator.php:30`), so F4's whole-answer rejection only meets a broken contract.
- **For the product owner, before the public rollout (D6): answered, the Russian FAQ is accepted as it is (DEC-149).** The imported FAQ repeats legacy's promises.
  For example, `faq.a8` says no name, phone or contacts are stored, while HOMI's owner cabinet asks owners for a
  phone. The texts need a check against what HOMI stores.
- **Gate on the final code.** `make ci-frontend` → exit 0, with `landing` 103 tests, `@homi/i18n` 163 and `app` 4644,
  plus lint, typecheck and the build of every app.
- **Mutations.** The lead ran 46 mutations of `telegram.ts`, `visit.ts`, `districts.ts`, `brand.ts`, `BotLink`,
  `RichText`, `landing-data.ts` and `import-landing.mjs`, which include every rule of F1–F7. 44 were caught. Two are
  equivalent:
  - Dropping the district guard of `showcaseUrl` changes nothing, because `encodeLaunchFilter` throws on a `null`
    district (`frontend/packages/search/src/launch.ts:28`), so the wrapper still falls back.
  - Dropping `result.success === true` changes nothing, because `@homi/api-client` already throws on a failure
    envelope (`isApiFailure`). The lead added an assertion for that case anyway.
- **Not part of A1:** routes, pages, assets, the CSP and the e2e specs. These are A2, which waits for DEC-08.

### Build A2 (Codex, 2026-12-16)

#### Changed files

- `.github/workflows/frontend.yml` — set the CI bot username for the landing build step.
- `.github/workflows/frontend-e2e.yml` — set the CI bot username for the default Playwright run, which includes both landing projects.
- `frontend/playwright.config.ts` — bind landing viewports to port 3000 and start the landing with the stub API and CI bot while preserving the Mini App CI bot setting.
- `frontend/landing/README.md` — describe the routes, frame, cache and local Playwright command.
- `frontend/landing/next.config.ts` — configure next-intl, the named cache profile, URL normalization and response headers.
- `frontend/landing/proxy.ts` — keep the locale in the address, canonicalize the legacy aliases and route dotted misses.
- `frontend/landing/i18n/routing.ts` — declare prefix, detection, cookie and alternate-link behavior.
- `frontend/landing/i18n/request.ts` — load the landing catalogue from the root locale parameter.
- `frontend/landing/i18n/navigation.ts` — build localized logo destinations through next-intl.
- `frontend/landing/app/layout.tsx` — delete the starter root layout and Geist imports.
- `frontend/landing/app/page.tsx` — delete the starter page.
- `frontend/landing/app/favicon.ico` — delete the starter favicon so the HOMI public icons can take its place.
- `frontend/landing/app/globals.css` — style the responsive frame with shared radii, accent and shadows.
- `frontend/landing/app/[locale]/layout.tsx` — enumerate locales and wire the document language, icons and viewport.
- `frontend/landing/app/[locale]/page.tsx` — render and cache the localized home with live numbers.
- `frontend/landing/app/[locale]/[...missing]/page.tsx` — raise the localized routing 404.
- `frontend/landing/app/[locale]/not-found.tsx` — show the localized 404, robots directive and recovery links.
- `frontend/landing/app/[locale]/error.tsx` — localize the error boundary and retry button.
- `frontend/landing/app/[locale]/sdat-kvartiru/page.tsx` — reserve the Russian owner's address.
- `frontend/landing/app/[locale]/kvartira-ijaraga-berish/page.tsx` — reserve the Uzbek owner's address.
- `frontend/landing/app/[locale]/list-your-apartment/page.tsx` — reserve the English owner's address.
- `frontend/landing/app/manifest.ts` — serve the Russian HOMI manifest with both app icon sizes.
- `frontend/landing/app/robots.ts` — allow indexing on the production site URL and disallow elsewhere.
- `frontend/landing/app/sitemap.ts` — list the three public homes.
- `frontend/landing/lib/brand.ts` — centralize asset names and the attribution destination.
- `frontend/landing/lib/cached-landing-data.ts` — apply the landing profile to the three A1 data readers.
- `frontend/landing/lib/landing/langHint.ts` — resolve language precedence, the hint and preserved query and hash.
- `frontend/landing/lib/landing/owner-route.ts` — read the owner switch before answering the A2 404.
- `frontend/landing/lib/landing/qrAsset.ts` — choose the bot's local SVG and apply the environment-specific fallback.
- `frontend/landing/lib/seo/metadata.ts` — build the canonical, language, social and robots metadata.
- `frontend/landing/lib/security-headers.ts` — build one CSP string and the referrer and sniffing headers.
- `frontend/landing/components/BotLink.tsx` — opt into reading attribution from the current address after mount.
- `frontend/landing/components/JsonLd.tsx` — serialize the Organization and WebSite graph with escaped less-than signs.
- `frontend/landing/components/landing/Header.tsx` — render the brand, language menu and Russian home hint.
- `frontend/landing/components/landing/LanguageMenu.tsx` — implement keyboard navigation, ARIA states and persistent language selection.
- `frontend/landing/components/landing/LangHint.tsx` — emit the hint links and parser-time language script.
- `frontend/landing/components/landing/Hero.tsx` — render the localized hero text and first Telegram CTA.
- `frontend/landing/components/landing/HeroCount.tsx` — share the day or week counter and stub marker with the final block.
- `frontend/landing/components/landing/FinalBlock.tsx` — render the closing CTA and desktop QR panel.
- `frontend/landing/components/landing/Footer.tsx` — render attribution, support, language choices and the wordmark.
- `frontend/landing/components/landing/FloatingQr.tsx` — show the dismissible desktop QR when the hero has passed.
- `frontend/landing/components/landing/Dock.tsx` — show the sticky CTA between the hero and the final CTA or QR.
- `frontend/landing/components/landing/useLandingVisibility.ts` — observe the element and viewport boundaries for both fixed controls.
- `frontend/landing/public/logo.svg` — add the HOMI text placeholder.
- `frontend/landing/public/img/qr-placeholder.svg` — add the neutral QR placeholder.
- `frontend/packages/i18n/messages/homi-landing/ru.json` — add Russian frame and error labels.
- `frontend/packages/i18n/messages/homi-landing/uz.json` — add Uzbek frame and error labels.
- `frontend/packages/i18n/messages/homi-landing/en.json` — add English frame and error labels.
- `frontend/packages/i18n/tests/landing-catalogue.test.ts` — pin the new HOMI-only keys and copyright arguments.
- `frontend/landing/tests/langHint.test.ts` — test precedence, supported browser language families and link preservation.
- `frontend/landing/tests/landing-frame.test.tsx` — test menu and hint interaction, QR dismissal and count fallbacks.
- `frontend/landing/tests/head.test.tsx` — test head and metadata routes, graph fields and script-tag escaping.
- `frontend/landing/tests/security-headers.test.ts` — pin the policy, header values and cache life.
- `frontend/landing/tests/qr-asset.test.ts` — exercise the local fallback and staging and production requirements.
- `frontend/landing/e2e/addresses.ts` — share the address cases between the routing and CSP specs.
- `frontend/landing/e2e/routing.spec.ts` — cover statuses, redirects, HTML brand words, live values and metadata.
- `frontend/landing/e2e/landing-language.spec.ts` — cover the language order, parser-time hint and switching.
- `frontend/landing/e2e/csp.spec.ts` — assert one CSP policy and zero browser violations across A2.
- `docs/migration/wave-1/WP-61-landing-pages.md` — record implementation decisions, coverage and lead checks.

#### Decisions and coverage

| Decision | Implementation | Test |
| --- | --- | --- |
| D12 | `frontend/landing/lib/cached-landing-data.ts:9` wraps all three A1 readers and `frontend/landing/app/[locale]/page.tsx:25` caches the rendered home. | `frontend/landing/tests/landing-data.test.ts` covers the underlying readers. `frontend/landing/e2e/routing.spec.ts:14` compares both server-rendered counts to the locale's stub answer and checks the cache header. |
| D13 | `frontend/landing/lib/cached-landing-data.ts:21` caches the reference switch. `frontend/landing/lib/landing/owner-route.ts:6` reads it for the three owner addresses. | `frontend/landing/tests/landing-data.test.ts` covers true, false and failed reads. `frontend/landing/e2e/routing.spec.ts:60` covers the 404s against the CI stub with its owner switch enabled. |
| D14 | `frontend/landing/lib/landing/langHint.ts:5` treats an invalid choice as absent. The parser-time script at `frontend/landing/components/landing/LangHint.tsx:14` shares that rule. | `frontend/landing/tests/langHint.test.ts` and `frontend/landing/e2e/landing-language.spec.ts:16` and `:62`. |
| D15 | `frontend/landing/app/sitemap.ts:6` lists only the homes. The frame in `frontend/landing/app/[locale]/page.tsx:33` has no privacy or owners' links and the owner stub throws the 404. | `frontend/landing/e2e/routing.spec.ts:14`, `:60` and `:91`. |
| D16 | `frontend/landing/lib/security-headers.ts:43` sets `Referrer-Policy: no-referrer`. Production still needs the landing host's nginx header adjustment. | `frontend/landing/tests/security-headers.test.ts` and `frontend/landing/e2e/csp.spec.ts:5`. |
| D17 | `frontend/landing/next.config.ts:16` declares the profile and `:21` installs the CSP. `frontend/landing/app/[locale]/[...missing]/page.tsx:3` throws before doing any dynamic work. `frontend/landing/components/JsonLd.tsx:33` escapes less-than signs. | `frontend/landing/tests/security-headers.test.ts:35`, `frontend/landing/tests/head.test.tsx`, `frontend/landing/e2e/routing.spec.ts:60` and `frontend/landing/e2e/csp.spec.ts`. |
| D18 | `frontend/landing/lib/landing/qrAsset.ts:8` selects the public QR and requires a bot-specific file on staging and production. | `frontend/landing/tests/qr-asset.test.ts:10` and the SVG responses in `frontend/landing/e2e/routing.spec.ts`. |
| D19 | `.github/workflows/frontend.yml:72`, `.github/workflows/frontend-e2e.yml:130` and `frontend/playwright.config.ts:172` wire the bot and both landing projects. | The projects run `frontend/landing/e2e/routing.spec.ts:14`, which checks the bot and QR hrefs without opening them. |
| D20 | `frontend/landing/next.config.ts:17` gives the proxy control of trailing slashes. `frontend/landing/proxy.ts:18` redirects only the three named aliases. The catch-all handles each privacy form. | `frontend/landing/e2e/addresses.ts:3` enumerates the variants and `frontend/landing/e2e/routing.spec.ts:60` asserts direct 404s. |
| D21 | The SVGs are at `frontend/landing/public/logo.svg:1` and `frontend/landing/public/img/qr-placeholder.svg:1`. `frontend/landing/lib/brand.ts:27` names the bitmap assets. The lead supplies them and updates the environment example. | `frontend/landing/tests/head.test.tsx` covers the head references and `frontend/landing/e2e/routing.spec.ts` checks SVGs and icon sizes. |

#### Address table in A2

| Address | Implementation | Test |
| --- | --- | --- |
| `/`, `/uz/`, `/en/` | `frontend/landing/i18n/routing.ts:4`, `frontend/landing/app/[locale]/layout.tsx:14` and `frontend/landing/app/[locale]/page.tsx:50`. | `frontend/landing/e2e/routing.spec.ts:14`. |
| `/privacy/`, `/uz/privacy/`, `/en/privacy/` | `frontend/landing/app/[locale]/[...missing]/page.tsx:3`. | `frontend/landing/e2e/routing.spec.ts:60`. |
| `/sdat-kvartiru/`, `/uz/kvartira-ijaraga-berish/`, `/en/list-your-apartment/` | The three address pages delegate to `frontend/landing/lib/landing/owner-route.ts:6`. | `frontend/landing/e2e/routing.spec.ts:60`. |
| `/uz`, `/en`, `/privacy` | `frontend/landing/proxy.ts:18` issues the two 308s. The privacy paths use `frontend/landing/app/[locale]/[...missing]/page.tsx:3`. | `frontend/landing/e2e/routing.spec.ts:81` for redirects and `:60` for direct privacy 404s. |
| `/ru/…` | `frontend/landing/proxy.ts:23` strips the prefix with a 308. | `frontend/landing/e2e/routing.spec.ts:81` includes a root, privacy and dotted example. |
| `/index.html`, `/privacy.html` | `frontend/landing/proxy.ts:18` sends the index alias to `/`. The privacy HTML forms use `frontend/landing/app/[locale]/[...missing]/page.tsx:3`. | `frontend/landing/e2e/routing.spec.ts:81` and `:60`. |
| Any other page path, including `/foo.bar` | `frontend/landing/proxy.ts:43` lets dotted paths reach locale routing. The catch-all invokes `frontend/landing/app/[locale]/not-found.tsx:7` through `notFound()`. | `frontend/landing/e2e/routing.spec.ts:60` checks 404, robots metadata and the localized HTML screen and links. |

#### Installed references and implementation choices

Paths in this list are relative to `frontend/landing/node_modules/next/dist/docs/app/`.

- `guides/internationalization.md`, `api-reference/file-conventions/dynamic-routes.md`, and
  `api-reference/functions/{generate-static-params,next-root-params}.md` describe the locale layout, its static
  parameters and the locale parameter getter used by next-intl's request config.
- `getting-started/proxy.md`, `api-reference/file-conventions/proxy.md`, `guides/redirecting.md` and
  `api-reference/config/next-config-js/{redirects,trailingSlash,skipTrailingSlashRedirect,skipProxyUrlNormalize}.md`
  describe the request order and normalization. A custom redirect rule can match an optional trailing slash.
  The proxy checks the original address and uses a native URL to emit the slashed redirects without a loop.
  `?lang=` can override a prefixed home. A redirect to Russian from a prefixed home keeps `lang=ru` so the root
  script honors that explicit choice ahead of storage.
- `api-reference/file-conventions/{not-found,error}.md` describes status behavior before streaming, automatic
  `noindex`, the global fallback's role for unmatched routes and the error boundary's `retry()`. The locale
  catch-all throws without reading its missing-path parameter. The matcher checks public asset names instead of
  excluding dots, so `/foo.bar` and `/en/foo.bar` reach the same routing boundary. The blank no-JS 404 body
  remains the accepted ADR-0023 gap.
- `guides/preventing-flash-before-hydration.md`, `guides/scripts.md` and `api-reference/components/script.md`
  describe parser-time scripts and the head placement of `beforeInteractive` scripts. The language boot runs
  immediately after the hidden hint markup and before the visible header and hero. Only the fixed helper source and
  app constants enter the script. The markup allows React to keep the pre-hydration hint attributes.
- `guides/content-security-policy.md` and `api-reference/config/next-config-js/headers.md` describe the non-nonce
  policy and response-wide headers. ADR-0023 permits the language script and Next's inline Flight scripts.
- `api-reference/directives/use-cache.md`, `api-reference/functions/cacheLife.md` and
  `api-reference/config/next-config-js/cacheComponents.md` describe cache keys, root parameters and the 300-second
  expiration floor for inclusion in prerenders.
- `getting-started/metadata-and-og-images.md`,
  `api-reference/functions/{generate-metadata,generate-viewport}.md`,
  `api-reference/file-conventions/metadata/{robots,sitemap,manifest,app-icons,opengraph-image}.md` and
  `guides/json-ld.md` describe the metadata base, viewport and static route conventions, the asset descriptors and
  the JSON-LD escape.
- Under `frontend/landing/node_modules/next-intl/dist/esm/development/`, read `routing/defineRouting.js`,
  `middleware/{middleware,resolveLocale,syncCookie}.js`, `navigation/{react-server/createNavigation,shared/createSharedNavigationFns}.js`,
  `plugin/getNextConfig.js` and `server/react-server/getConfig.js`. These define the default-locale rewrite,
  disabled browser and cookie negotiation, address generation, trailing-slash config forwarded by the plugin, and
  explicit locale config without header access.
- The A1 readers are called through cached wrappers. The A1 BotLink gains an opt-in for browser attribution.
  Prerendered links carry `s_web` before JavaScript. Attribution from the current URL and the visit ID are added
  after hydration so the server HTML can stay cacheable across queries.

#### Lead checks

- From `frontend/`, `pnpm --filter landing test`, `pnpm --filter @homi/i18n test`,
  `pnpm --filter landing lint`, `pnpm --filter landing typecheck`, and `pnpm --filter landing build` —
  **not run**, delegated sandbox restrictions. Supply the CI bot for the build.
- `make ci-frontend` — **not run**, delegated sandbox restrictions.
- `pnpm test:e2e --project=landing-desktop --project=landing-phone` — **not run**, delegated sandbox
  restrictions on builds, browsers and the stub API. Verify the 404 shell hydrates in the right language on
  dotted and unslashed paths, the raw responses are 404 with noindex, and both desktop and phone keep the language
  hint and redirects under the single CSP. Check the live prerender cache header and exercise the owner addresses
  again with the stub owner switch off.
- Verify the lead-supplied bitmap responses and final layout in both viewports. The two SVGs are present and the
  bitmap placeholders and environment example are assigned to the lead by D21.
- Production track (D16 and F10) — remove the nginx referrer policy on the landing hosts and match the landing
  support username to the backend public reference. The delegated task leaves production configuration to that track.

### Fix round A2 (Codex, 2026-12-16)

- H1 — `frontend/landing/lib/seo/metadata.ts:14` gates indexing on both environment and origin. `frontend/landing/app/robots.ts:6` and `frontend/landing/app/sitemap.ts:7` share the gate. Coverage is in `frontend/landing/tests/head.test.tsx:51` and `frontend/landing/e2e/routing.spec.ts:135`.
- H2 — `frontend/landing/components/landing/LangHint.tsx:25` hides the document before `location.replace` and restores it on a persisted `pageshow` or after 3 s; covered by the unit tests of `tests/landing-frame.test.tsx` (the lead removed the e2e test, see "As built A2").
- H3 — `frontend/landing/proxy.ts:23` adds `lang=ru` when the query has no valid language. `frontend/landing/e2e/routing.spec.ts:106` covers absent, invalid and valid queries and the stored English choice.
- H4 — `frontend/landing/README.md:47` records the no-JavaScript campaign limit. Documentation only.
- H5 — The lead documented the shared-cache bound in `docs/architecture/decisions/0023-landing-csp-static-pages-unsafe-inline.md:64`. Documentation only.
- H6 — Declined in `docs/migration/wave-1/WP-61-landing-pages.md:354`. No test added.
- H7 — `frontend/landing/lib/brand.ts:13` validates and normalizes the configured HTTP(S) origin. `frontend/landing/tests/brand.test.ts:39` covers an HTTP origin with a port and rejects malformed or qualified URLs.
- H8 — `frontend/landing/lib/landing/qrAsset.ts:8` requires a regular bot-specific file. `frontend/landing/tests/qr-asset.test.ts:10` covers a file, directory and missing path.
- H9 — `frontend/landing/lib/landing-data.ts:56` validates the calendar date in `now`, `generated_at` and `seen_at`, the timestamps exposed by the landing API. `frontend/landing/tests/landing-data.test.ts:88` and `frontend/landing/tests/landing-data.test.ts:183` cover valid leap days and impossible dates with offsets.
- H10 — `frontend/landing/lib/landing-data.ts:44` validates counts and `:166` checks the merged showcase totals. `frontend/landing/tests/landing-data.test.ts:198` covers invalid counts, overflow, decimal prices and medians, and fractional daily averages.
- H11 — `frontend/packages/i18n/scripts/import-landing.mjs:32` rejects unterminated references. `frontend/packages/i18n/tests/import-landing.test.ts:66` covers named, decimal and hexadecimal references and a literal ampersand.
- H12 — Declined in `docs/migration/wave-1/WP-61-landing-pages.md:365`. No test added.
- H13 — `frontend/landing/app/[locale]/page.tsx:19` passes the live result into `frontend/landing/components/landing/LandingFrame.tsx:13`. `frontend/landing/tests/landing-frame.test.tsx:180` renders both count locations for stub, legacy, native and null data, including a mocked HTTP 503 through the A1 loader.
- H14 — `frontend/landing/app/[locale]/sdat-kvartiru/page.tsx:3`, `frontend/landing/app/[locale]/kvartira-ijaraga-berish/page.tsx:3` and `frontend/landing/app/[locale]/list-your-apartment/page.tsx:3` throw the 404 directly. The three owner rows in `frontend/landing/e2e/addresses.ts:13` use `frontend/landing/e2e/routing.spec.ts:85`.
- H15 — `frontend/landing/e2e/routing.spec.ts:54` fetches the image URLs from each home's head, manifest and Organization graph and checks for `200` and `image/*`.

`pnpm --filter landing test`, `pnpm --filter @homi/i18n test`, `make ci-frontend`, and
`pnpm test:e2e --project=landing-desktop --project=landing-phone` were not run. The lead runs the checks.
The pinned catalogue import was not run here because its source copy is outside the delegated sandbox.

### As built A2 (lead, 2026-12-16)

- **Lead fixes on the build:**
  - `tests/head.test.tsx` failed the typecheck (`metadataBase?.href`).
  - The CI bot `homi_ci_bot` is set only in the landing web server of `frontend/playwright.config.ts`. The e2e
    workflow and the Mini App's server env no longer carry it.
  - `make ci-frontend` builds the landing with the CI bot, since a landing build without a bot fails by design.
  - `Header` links the logo through `homePaths` instead of next-intl's `getPathname`. That import broke the frame
    test under Vitest; `i18n/navigation.ts` stays for parts B and C.
- **H2's e2e test removed.** It held `/en/` and recorded every frame of the Russian document in `sessionStorage`.
  It passed with the hide removed: Chromium does not paint a document whose head script has started a navigation.
  The unit tests assert `visibility: hidden` at the moment of `location.replace`, and they catch that mutation.
- **Checks on the final code:**
  - `make ci-frontend`: exit 0 (landing 169 unit tests, i18n 168, app 4 644, every app build).
  - The landing e2e: 118 passed on `landing-desktop` and `landing-phone`.
  - The importer re-run on the scratch copy of release `d82e3a08283c`: byte-identical catalogue.
- **Probed with curl against `next start`:**
  - every address row: statuses, `308` with the query kept, `307` for `?lang=`, `404` for `/foo.bar`, the privacy
    and owners' addresses;
  - one `Content-Security-Policy` per response, equal to ADR-0023's;
  - `Cache-Control: s-maxage=60, stale-while-revalidate=240` on the homes;
  - `noindex` and `Disallow: /` outside production;
  - no "kvadro" in the HTML;
  - the 404 body is `__next_error__` without JavaScript (accepted, D17).
- **Mutations:** 23 of 23 caught.
  - Build (11): object-src, cache expire, JSON-LD escaping, the hint rule ×3, the `/ru/` status, the slash
    redirect's query, the storage key, `lang` on the `?lang=` redirect, `'unsafe-inline'`.
  - Fix round (11): H1, H2 ×3 (hide by the unit tests, the 3 s fallback, `pageshow`), H3 ×2, H7, H8, H9, H10, H11.
  - H15: removing `og-uz.jpg` fails the e2e.

### As built B1 (lead, 2026-12-17)

- **Built by the lead** from the facts of `03b` and legacy screenshots; no legacy CSS, keyframe or image was copied.
- **Found by the end-to-end tests and fixed:**
  - the CSS compiler turned the two omitted durations of the phone's scroll animations into `0s`, which made the phone
    jump to its place;
  - the opening layer lay over the step list and the cue in v1 and took their clicks;
  - the cue's smooth scroll stopped half way, because the focused cue hides on the way: the scene takes the focus first;
  - the toolbar colour was white at the very top of the page in v2, where the header lies above the scene.
- **Independent review (Claude `executor`, Chromium):** 3 medium and 8 low defects, all fixed. The medium ones: the v2
  show froze the page when the phone was reached from below; the hold did not stop the swipe that started it (it moved
  790 px, now 0); v1 cut the hero in low and zoomed windows.
- **Not checked:** Safari and Firefox, on a real device or in an engine of their own. Look at the v2 hold on an iPhone
  in the staging pass. (Since 2026-12-25 the project `landing-ios` runs the specs on the phone profile in Playwright's
  WebKit, in the manual full run only. Desktop Safari, Firefox and real devices are still unchecked.)
- **Not in B1 (B2):** the live map and its card, the filters, favourites, the radar tile, sale pins in the phone, the
  demo finger, the tap cursor, «Попробуйте сами».
- **Security review (Claude `security-reviewer`):** nothing high or medium; three low findings fixed in the landing:
  a tone outside the public set (`suspicious`) is dropped from the pins and the latest cards (SEC-REQ-045), a failed
  pins answer is cached for 10 s instead of a minute, and a pin's place has one decimal. The rule for owners' pins went
  into KV-BE-155.
- **For the production track:** the environment does not change. The landing has its first public route, `/api/pins`:
  give `/api/` of the landing host a `limit_req` by address in nginx (for example 60 a minute with a burst), and watch
  its share of `503`.

### As built B2 (lead, 2026-12-19)

- **Built by the lead** (WIP of 2026-12-17) and finished by Codex (GPT-6.3 Astra). Seven failing unit tests were
  corrected to D37. Four in `tests/motion.test.ts` expected the old end at `map 1`. Three in
  `tests/story.test.tsx` queried `inert` layers. `e2e/landing-versions.spec.ts` now checks the wider pins route.
  `e2e/live-map.spec.ts` covers the live phone.
- **Independent review (Codex GPT-6.3 Astra):** the WIP had 2 high, 10 medium and 5 low defects against the spec.
  Round R1 fixed all of them. The covered feed stayed focusable under the map, and no pin was reachable by keyboard
  (D39). Medium defects included a selected pin bypassing the filters, four rooms excluding five (D40), repeated
  sale requests (D43), an early step choice lost to the first static frame, a visitor's pan surviving a replay,
  an interrupted demo pan jumping, the filter sheet leaving focus on an outside step, unrelated drawings for real
  listings (D44) and stub data without the demo marker. The review also checked `app/api/pins/route.ts`. Its
  validation, cache and media-origin restriction hold.
- **Found by the end-to-end tests and fixed:** viewport assertions allow sub-pixel rounding (`ratio: 0.99`).
- **Lead checks (2026-12-19):** `vitest run --project landing --project @homi/i18n` passed 481 tests.
  `tsc --noEmit` and `eslint .` were clean in `frontend/landing`. The landing end-to-end tests on the production
  build against the stub API passed 165 tests with 1 skipped across `landing-desktop` and `landing-phone`.
- **Not checked:** Safari, Firefox and real devices, as for B1.
- **For the production track:** B1's `limit_req` on `/api/` of the landing host still applies. The pins route now
  answers the phone's 17 public fields per pin from the same cache.

### As built C (lead, 2026-12-19)

- **Built by Codex (GPT-6.3 Astra)** in four parallel streams: the showcase, the sections, the pages and the
  analytics. The lead merged them. Codex (GPT-6.2 Sol) built the scenario suite and the final block's count-up.
  With the developer's approval, the landing added `posthog-js` 1.457.5, the version the Mini App uses.
- **First independent review (Codex GPT-6.3 Astra):** 3 high, 6 medium and 4 low defects. The Mini App's owners'
  links were still empty, the privacy pages left out voice messages and PostHog received any `s`. Round R1 fixed
  the findings except the browser run with a PostHog key (D54; it exists since 2026-12-25) and the other districts'
  savings fallbacks (D50).
- **Found by the end-to-end tests and fixed by the lead:** the focus after Back in the showcase sheet (D49), a
  scroll-button test that clicked a button the smooth scroll had just disabled, and a selector that found the
  second phone of `#live`.
- **Lead checks (2026-12-19):** `vitest --project landing --project @homi/i18n --project app --project @homi/config`
  → 5 358 passed. `tsc --noEmit` in landing, app and config and `eslint` → clean.
- **Second independent review (Codex GPT-6.3 Astra):** 2 high, 4 medium and 2 low defects, all fixed in round R2.
  High: PostHog could receive search terms (`ph_keyword`) and the raw path of a 404 (D54). Medium: SCN-17 and SCN-18
  still followed the B2 work in progress (D41, D39), the log-retention sentence hid when no model was set, the
  owners' page offered a language whose switch read had failed (D51), and several parity cases asserted too little.
- **Found by the end-to-end tests and fixed by the lead:** with a fragment in the address, a close of the showcase
  sheet by its cross let the router's `popstate` take the focus from the pill (D49).
- **End-to-end (2026-12-19):** the landing on the production build against the stub API, `landing-desktop` and
  `landing-phone` → 296 passed, 28 skipped (the device-bound scenarios on the other project); the `@owner-off` run
  against a stub API with the cabinet off → 6 passed.
- **Not checked:** Safari, Firefox and real devices (WebKit on the phone profile since 2026-12-25, see B1). Lighthouse on staging (step 16) and the checklist with
  screenshots (step 17) come after the deploy.
- **On the servers:** set the landing's `NEXT_PUBLIC_SITE_URL`, `NEXT_PUBLIC_SUPPORT_USERNAME` (`homisupport`, the same as
  the backend's `TELEGRAM_SUPPORT_USERNAME`, DEC-142), `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME` (`homiuzbot` on production,
  `shaharbot` on staging, DEC-144),
  `NEXT_PUBLIC_LLM_VENDOR`, `NEXT_PUBLIC_TRANSCRIPTION_VENDOR`, `NEXT_PUBLIC_POSTHOG_KEY` / `NEXT_PUBLIC_POSTHOG_HOST`
  (HOMI's own project in the EU region, DEC-148, with cookieless mode on in the project; the keys are owed) and `API_URL`, and the Mini App's new
  `NEXT_PUBLIC_SITE_URL`. The bot's `BRAND_PRIVACY_URL` may stay blank. `<BRAND_SITE_URL>/privacy` is now served.
  Apply B1's `limit_req` on `/api/`.
- **Texts:** the owners' page (DEV-070) and `faq.a8` are accepted in Russian (DEC-149). The Russian privacy text is approved
  (DEC-141). Owed: the Uzbek reading before the launch, the English one after it.
- **The build on staging and production needs the bot's QR file** (`lib/landing/qrAsset.ts`):
  `public/img/qr-homiuzbot.svg` and `qr-shaharbot.svg` are merged (#295). Owed: scan each with a phone on its page.
