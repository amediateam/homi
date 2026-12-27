# WP-108 — signals of the listing intake

Depends on: WP-105. Source: `docs/launch/plan.md` §4.

A collector that goes silent, refused items, failed events and photos that are not copied must reach the operator without
anybody looking for them.

## Decided

- **G1. Counters after the commit.** `intake_items_total` (by status, never for a repeated request), `intake_events_total`
  (by result) and `channel_photos_total` (by result) are written once the outcome is stored. A push writes its zeros too, so
  that the first refusals are a growth for Prometheus.
- **G2. Results of an event** are a closed list: `published`, `failed`, `stale` (a newer version came first) and the reasons
  of `ChannelListingWriter`. A new reason needs its line in `IntakeSignals::SKIPPED`; until then it counts as `other`.
- **G3. Gauges every minute** (`metrics:intake`): the age of the last push per source, events waiting over 5 minutes, events
  failed, photos of active listings waiting over 30 minutes, listings in the feed. All read an existing index.
- **G4. A source that is switched off** gets the age `-1`, or its last age would raise the alert for ever. A source that never
  pushed has no age.
- **G5. The label `source`** holds the code of the source. The guard of `MetricLabels` stays: a code with four digits in a row
  is refused, and the job fails loudly after it wrote the other gauges.
- **G6. Alerts:** `HomiIntakeSilent`, `HomiIntakeRejected`, `HomiIntakeEventsStuck`, `HomiChannelPhotosStuck`, production only
  ([monitoring](../../infrastructure/monitoring.md)).
- **G7. `intake:status`** prints today (Asia/Tashkent) and the last 24 hours. Events and photos are those that came in the
  period, with their state now. No channel, post, author or text.

## Left open

- The rules are not on the server yet: `promtool check rules`, then the steps of the monitoring page (production track).
- The thresholds are guesses until a collector pushes real volumes. Nights are not left out of the 3 hours of silence.
- `channel_listing_merges` has no index on `merged_at`: `intake:status` reads the open merges once per run.
- `docs/launch/watch-log.md` gets its row with WP-111.
