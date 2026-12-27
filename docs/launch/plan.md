# Launch plan: HOMI on its own listings

Written on 2026-12-27 after DEC-154 (nothing more from the old product) and DEC-158 (the launch waits for the listings of
the channels). It replaces the path to the launch of [`25-wave-1-plan.md`](../migration/25-wave-1-plan.md) and
[WP-71](../migration/wave-1/WP-71-launch.md) wherever they rely on the old product. What has to be proven on production
stays in [the checklist](checklist.md), the decision in [the go record](go-record.md). There is no date: the launch is
declared when the checklist is green (DEC-152).

## 1. What the launch is

A person opens the bot or the Mini App and searches fresh listings of the open Telegram channels of Uzbekistan and of
HOMI's owners, gets new ones by radar and reaches the author. Both kinds come from HOMI's own database.

In the launch: search, map, card, contact, favourites, radars, the bot, the owner cabinet, the landing. Off, by decision:
Meta ads, the support bot, the `rich` card, the language model with voice and translation (DEC-139, DEC-142, DEC-152).
Dropped with the old product: the relay of requests (WP-87), the service key, the photo proxies, the release intakes.

## 2. Where we stand

| Part | State on 2026-12-27 |
|---|---|
| Mini App, bot, radars, owner cabinet, landing | built and on `main`; never seen by a user inside Telegram on a server |
| Intake, publication, photo copies, repeats, medians | built (WP-102 to WP-105); tried with synthetic listings only |
| Reference data of the whole country and the boundaries | on `main` (WP-96 to WP-99); the servers answer `503` or demo data until `source.reference` is `native` |
| `telegram.uz` | **does not push yet**, and has no production deployment that HOMI knows of. The audit of 2026-11-08 found no push, districts of the city of Tashkent only and no rent term ([intake sources](../api/intake-sources.md)). This is the longest path of the plan |
| Servers | both run the build of 2026-12-26: no bot tokens, no scheduler, no listings. The production site is open to search engines and its buttons lead to a silent bot |

## 3. The stages

Stages 1, 2 and the packages of section 4 run at the same time. Stage 3 starts with the first push.

### Stage 1. The servers get the intake (development track)

1. Deploy `main` with WP-105 to staging, then to production: a backup first, then the four migrations of 2026-12-27.
2. `source.reference` and `source.cities` to `native` on both: with `sources:set`, or by the default once WP-111 is deployed. A collector takes its city codes from
   `GET /api/v1/reference`, so this comes before the first push. Then `geo:load-boundaries`.
3. Settings: `AUTHOR_KEY_SECRET` is read back as present, `MATCHING_ENABLED=true`, `INTAKE_MEDIA_HOSTS` as soon as the
   collector names its photo host.
4. The listing features to `native` too, once WP-105 runs there (the default since WP-111, the landing included): an empty feed instead of `503`. The silence of the two alerts
   about these answers ends on 2026-12-29 at 09:07 UTC. Before WP-111 the landing still answers `503`: extend the silence for it.

**Done when** `GET /api/v1/reference` answers `native` on both, `security:check` names no key of the intake, and
`launch:check` finds a boundary for the country and every city.

### Stage 2. The bot answers (needs the tokens)

Steps B7 to B10 and part C of [the deployment](../infrastructure/deployment.md#first-deploy-of-wave-1): the scheduler, the
webhook, the checks, the alerts. Before the webhook of production is set, `ACCESS_MODE` goes from `open`, which step B2 wrote, to
`private`, with the team's accounts in `ACCESS_OWNER_TELEGRAM_IDS`: production stays closed to strangers until stage 6.

**Done when** `/start` is answered on both servers by the bot of that environment and `telegram:health` exits 0.

### Stage 3. The first real listings on staging (needs `telegram.uz`)

1. `intake:token telegram_uz` on staging; the token goes to the maintainer outside the repository.
2. Ten listings by hand, then one channel, then all channels, then the backfill of approved listings.
3. Channels of one city that never name it get it once with `intake:channel --city`.
4. Read real listings beside their posts and fix what differs. Then let the pushes run for seven days.

| Gate | Passes when |
|---|---|
| Items refused by the contract | at most 2 of 100, each reason understood |
| Approved offers that do not show (no city, no price rule, no reason) | at most 10 of 100, each reason named |
| Photos | at least 95 of 100 sent photos are copied |
| Card against post, 200 listings read by a person | deal, city, price and rooms right in at least 190 |
| Phones | none readable in those 200 cards and texts |
| Repeats, 100 joined pairs read by a person | no wrong pair of two different flats |
| Removal | a post deleted in Telegram leaves the feed within an hour; `intake:remove-phone` and `intake:channel --opt-out` were each used once on real rows, with their time |
| Silence | no gap in the pushes that nobody can explain, for seven days |

The numbers are the lead's proposals. Nothing was measured, and they are corrected after the first week.

### Stage 4. Staging as on the day of the launch

1. All twelve features on `native` and `SOURCES_ALLOW_STUB=false`; the demo marker shows nowhere.
2. Radars on ([WP-57](../migration/wave-1/WP-57-bot-sending.md#switching-radars-on-dec-51)), the owner cabinet on for test accounts.
3. The passes inside Telegram on iOS, Android, Desktop and Web, and of the bot; an instant card, a digest and a release
   after quiet hours seen; the switch drills of [the rollback](rollback.md#6-drills).

**Done when** both pass records are signed and no blocking defect is open.

### Stage 5. Production fills up, closed to strangers

1. The collector gets a production token and pushes there as well; backfill; the gates of stage 3 once more, on a sample of 50.
2. All features on `native`, radars and cabinet on, for the team's accounts only (`ACCESS_MODE=private`).
3. A restore drill with the new tables; the scan of the logs; the time of one `--opt-out` with real volumes.

**Done when** seven days pass without an unexplained alert and every line of the checklist but the last ones is green.

### Stage 6. Go

The head of HOMITECH signs the go record. `ACCESS_MODE=open`. A last look at the bot, the Mini App and the landing, then the
announcement in HOMI's own places. A post in the old bot is not a condition.

### Stage 7. The first 14 days

The [watch log](watch-log.md) every day; the closing review ends the wave.

## 4. What is still to be written

| Package | What | Why before the launch | Needed for |
|---|---|---|---|
| WP-107 | Privacy texts and the way out | The approved texts say that HOMI does not store the listings, phones and photos of the channels. Since WP-103 it does. New wording in three languages for the bot and the site, what is stored and how long, how an author or a channel leaves; the steps for the person on support. The head of HOMITECH approves it | the first real listing on **production** (stage 5) |
| WP-108 | Signals of the intake | Nobody is told when a collector goes silent, items are refused, events fail or photos stop. Metrics, alerts, one command with the day's numbers | stage 3 |
| WP-109 | Cards already sent | `RecheckDeliveredListings` works for the old source only: a card in a chat stays "open" after a channel listing left. The privacy text promises the edit | stage 4 |
| WP-110 | The landing over channel listings | Its numbers, pins and showcase count the owners' listings only, so the page would look empty | stage 4 |
| WP-111 | `native` as the default of a server | The defaults of the twelve features; no translate button where there is no translation; `launch:check` looks at the intake; `rollback.md`, `watch-log.md` and the go record without the old product | stage 4 |

Not before the launch: a review queue for doubtful repeats, a model that tells owners from realtors (the collector's role is
shown until then), translation, phones inside pictures.

## 5. Who owes what

| Who | What | Blocks |
|---|---|---|
| Maintainer of `telegram.uz` | the client of [the intake](../api/intake.md), a public HTTPS host for photos, events for edits and removals, the rent term, city codes of the whole country, the list of channels, a production deployment; the date of the first test push | stage 3 |
| Head of HOMITECH | the tokens of both bots | stage 2 |
| | the numeric Telegram id of the person on duty | stage 2: alerts and moderation |
| | the reading of the Uzbek privacy text of WP-107 (the Russian one is approved, DEC-159) | stage 5 |
| | the status of Yangi Toshkent: it is a district of the city of Tashkent now. After the first real listings a change means moving rows | stage 3 |
| | the logo, two public PostHog keys, the reading of the Uzbek texts, a copy of the servers' settings in the password manager | stage 6 |
| Development track | stages 1, 4 and 5, WP-107 to WP-111, HOMI's own map file | |

## 6. Risks

| Risk | What we do |
|---|---|
| `telegram.uz` is late or its data is poor | stage 3 starts with ten listings, not with the finished client. Everything else goes on meanwhile. The launch waits (DEC-158) |
| Regions without channels: HOMI launches with the whole country (DEC-155) | the list of cities shows its real counts, so an empty one is visible. After the backfill the head of HOMITECH sees the count of each region and decides whether the thin ones stay in the list |
| An author or a channel demands removal | WP-105 erases at once; WP-107 tells people where to write; the person on duty has the steps |
| The law on personal data (ЗРУ-547): HOMI now stores phones of people who never signed up, outside the country | the risk was named and taken for users' data (DEC-140); it grows with this data. For the head of HOMITECH to weigh with WP-107 |
| One source | the intake takes any collector with a token; a second one needs no code |
| One person does support, moderation and the watch (DEC-143) | alerts come first (WP-108), daily numbers from one command |
