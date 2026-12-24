# Go or no-go record (WP-71)

The form of the launch decision of Wave 1, for **production**. It is **empty**: no decision has been taken. The product owner and both developers fill it in together, from [the launch checklist](checklist.md). Write no secret and no personal data here: names of people and roles only.

## 1. Decision

| Field | Value |
|---|---|
| Date and time (UTC) | |
| Decision: go or no-go | |
| Commit on production | |
| Pinned legacy release (Mini App, landing) | |
| Who took part | |
| Start of the 14 days of watch | |
| Next look, if it is no-go | |

## 2. Lines accepted with a remark

A line of the checklist that is not green, and why the launch goes on without it. The items of `25` §14 cannot be waived by the developers alone.

| Line of the checklist | What is missing | Why it is accepted | Accepted by | Who closes it, until when |
|---|---|---|---|---|
| | | | | |
| | | | | |
| | | | | |

## 3. Flags that are on

One row for each behaviour flag that is on at the deployed commit. Where to read them: line 14 of the checklist.

- A `bot.devNNN` flag needs its name in the first column exactly as `launch:check` takes it: `php artisan launch:check --approved=devNNN`.
- Five flags of the Mini App were on by default on 2026-12-24 (DEC-58). Read the files again at the deployed commit and correct the table.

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
| `RADAR_CREATION_ENABLED`, `RADAR_MATCHING_ENABLED`, `RADAR_STARTER_ENABLED`, `RADAR_REQUIRE_CHAT` | | `launch:check` row 4 | |
| Pause of the sends | | `php artisan delivery:pause status` | |
| `TELEGRAM_BROADCAST_ENABLED` | | `launch:check` row 10 | |
| Free text; voice; provider and model | | `launch:check` row 10 | |
| `ACCESS_MODE`, `ACCESS_PAUSED` | | the production track | |
| `OWNER_LISTINGS_PUBLIC` | | the production track | |
| `META_ADS_ENABLED` | | the production track | |

### The owner cabinet

WP-89 ("Switching the cabinet on") asks for the date and the gates here.

| Field | Value |
|---|---|
| `OWNER_CABINET_ENABLED` on production: on since | |
| Gates 1 to 7 of `25` §5, each with its proof | |
| Written go of the product owner (link) | |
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
| Texts approved (ru, uz, en), by whom | |
| Proofread, by whom | |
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
| Product owner | | |
| Developer, development track | | |
| Developer, production track | | |
