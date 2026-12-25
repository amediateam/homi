# Licences of the production dependencies

Purpose: what HOMI's servers and browsers run with and under which licence (WP-70, "Dependency audit"). Taken on 2026-12-24 from the installed packages; repeat after a dependency change that adds a package, and always before a release review.

| Part | Command | Packages |
|---|---|---|
| Backend | `composer licenses --no-dev --format=json` in `backend/` | 121 |
| Frontend | `pnpm licenses list --prod --json` in `frontend/` | 185 |

The licence is what each package declares about itself; nobody has read the licence texts for this list, and it is not legal advice.

## Points to know

- **No package is under the GPL or AGPL alone.** `nette/schema` and `nette/utils` offer a choice of BSD-3-Clause, GPL-2.0 or GPL-3.0; HOMI uses them under BSD-3-Clause.
- **LGPL-3.0-or-later:** `@img/sharp-libvips-*`, the image library behind `next/image`. It is a separate binary that runs on the server only and is not changed or sent to a browser.
- **MPL-2.0 or Apache-2.0:** `dompurify`, which comes with `posthog-js`; HOMI uses it under Apache-2.0.
- **CC-BY-4.0:** `caniuse-lite`, browser data read at build time; it asks for attribution where the data itself is passed on.
- The frontend list was made on macOS (arm64). On the Linux servers the platform packages of `sharp` and `@swc/core` have other names; their licences were not listed here.
- pnpm counts optional peers of `next` as production packages, `@playwright/test` among them. They are installed, but no app loads them.
- Not packages, so not in the lists: the Noto Sans label fonts of the map (SIL Open Font License, text in `frontend/app/public/map-fonts/OFL.txt`) and the map data: OpenStreetMap (ODbL), as raster tiles or as HOMI's own Protomaps file (`scripts/maps/README.md`), attributed on the map, and as the outlines of the regions (`frontend/app/features/city/regionOutlines.json`), attributed in «О приложении». The file also holds the layer `landcover` of ESA WorldCover (CC BY 4.0), which the app does not draw.

## Backend

| Licence | Packages |
|---|---|
| MIT | 110 |
| BSD-3-Clause | 6 |
| Apache-2.0 | 3 |
| BSD-3-Clause or GPL-2.0-only or GPL-3.0-only | 2 |

**MIT** (110): `brick/math 1.0.0`, `carbonphp/carbon-doctrine-types 3.2.1`, `clue/redis-protocol v0.3.2`, `clue/redis-react v2.8.0`, `dedoc/scramble v0.13.55`, `dflydev/dot-access-data v3.0.3`, `doctrine/inflector 2.1.1`, `doctrine/lexer 3.0.3`, `doctrine/sql-formatter 1.5.4`, `dragonmantank/cron-expression v3.6.1`, `egulias/email-validator 4.0.5`, `evenement/evenement v3.0.2`, `fruitcake/php-cors v1.4.0`, `graham-campbell/result-type v1.2.0`, `guzzlehttp/guzzle 8.8.1`, `guzzlehttp/promises 3.2.0`, `guzzlehttp/psr7 3.7.0`, `guzzlehttp/uri-template v2.0.1`, `inertiajs/inertia-laravel v3.8.0`, `intervention/gif 5.0.5`, `intervention/image 4.4.4`, `laravel/ai v1.7.0`, `laravel/framework v13.49.0`, `laravel/horizon v5.52.0`, `laravel/mcp v1.4.0`, `laravel/pennant v1.28.0`, `laravel/prompts v0.3.29`, `laravel/pulse v1.12.0`, `laravel/reverb v1.15.0`, `laravel/sanctum v4.5.0`, `laravel/scout v11.11.0`, `laravel/sentinel v1.1.0`, `laravel/serializable-closure v2.2.0`, `laravel/socialite v5.33.0`, `laravel/telescope v5.29.0`, `laravel/tinker v3.2.0`, `laravel/wayfinder v0.1.23`, `league/flysystem 3.36.0`, `league/flysystem-aws-s3-v3 3.35.3`, `league/flysystem-local 3.35.3`, `league/mime-type-detection 1.17.0`, `league/oauth1-client v1.12.0`, `league/uri 7.10.1`, `league/uri-interfaces 7.10.1`, `livewire/livewire v4.4.13`, `monolog/monolog 3.14.0`, `mtdowling/jmespath.php 2.11.0`, `myclabs/deep-copy 1.14.0`, `nesbot/carbon 3.16.1`, `nunomaduro/termwind v2.4.1`, `paragonie/constant_time_encoding v3.1.5`, `phpseclib/phpseclib 4.0.5`, `phpstan/phpdoc-parser 2.6.1`, `psr/clock 1.0.0`, `psr/container 2.0.2`, `psr/event-dispatcher 1.0.0`, `psr/http-client 1.0.3`, `psr/http-factory 1.1.0`, `psr/http-message 2.0`, `psr/log 3.0.2`, `psr/simple-cache 3.0.0`, `psy/psysh v0.12.24`, `pusher/pusher-php-server 7.3.0`, `ramsey/collection 2.1.1`, `ramsey/uuid 4.10.0`, `ratchet/rfc6455 v0.4.1`, `react/cache v1.2.0`, `react/dns v1.14.0`, `react/event-loop v1.6.0`, `react/promise v3.3.0`, `react/promise-timer v1.11.0`, `react/socket v1.17.0`, `react/stream v1.4.0`, `spatie/laravel-package-tools 1.93.3`, `symfony/clock v8.2.0`, `symfony/console v8.2.2`, `symfony/css-selector v8.2.1`, `symfony/deprecation-contracts v3.8.1`, `symfony/error-handler v8.2.2`, `symfony/event-dispatcher v8.2.1`, `symfony/event-dispatcher-contracts v3.8.1`, `symfony/filesystem v8.2.2`, `symfony/finder v8.2.2`, `symfony/http-foundation v8.2.2`, `symfony/http-kernel v8.2.2`, `symfony/mailer v8.2.2`, `symfony/mime v8.2.2`, `symfony/polyfill-ctype v1.37.0`, `symfony/polyfill-deepclone v1.44.1`, `symfony/polyfill-intl-grapheme v1.44.1`, `symfony/polyfill-intl-idn v1.43.0`, `symfony/polyfill-intl-normalizer v1.43.0`, `symfony/polyfill-mbstring v1.44.1`, `symfony/polyfill-php80 v1.43.0`, `symfony/polyfill-php82 v1.43.0`, `symfony/polyfill-php83 v1.44.1`, `symfony/polyfill-php84 v1.43.0`, `symfony/polyfill-php85 v1.44.0`, `symfony/polyfill-php86 v1.44.1`, `symfony/polyfill-time v1.42.0`, `symfony/process v8.2.2`, `symfony/routing v8.2.2`, `symfony/service-contracts v3.8.1`, `symfony/string v8.2.2`, `symfony/translation v8.2.2`, `symfony/translation-contracts v3.8.1`, `symfony/uid v8.2.1`, `symfony/var-dumper v8.2.1`, `symfony/yaml v8.2.2`, `voku/portable-ascii 2.1.1`.

**BSD-3-Clause** (6): `firebase/php-jwt v7.3.1`, `league/commonmark 2.11.1`, `league/config v1.2.0`, `nikic/php-parser v5.10.0`, `tijsverkoyen/css-to-inline-styles v2.4.0`, `vlucas/phpdotenv v5.8.1`.

**Apache-2.0** (3): `aws/aws-crt-php v1.2.7`, `aws/aws-sdk-php 3.415.6`, `phpoption/phpoption 1.10.0`.

**BSD-3-Clause or GPL-2.0-only or GPL-3.0-only** (2): `nette/schema v1.4.0`, `nette/utils v4.1.6`.

## Frontend

| Licence | Packages |
|---|---|
| MIT | 139 |
| ISC | 15 |
| Apache-2.0 | 13 |
| BSD-3-Clause | 8 |
| BSD-2-Clause | 3 |
| (Apache-2.0 AND MIT) | 1 |
| (MIT OR Apache-2.0) | 1 |
| (MPL-2.0 OR Apache-2.0) | 1 |
| 0BSD | 1 |
| Apache-2.0 AND MIT | 1 |
| CC-BY-4.0 | 1 |
| LGPL-3.0-or-later | 1 |

**MIT** (139): `@babel/code-frame 7.29.7`, `@babel/compat-data 7.29.7`, `@babel/core 7.29.13`, `@babel/generator 7.29.13`, `@babel/helper-compilation-targets 7.29.13`, `@babel/helper-globals 7.29.7`, `@babel/helper-module-imports 7.29.7`, `@babel/helper-module-transforms 7.29.13`, `@babel/helper-string-parser 7.29.13`, `@babel/helper-validator-identifier 7.29.7`, `@babel/helper-validator-option 7.29.7`, `@babel/helpers 7.29.13`, `@babel/parser 7.29.13`, `@babel/template 7.29.7`, `@babel/traverse 7.29.13`, `@babel/types 7.29.11`, `@eloqnt/config 0.1.2`, `@eloqnt/extractor 0.1.0`, `@eloqnt/format-json 0.1.1, 0.1.2`, `@eloqnt/format-po 0.1.2`, `@eloqnt/messages 0.1.0`, `@formatjs/fast-memoize 3.1.7, 3.1.8`, `@formatjs/icu-messageformat-parser 3.5.23`, `@formatjs/icu-skeleton-parser 2.1.13`, `@formatjs/intl-localematcher 0.8.14, 0.10.4`, `@img/colour 1.1.0`, `@jridgewell/gen-mapping 0.3.13`, `@jridgewell/remapping 2.3.5`, `@jridgewell/resolve-uri 3.1.2`, `@jridgewell/sourcemap-codec 1.6.0`, `@jridgewell/trace-mapping 0.3.31`, `@mapbox/jsonlint-lines-primitives 2.0.3`, `@maplibre/vt-pbf 4.3.3`, `@next/env 16.5.3`, `@next/safe-image-optimization 0.0.5`, `@next/safe-image-optimization-darwin-arm64 0.0.5`, `@next/swc-darwin-arm64 16.5.3`, `@parcel/watcher 2.6.0`, `@parcel/watcher-darwin-arm64 2.6.0`, `@posthog/browser-common 0.15.8`, `@posthog/core 1.72.0`, `@posthog/types 1.428.1`, `@radix-ui/primitive 1.2.0`, `@radix-ui/react-collection 1.2.0, 1.2.3`, `@radix-ui/react-compose-refs 1.1.5, 1.1.7`, `@radix-ui/react-context 1.3.0, 1.3.2`, `@radix-ui/react-dialog 1.3.1`, `@radix-ui/react-direction 1.2.0, 1.2.2`, `@radix-ui/react-dismissable-layer 1.2.1`, `@radix-ui/react-focus-guards 1.2.0`, `@radix-ui/react-focus-scope 1.3.1`, `@radix-ui/react-id 1.1.4, 1.1.7`, `@radix-ui/react-portal 1.2.0`, `@radix-ui/react-presence 1.1.11, 1.1.14`, `@radix-ui/react-primitive 2.2.0, 2.2.3`, `@radix-ui/react-radio-group 1.5.1`, `@radix-ui/react-roving-focus 1.2.1, 1.2.5`, `@radix-ui/react-slot 1.5.0, 1.5.3`, `@radix-ui/react-switch 1.4.5`, `@radix-ui/react-tabs 1.2.5`, `@radix-ui/react-toast 1.3.1`, `@radix-ui/react-toggle 1.2.1`, `@radix-ui/react-toggle-group 1.2.1`, `@radix-ui/react-use-callback-ref 1.1.5, 1.1.7`, `@radix-ui/react-use-controllable-state 1.3.0, 1.3.3`, `@radix-ui/react-use-effect-event 0.0.5, 0.0.7`, `@radix-ui/react-use-is-hydrated 0.1.3, 0.1.5`, `@radix-ui/react-use-layout-effect 1.1.4, 1.1.6`, `@radix-ui/react-use-size 1.1.5, 1.1.8`, `@radix-ui/react-visually-hidden 1.2.13`, `@radix-ui/utils 0.0.5`, `@schummar/icu-type-parser 1.21.5`, `@types/css-font-loading-module 0.0.7`, `@types/geojson 7946.0.16`, `@types/leaflet 1.9.23`, `@types/node 26.6.6`, `@types/rbush 3.0.4`, `@types/react 19.3.4`, `@types/react-dom 19.3.0`, `@types/trusted-types 2.0.7`, `aria-hidden 1.2.6`, `bidi-js 1.1.0`, `browserslist 4.29.5`, `client-only 0.0.1`, `clsx 2.1.1`, `color2k 2.0.4`, `content-type 2.1.0`, `convert-source-map 2.0.0`, `core-js 3.51.0`, `csstype 3.2.3`, `debug 4.4.3`, `detect-node-es 1.1.0`, `escalade 3.2.0`, `fflate 0.4.9, 0.8.3`, `gensync 1.0.0-beta.2`, `get-nonce 1.0.1`, `gl-matrix 3.4.4`, `icu-minify 4.15.3`, `is-extglob 2.1.1`, `is-glob 4.0.3`, `js-tokens 4.0.0`, `jsesc 3.1.0`, `json-stringify-pretty-compact 4.0.0`, `json5 2.2.3`, `leaflet.markercluster 2.0.0`, `minimist 1.2.8`, `ms 2.1.3`, `murmurhash-js 1.0.0`, `nanoid 3.3.20`, `negotiator 1.1.0`, `next 16.5.3`, `next-intl 4.16.2, 4.16.3`, `next-intl-swc-plugin-extractor 4.15.1`, `node-addon-api 7.1.1`, `node-releases 2.0.63`, `picomatch 4.0.7`, `po-parser 2.2.0`, `postcss 8.5.23`, `preact 10.29.8`, `protocol-buffers-schema 3.6.1`, `query-selector-shadow-dom 1.0.1`, `rbush 3.0.1`, `react 19.3.1`, `react-dom 19.3.1`, `react-remove-scroll 2.7.2`, `react-remove-scroll-bar 2.3.8`, `react-style-singleton 2.2.3`, `require-from-string 2.0.2`, `resolve-protobuf-schema 2.1.0`, `scheduler 0.28.0`, `styled-jsx 5.1.6`, `supports-color 10.2.2`, `tailwind-merge 3.7.3`, `undici-types 8.9.0`, `update-browserslist-db 1.3.4`, `use-callback-ref 1.3.3`, `use-intl 4.15.1`, `use-sidecar 1.1.3`, `zustand 5.1.0`.

**ISC** (15): `@mapbox/point-geometry 1.1.0`, `@maplibre/geojson-vt 7.0.1`, `@maplibre/maplibre-gl-style-spec 26.11.0`, `earcut 3.2.4`, `electron-to-chromium 1.5.478`, `kdbush 4.1.0`, `lru-cache 5.1.1`, `lucide-react 1.91.0`, `picocolors 1.1.1`, `potpack 1.0.2, 2.1.0`, `quickselect 2.0.0, 3.0.0`, `semver 6.3.2, 7.8.6`, `supercluster 9.1.0`, `tinyqueue 3.0.0`, `yallist 3.1.1`.

**Apache-2.0** (13): `@img/sharp-darwin-arm64 0.35.6`, `@playwright/test 1.65.1`, `@swc/core 1.16.22`, `@swc/counter 0.1.3`, `@swc/helpers 0.5.24`, `@swc/types 0.1.28`, `baseline-browser-mapping 2.11.35`, `class-variance-authority 0.7.1`, `detect-libc 2.1.2`, `playwright 1.65.1`, `playwright-core 1.65.1`, `sharp 0.35.6`, `web-vitals 6.2.1, 6.2.3`.

**BSD-3-Clause** (8): `@mapbox/vector-tile 2.0.5, 3.0.0`, `@protomaps/basemaps 5.7.2`, `intl-messageformat 12.1.5`, `maplibre-gl 6.20.0`, `pbf 4.0.2, 5.1.2, 5.2.1`, `pmtiles 3.2.1, 4.5.0`, `protomaps-leaflet 5.1.0`, `source-map-js 1.3.0`.

**BSD-2-Clause** (3): `@mapbox/tiny-sdf 2.3.0`, `@mapbox/unitbezier 1.0.0`, `leaflet 1.9.4`.

**(Apache-2.0 AND MIT)** (1): `posthog-js 1.457.5`.

**(MIT OR Apache-2.0)** (1): `@maplibre/mlt 1.3.0`.

**(MPL-2.0 OR Apache-2.0)** (1): `dompurify 3.5.1`.

**0BSD** (1): `tslib 2.9.1`.

**Apache-2.0 AND MIT** (1): `@swc/core-darwin-arm64 1.16.22`.

**CC-BY-4.0** (1): `caniuse-lite 1.0.30001823`.

**LGPL-3.0-or-later** (1): `@img/sharp-libvips-darwin-arm64 1.3.5`.
