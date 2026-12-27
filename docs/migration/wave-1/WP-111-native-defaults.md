# WP-111 — a server answers from HOMI's own data

Depends on: WP-108, WP-110. Decisions: DEC-154, DEC-158. Source: `docs/launch/plan.md` §4.

## Decided by the lead

- **V1. The default driver of all twelve features is `native` on `staging` and `production`.** On a developer's machine, in the
  tests and in CI it stays `stub`. `sources:reset` on a server is now a safe way back. The drivers `stub` and `legacy` stay in the
  code; nothing was removed.
- **V2. No «Перевести» without a translation.** `GET /reference` says `translation_enabled`; it is `false` while the driver of
  `source.listings.translation` is `native`. The Mini App hides the button then, and also when the field is missing.
- **V3. `launch:check` has row 15, the listing intake:** a collector with a valid token that pushed within 3 hours, no failed
  event, a host for photos, repeats joined, channel listings in the feed.
- **V4. `landing:refresh` asks the old site for nothing** while the landing is on `native`.
- **V5. The launch documents** (`rollback.md`, `watch-log.md`, `go-record.md`, `checklist.md`) speak of the collector instead of
  the old product and its relay.

## What a deploy of it changes

A server without stored source rules answers all twelve methods from its own database at once: the reference, the lists and the
landing. Without listings they are empty, not `503`. `homi-deploy` loads the reference in the same run. The boundaries are still
loaded by hand (`geo:load-boundaries`).

## Left open

- `security:check` asks for `LEGACY_SERVICE_KEY` only while a default or a rule names `legacy`: none does on a clean server.
- The table "Production before the legacy key" of `deployment.md` describes the state before this package.
