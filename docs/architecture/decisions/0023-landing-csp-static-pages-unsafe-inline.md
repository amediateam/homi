# ADR-0023: Landing CSP — static, cached pages with `'unsafe-inline'` scripts (DEC-08)

- Status: Accepted
- Date: 2026-12-16
- Deciders: developer (answer to DEC-08, 2026-12-16); development track (spike and security review)
- Source:
  - `docs/migration/wave-1/WP-61-landing-pages.md` ("Decided by the lead", D17);
  - `docs/migration/10-target-architecture.md` (DEC-08);
  - SEC-REQ-031 and Q-SEC-013 of `docs/migration/16-security-review.md`;
  - `frontend/landing/node_modules/next/dist/docs/app/guides/content-security-policy.md`;
  - `…/api-reference/functions/cacheLife.md`.

  It answers KV-FE-006 and Q-SEC-013, and differs from ADR-0020 (the Mini App) on purpose.

## Context

The landing (`frontend/landing`, Next.js 16.5.1 with `cacheComponents`) has hard requirements:

- unknown addresses answer a real `404`;
- the live numbers are in the server HTML, readable without JavaScript;
- the owners' pages and links follow a backend flag within five minutes (about ten behind a shared cache);
- end-to-end runs report zero CSP violations.

SEC-REQ-031 left three options open: nonce with dynamic rendering, hash-based SRI, or `'unsafe-inline'` as a recorded
residual risk.

A spike (2026-12-15/16) built each option on a three-locale prototype with `next build && next start` and measured it
in Chromium. The prototype had `use cache` data with `cacheLife({ stale: 300, revalidate: 30, expire: 3600 })`, a
catch-all 404, and an owners' page behind a flag. The lead re-checked the rows marked ✓.

| Option | `/` | Unknown path | 404 body without JS | Owners' page after the flag goes off | CSP violations | TTFB `/` (median) |
| --- | --- | --- | --- | --- | --- | --- |
| **A** — CSP in `next.config.ts` `headers()`, `'unsafe-inline'` scripts | prerendered, `s-maxage` + `stale-while-revalidate` | `404` + `noindex` ✓ | blank Next error shell ✓ | per page, after traffic, bounded by `expire` | 0 | 2.1 ms |
| **B** — nonce from `proxy.ts`, documents per request | `private, no-store` | **`200`** + `noindex` (status sent before `notFound()`) | blank | 10 s, but the status stays `200` | 0 | 5.9 ms |
| **A3 / B3** — A or B, plus `proxy.ts` deciding the 404 | as A / as B | `404`, localized body | localized | 20 s / under 10 s | 0 | — |
| **S** — A3 plus `experimental.sri`, `script-src 'self'` | as A | `404` | localized | — | **every inline script blocked; no hydration** ✓ | — |

- **Why S fails.** Next's inline Flight scripts carry page data. Between counts 4 711 and 5 001, one of the eleven
  inline scripts of `/` changed ✓. Four of the eleven differ between `/` and `/uz/`. A static hash list cannot cover
  them, and SRI covers external chunks only.
- **Why A3 and B3 cost too much.** They need machinery in `proxy.ts`:
  - a hand-kept route list;
  - a per-process memo of the owner flag;
  - a fetch of the landing's own 404 page on every miss;
  - a marker header that any client can forge, needed because a rewrite runs the proxy twice.

  The review found four risks in that machinery. `NextResponse.rewrite(url, { status: 404 })` ignores the status.

## Decision

Option **A**, built in WP-61 part A2:

1. **One policy, set in `next.config.ts` `headers()` from `lib/security-headers.ts`, no nonce.** It is the policy of
   the WP-61 specification ("Head, robots, headers"):
   - `script-src 'self' 'unsafe-inline'`, with `'unsafe-eval'` only in development;
   - `object-src 'none'`, `base-uri 'none'`, `form-action 'self' https://t.me` and `frame-ancestors 'none'`;
   - a narrow `img-src` (the media host).

   `posthog-js` is bundled, so part C adds only its ingestion host to `connect-src`. Every response gets exactly one
   policy string.
2. **Documents are prerendered and cached.** No document reads `headers()`, `cookies()` or a nonce.
3. **One cache profile for the landing's data and documents:** `{ stale: 300, revalidate: 60, expire: 300 }`.
   - `expire: 300` is the smallest value that stays in the prerender (`cacheLife.md`, "Prerendering behavior").
   - It bounds the owner flag and the numbers to five minutes in Next. A shared cache in front that honours the
     `s-maxage=60, stale-while-revalidate=240` Next derives from it may store an entry Next served stale and keep it
     for up to five more minutes, so the bound there is about ten minutes (WP-61 H5). The production track puts no
     shared cache in front of the landing's documents, or accepts ten minutes.
4. **The 404 comes from routing:** `notFound()` and the catch-all, with `noindex,follow`, and no proxy self-fetch.
   - With JavaScript the 404 page shows its localized text and links.
   - Without JavaScript its body is blank. That is a known gap, accepted because the specification requires the
     status, not the body.
5. **Locale routing uses next-intl.** The landing's own proxy adds no internal marker headers.
6. **Injection points stay closed by code and tests:**
   - `t.rich` tags map to fixed components (`b`, `br`), and there is no raw HTML;
   - JSON-LD is serialized with `<` escaped as `<`;
   - visitor input reaches pages only as normalized text: `?s=` and `?utm_source=` as `[a-z0-9_-]`, `?lang=` as one
     of three values;
   - the showcase form's no-JS `303` goes to a destination the server builds.

## Residual risk (recorded per SEC-REQ-031)

The policy permits inline scripts, because Next's inline Flight scripts change with the page's data. A future markup
injection could therefore run JavaScript with the landing origin's privileges. The landing has no accounts, no
first-party application cookies and no forms that take personal data, so such a script could:

- change the page;
- redirect visitors;
- forge analytics.

It could not take over a session. The risk is bounded by these measures:

- the injection points of decision 6 are closed by code and tests;
- `object-src 'none'`, `base-uri 'none'`, `form-action` and `frame-ancestors 'none'` block plugin, base-URL, form and
  framing attacks;
- PostHog is treated as trusted code;
- the CSP end-to-end run fails on any violation.

If the landing ever gains accounts, cookies of its own or personal-data forms, this decision is revisited in favour
of nonces with request-time rendering, as in ADR-0020.

## Consequences

- **Speed and caching.** Documents stay prerendered and CDN-cacheable: the measured TTFB was about a third of B's,
  and there is no per-request render.
- **Freshness.** A change of the owner flag or of the numbers reaches visitors within five minutes, or about ten with a
  shared cache in front (decision 3); after that, an idle page's first request waits for fresh data, at most the
  loader's 3 s.
- **Rendering mode.** The landing and the Mini App now render differently: the Mini App uses nonces and request-time
  rendering (ADR-0020), the landing does not.
- **Trusted Types** (`require-trusted-types-for 'script'`) is not enabled now. It needs an audit of Next's and
  PostHog's DOM sinks and can be added later without changing this decision.

## Alternatives considered

- **B, nonce with request-time rendering.** Rejected:
  - unknown addresses and disabled owner pages answer `200`, because the status is committed before streaming;
  - there is no document cache;
  - a real 404 would need B3's proxy machinery.
- **A3 or B3, the proxy decides the 404.** Rejected: the proxy machinery listed in the context, with its four review
  findings. The gain is a 404 body without JavaScript, which the specification does not require.
- **S, hash-based SRI.** Not viable: it blocks every inline script on every page, and no page hydrates.
