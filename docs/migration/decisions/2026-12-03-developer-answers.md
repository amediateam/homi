# Developer's answers of 2026-12-03

Conventions: [`../README.md`](../README.md). This is the record of the question round held on 2026-12-03 for the
intake of the four legacy releases after the pin `index-YX9bFVws.js`: `index-D95lzbQ1.js`, `index-K96obfF-.js`,
`index-B8IA72mi.js` and `index-BWBs2Kjq.js` ([`../wave-1/baseline.md`](../wave-1/baseline.md)). The developer
(development track) answered each question; answers are quoted in Russian as the option chosen. They are **decisions
of the developer**, registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-118 …
DEC-120.

The developer asked whether the latest legacy changes had been taken into HOMI; they had not. The developer's words,
in order: «После WP-47 перенеси эти релизы»; after WP-47 was merged (#149), «да, переноси релизы». The releases were
compared with the built code and with the plan first (read only), then the questions were asked one at a time with
options. The option recommended to the developer was the first one each time, and each answer is that option.
Question 1 rested on a wrong premise of the integrator's, found while writing the specification; it was corrected and
asked again as 1a, whose answer stands.

## Answers

| # | Question | Answer | Recorded as | Note |
| - | -------- | ------ | ----------- | ---- |
| 1 | `index-D95lzbQ1.js` reports the no-access screen to the new legacy method `POST /api/noaccess`: the screen shown and each button pressed (to the bot / back / the post / support), with the refusal reason and the launch source. How does HOMI record it? | «Событие в /events (Рекомендуется)» | superseded by 1a | The question said that `POST /events` already lets a refused user through (`access:lenient`). It does not reach them: a refused sign-in answers `403` and issues no token (`backend/app/Services/Identity/TelegramSignIn.php:61-66`), `POST /events` needs one, and the Mini App closes its journal on `denied` (`frontend/app/features/shell/AnalyticsBoot.tsx:24-25`) |
| 1a | The correction: the user of the no-access screen has no token, so `POST /events` cannot carry their report. The record stays an event `no_access` of the journal; how does the client deliver it? | «Метод по initData (Рекомендуется)» | DEC-118 | A public method `POST /no-access`, verified by the launch's `initData` as the sign-in is, rate-limited, without a token; it writes the event `no_access` into the action log, for every reason including `blocked` and `paused`. WP-40's token model is unchanged. The other options were a narrow token issued with the refusal (a change of the sign-in contract and of WP-40's security model), the server recording only the show at the refused sign-in, and no record |
| 2 | `index-B8IA72mi.js` checks the rent in the owner form: «похоже, это сумы», «похоже, это цена продажи», «опечатка»; such a price counts as not filled in and keeps the listing from publishing. Legacy checks on the client only; its server takes any price. What does HOMI do? | «Клиент + сервер (Рекомендуется)» | DEC-119 | The client as legacy (WP-90); the server's publish (WP-84) refuses with `missing: price` on the same thresholds, so the rent of a published listing is always plausible (a draft keeps any price, as legacy's autosave sends it; a live edit of a published listing is refused the same way — WP-84, the integrator's reading) |
| 3 | The built Mini App code must catch up with the four releases in a new package, WP-90 (about 700 – 900 lines with tests). Where does it go in the queue? | «Сразу после переноса (Рекомендуется)» | DEC-120 | As WP-34 … WP-39: the intake, then WP-90, then WP-84 and the rest of the queue. The client's price thresholds come before the server's of WP-84 |

## What was not asked

- The method of 1a is native from the start (the action log exists since WP-47), so it comes with WP-90 and has no
  stub.
- `index-B8IA72mi.js` answers `409 {"detail": "duplicate"}` when a radar with the same filters exists, and keeps a
  plain `409` for the limit. HOMI's contract already separates the two: `POST /radars` answers `kind: existing` or
  `reactivated`, `PUT` and relax answer `409 radar_duplicate`, the limit is `409 radar_limit`, and the pair
  (`user_id`, `filters_hash`) is unique (WP-45). No question, no contract change.
- `index-K96obfF-.js` (re-tap refresh, the new pull-to-refresh) and the rest of `index-BWBs2Kjq.js` (the reload after
  a stale chunk, the PostHog filter) are taken as legacy has them, as DEC-93 ported the motion of `index-YX9bFVws.js`.
  HOMI is a Next.js app: the reload rests on Next's `deploymentId` and a guard of its own (WP-90).
- The three landing releases after the landing pin (`1f7feec3b575`, `45883ce0211e`, `d82e3a08283c`) are a separate
  landing intake, as on 2026-11-20 (answer 7 of that round); its questions are asked there.
