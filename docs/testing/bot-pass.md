# Bot pass inside Telegram

The record of the manual end-to-end pass of the HOMI Telegram bot (step 10 of
[`WP-58-bot-profile-tests.md`](../migration/wave-1/WP-58-bot-profile-tests.md), "The pass inside Telegram", DEC-43,
DEC-45). This document is separate from WP-33's Mini App pass
([`wave-1-telegram-pass.md`](wave-1-telegram-pass.md)) and stays empty until the pass runs on staging first, then on
production after the same commit is deployed there.

Test accounts only: never put a real user's data, phone number, Telegram ID, name, username or bot token in any
screenshot, note or capture (SEC-REQ-047). There is no tunnel and no pass on a local bot (DEC-45).

## Preconditions (L10)

The pass waits for the deploy and for the production track's gates of WP-57, WP-58 and WP-89 on the target
environment (staging first, then production):

1. **Profile sync and BotFather (WP-58):**
   - `TELEGRAM_SUPPORT_USERNAME` is set in the server environment (U8).
   - The production track ran `php artisan telegram:profile diff`, set `TELEGRAM_PROFILE_SYNC_ALLOWED=true` in the
     environment's vault, ran `php artisan telegram:profile sync --approved --by=<operator>`, set
     `TELEGRAM_PROFILE_SYNC_ALLOWED=false` back in the vault, recorded both vault changes, and confirmed a second
     `php artisan telegram:profile diff` exits `0` (V18).
   - Manual `@BotFather` settings from [`telegram-webhook.md#bot-profile`](../infrastructure/telegram-webhook.md#bot-profile)
     are in place: avatar (BOT-009), description picture (TXT-BOT-002), Main Mini App URL
     (`https://app.staging.homi.uz/` on staging, `https://app.homi.uz/` on production; BOT-005), and privacy policy
     link (BOT-006).
2. **WP-57 production gate (radars switched on, DEC-51):**
   - WP-57's additive migrations (`broadcasts`, `broadcast_recipients`, `listing_marks.taken_down_at`) are applied.
   - Horizon runs `supervisor-delivery` for the `notifications` queue and the scheduler runs every minute.
   - `RADAR_CREATION_ENABLED=true` and `RADAR_MATCHING_ENABLED=true` are switched on together (with
     `RADAR_STARTER_ENABLED=true` and `RADAR_REQUIRE_CHAT=true`), staging first, and on production only after WP-57's
     staging checks pass.
3. **WP-89 production gate (owner cabinet switched on, DEC-81):**
   - WP-89's additive migrations (`bot_notices`, `bot_notices.is_photo`) are applied.
   - `OWNER_MODERATOR_IDS` is set and each listed operator has pressed Start in that environment's bot.
   - The Main Mini App URL is configured in `@BotFather` so `startapp` buttons (`o_<id>`, `c_<number>`) open the
     cabinet flows.
   - Gate 5 of `25` §5 holds (no phone number in observability tools), `OWNER_CABINET_ALLOWED_IDS` (test accounts on
     staging) and `OWNER_CABINET_ENABLED=true` are enabled per WP-89's switch-on procedure (on production only once
     all gates of `25` §5 are closed and the product owner gives the go).

## Scenario blocks

Lines are not copied here: each block links directly to the acceptance checklist of its owning package. Run each
required client across `ru`, `uz` and `en` (switching language in the bot or client as each checklist requires).

| Block | What is checked | Source checklist | Clients |
| ----- | --------------- | ---------------- | ------- |
| Profile | Name, description, picture, bio, menu button, command menu in three languages, Main Mini App, privacy link, inline mode off, groups off, avatar | [`WP-58`](../migration/wave-1/WP-58-bot-profile-tests.md#acceptance-checklist) & [`telegram-webhook.md#bot-profile`](../infrastructure/telegram-webhook.md#bot-profile) | iOS, Android, Desktop, Web |
| Start and commands | `/start`, payloads, hand-off, language switch and per-chat command menu sync, `/app`, `/help`, `/ping`, unknown input | [`WP-52`](../migration/wave-1/WP-52-bot-start-commands.md#acceptance-checklist) | iOS, Android, Desktop, Web (payloads on one) |
| Cards and `/fav` | Cards, card buttons, `📞 Показать номер`, `/fav`. On production, every button that writes (`📞 Показать номер`, «Уже сдано», «Это риелтор», the hide rules) runs only on a native listing owned by a test owner account | [`WP-53`](../migration/wave-1/WP-53-bot-cards.md#acceptance-checklist) | iOS, Android, Desktop, Web (photo cards and `web_app` buttons differ per client) |
| Radar wizard | Wizard, three deal branches, review, save, starter list, first-radar tip | [`WP-54`](../migration/wave-1/WP-54-bot-radar-wizard.md#acceptance-checklist) | iOS and Android in full; Desktop and Web: one branch |
| Free text, voice and `/subs` | Free text, voice, `/subs`, radar card, found poll, edit | [`WP-55`](../migration/wave-1/WP-55-bot-radar-screens.md#acceptance-checklist) | iOS, Android, Desktop, Web (voice on a phone) |
| Settings, owner and privacy | `/settings`, `/owner`, `/privacy`, data deletion | [`WP-56`](../migration/wave-1/WP-56-bot-settings-owner-privacy.md#acceptance-checklist) | iOS, Android, Desktop, Web (contact share on a phone; Desktop and Web cannot share a contact the same way) |
| Sending | Push, digest, quiet hours, withdrawn card, broadcast (staging only, sent only to test accounts) | [`WP-57`](../migration/wave-1/WP-57-bot-sending.md#acceptance-checklist) | One phone |
| Owner cabinet — phone | `requestContact` / `/start owner_phone` confirmation, rejections, `/start owner_new` (behaviour, no legacy parity) | [`WP-88`](../migration/wave-1/WP-88-bot-owner-phone.md#acceptance-checklist) | One phone (plus older client / chat prompt fallback if available) |
| Owner cabinet — requests and moderation | `rq` owner request/answer flow, seeker outcomes (`given`, soft refusal, flat let, expired), native cards, `mo` operator notices (behaviour, no legacy parity) | [`WP-89`](../migration/wave-1/WP-89-bot-requests-switch-on.md#acceptance-checklist) | One phone (owner, seeker and operator test accounts) |

## How to run and sign off

1. **Order:** staging first, then production on the same deployed commit. The developer who holds the relay runs the
   pass with their own test accounts after the production track deployed and synced the profile.
2. **Production safety rules (V17, V18):**
   - On production, run every card button that writes — `📞 Показать номер`, «Уже сдано», «Это риелтор» and the hide
     rules — **only on a native listing owned by a test owner account**. One exception (DEC-151): `📞 Показать номер` may
     be pressed on a real listing to prove that numbers of the legacy source arrive; the number is not written down, not
     called and not in a screenshot, only the listing's number and the date are recorded. Never mark or vote on a third
     party's listing on production. With no test listing, mark those lines `n/a — skipped on production` and say so in
     the production sign-off.
   - On production, run the data-deletion line (`/privacy` → delete my data) only with a throw-away account.
   - **Broadcasts are staging only, and sent only to test accounts.** Do not send a service-news broadcast on
     production (mark the broadcast line `n/a — skipped on production` in notes).
3. **Screenshots and retention (V17):**
   - Before upload, redact from every screenshot each phone number, name, Telegram ID, username and token, and every
     listing photo that shows a person or a document.
   - Store screenshots only in the run's private folder of the team drive. The reviewer deletes them **90 days after
     their sign-off**.
4. **Action-log verification (staging):** after the staging pass, inspect a sample of `user_action_log` rows for the
   pass accounts and confirm that all bot event groups (`bot_started`, `bot_command`, `bot_callback`, `bot_radar_*`,
   `bot_card_opened`, `bot_card_action`, `bot_alert_*`, `bot_language_switched`, `bot_owner_*`, `bot_found_answered`,
   `bot_text_parsed`, `bot_request_answered`, plus `contact_disclosed` for shown numbers) appear with no user text,
   phone, name or Telegram ID in any property.
5. **Failures:** log an issue for every failed line. The issue links to the screenshot in the drive folder and never
   attaches the image. Fix it in the owning package (a small PR with
   its transcript) and re-run that block. WP-58 is not `DONE` with an open failed line unless the reviewer accepts it
   in writing as a visual difference (DEC-46).
6. **Sign-off:** tick and sign the acceptance checklists of WP-52 … WP-58 (and WP-88, WP-89 for the cabinet blocks)
   and enter each completed environment run in [`verification-log.md`](verification-log.md).

## Staging

### Runs

| Date | Bot | Build (commit) | Client and version | Locale | Scenario block | Pass / Fail | Screenshot | Notes |
| ---- | --- | -------------- | ------------------ | ------ | -------------- | ----------- | ---------- | ----- |

### Sign-off

- **Preconditions verified (profile vault toggle on→sync→off recorded, diff = 0, WP-57 gate, WP-89 gate):**
- **Broadcast sent only to test accounts:**
- **Screenshots redacted (no phones/names), stored in run's private team-drive folder, 90-day deletion scheduled:**
- **Action-log sample checked (no PII / texts in properties):**
- **Verification log entry:**
- **Operator:**
- **Reviewer:**

## Production

### Runs

| Date | Bot | Build (commit) | Client and version | Locale | Scenario block | Pass / Fail | Screenshot | Notes |
| ---- | --- | -------------- | ------------------ | ------ | -------------- | ----------- | ---------- | ----- |

### Sign-off

- **Preconditions verified (profile vault toggle on→sync→off recorded, diff = 0, WP-57 gate, WP-89 gate):**
- **Production safety confirmed (`📞 Показать номер` only on test owner's native listing, throw-away account for deletion, no broadcast sent):**
- **Screenshots redacted (no phones/names), stored in run's private team-drive folder, 90-day deletion scheduled:**
- **Verification log entry:**
- **Operator:**
- **Reviewer:**
