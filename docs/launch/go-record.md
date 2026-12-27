# Go or no-go record (WP-71)

The form of the launch decision of Wave 1, for **production**. No decision has been taken: only who decides is filled in. The head of HOMITECH and the developer of the production track fill it in together, from [the launch checklist](checklist.md). Write no secret and no personal data here: names of people and roles only.

## 1. Decision

| Field | Value |
|---|---|
| Date and time (UTC) | |
| Decision: go or no-go | |
| Commit on production | |
| Collectors that push, listings in the feed (`php artisan intake:status`) | |
| Who decides | the head of HOMITECH, who is also the developer of the development track (DEC-141). The product owner and the lead of an incident are the same person: the lead's reading, which that person can reverse |
| Who is on duty | the same person alone: support, moderation of the owners' listings, the walk through the screens, the watch of the first weeks (DEC-143) |
| Who took part | |
| Start of the 14 days of watch | |
| Next look, if it is no-go | |

## 2. Lines accepted with a remark

A line of the checklist that is not green, and why the launch goes on without it. The items of `25` §14 cannot be waived by the developers alone: the head of HOMITECH accepts them, by name of the role.

| Line of the checklist | What is missing | Why it is accepted | Accepted by | Who closes it, until when |
|---|---|---|---|---|
| | | | | |
| | | | | |
| | | | | |

## 3. Flags that are on

One row for each behaviour flag that is on at the deployed commit. Where to read them: line 14 of the checklist.

- A `bot.devNNN` flag needs its name in the first column exactly as `launch:check` takes it: `php artisan launch:check --approved=devNNN`.
- Five flags of the Mini App were on by default on 2026-12-24 (DEC-58). Read the files again at the deployed commit and correct the table.
- **The five still need the approval** of the head of HOMITECH: DEC-58 made them the default and named no approver.

| Flag | Where | Why it is on | Approved by | Date |
|---|---|---|---|---|
| `dev010AgentMarkedToast` | `frontend/app/lib/flags.ts` | default by DEC-58 | | |
| `dev014TashkentDates` | `frontend/app/lib/flags.ts` | default by DEC-58 | | |
| `dev016ErrorToastOnFailure` | `frontend/app/lib/flags.ts` | default by DEC-58 | | |
| `dev017PetsLongRentOnly` | `frontend/app/lib/flags.ts` | default by DEC-58 | | |
| `dev051RentedUndo` | `frontend/app/lib/flags.ts` | default by DEC-58 | | |
| | | | | |

## 4. Switches at the moment of the decision

Write the state, never a secret value.

| Switch | State | Read with | Who, when |
|---|---|---|---|
| Source rules of the twelve features | | `php artisan sources:list` | |
| `SOURCES_ALLOW_STUB` | | `launch:check` row 1 | |
| `CONTACT_SOFT_LIMIT`, `CONTACT_HARD_LIMIT` (decided: 30 and 60, DEC-138) | | the server's env; `security:check` names a missing one while the cabinet is on | |
| `BOT_RICH_CARDS` (decided: off until the pass on real devices) | | `GET /api/v1/reference`: `rich_cards_enabled` | |
| `RADAR_CREATION_ENABLED`, `RADAR_MATCHING_ENABLED`, `RADAR_STARTER_ENABLED`, `RADAR_REQUIRE_CHAT` | | `launch:check` row 4 | |
| Pause of the sends | | `php artisan delivery:pause status` | |
| `TELEGRAM_BROADCAST_ENABLED` | | `launch:check` row 10 | |
| Free text; voice; provider and model | | `launch:check` row 10 | |
| `ACCESS_MODE`, `ACCESS_PAUSED` | | `launch:check` row 13 | |
| `OWNER_LISTINGS_PUBLIC` | | `launch:check` row 12 | |
| `META_ADS_ENABLED` (decided: off at the launch) | | the server's env | |
| `MATCHING_ENABLED`, `INTAKE_MEDIA_HOSTS` | | `launch:check` row 15 | |

### The owner cabinet

WP-89 ("Switching the cabinet on") asks for the date and the gates here.

| Field | Value |
|---|---|
| `OWNER_CABINET_ENABLED` on production: on since | |
| Gates 1 to 7 of `25` §5, each with its proof | |
| Written go of the head of HOMITECH (link) | |
| First listing of a real owner seen in the feed (date) | |
| First request answered through the bot (date) | |

## 5. Blockers

What stands in the way of a go.

| Blocker | Line of the checklist | Owner | Until when | Closed on |
|---|---|---|---|---|
| | | | | |
| | | | | |
| | | | | |

## 6. Announcement

| Field | Value |
|---|---|
| Texts approved, by whom | ru: the head of HOMITECH, 2026-12-24 (DEC-149). uz: |
| Uzbek proofread, by whom | |
| English read (after the launch, DEC-149), by whom | |
| Day and hour agreed with the operator | |
| Posted on | |
| Repeated on | |
| If it waits: why, and who follows it up | |

## 7. The last short pass on production

After the decision, with test accounts. No personal data in a screenshot.

| Step | Date, who | Screenshot (link) |
|---|---|---|
| `/start` | | |
| A listing card in the chat | | |
| A radar saved | | |
| The Mini App opened from the bot | | |
| The landing's button into the bot | | |

## 8. Emergencies

Stubs allowed again on a server, or another step outside [the rollback procedure](rollback.md).

| Date and time (UTC) | What | Who decided | Undone on |
|---|---|---|---|
| | | | |

## 9. Signatures

| Role | Name | Date |
|---|---|---|
| Head of HOMITECH: product owner and developer of the development track | | |
| Developer, production track | | |
