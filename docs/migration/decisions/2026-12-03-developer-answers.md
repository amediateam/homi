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

## Answers

| # | Question | Answer | Recorded as | Note |
| - | -------- | ------ | ----------- | ---- |
| 1 | `index-D95lzbQ1.js` reports the no-access screen to the new legacy method `POST /api/noaccess`: the screen shown and each button pressed (to the bot / back / the post / support), with the refusal reason and the launch source. How does HOMI record it? | «Событие в /events (Рекомендуется)» | DEC-118 | A new event `no_access` `{action, reason, source}` in the catalogue of `POST /events` (WP-47), which already lets a refused user through (`access:lenient`); no new method in the contract |
| 2 | `index-B8IA72mi.js` checks the rent in the owner form: «похоже, это сумы», «похоже, это цена продажи», «опечатка»; such a price counts as not filled in and keeps the listing from publishing. Legacy checks on the client only; its server takes any price. What does HOMI do? | «Клиент + сервер (Рекомендуется)» | DEC-119 | The client as legacy (WP-90); the server's publish (WP-84) refuses with `missing: price` on the same thresholds, so a stored price is always plausible |
| 3 | The built Mini App code must catch up with the four releases in a new package, WP-90 (about 700 – 900 lines with tests). Where does it go in the queue? | «Сразу после переноса (Рекомендуется)» | DEC-120 | As WP-34 … WP-39: the intake, then WP-90, then WP-84 and the rest of the queue. The client's price thresholds come before the server's of WP-84 |

## What was not asked

- `index-B8IA72mi.js` answers `409 {"detail": "duplicate"}` when a radar with the same filters exists, and keeps a
  plain `409` for the limit. HOMI's contract already separates the two: `POST /radars` answers `kind: existing` or
  `reactivated`, `PUT` and relax answer `409 radar_duplicate`, the limit is `409 radar_limit`, and the pair
  (`user_id`, `filters_hash`) is unique (WP-45). No question, no contract change.
- `index-K96obfF-.js` (re-tap refresh, the new pull-to-refresh) and the rest of `index-BWBs2Kjq.js` (the reload after
  a stale chunk, the PostHog filter) are taken as legacy has them, as DEC-93 ported the motion of `index-YX9bFVws.js`.
  HOMI is a Next.js app: the reload rests on Next's `deploymentId` and a guard of its own (WP-90).
- The three landing releases after the landing pin (`1f7feec3b575`, `45883ce0211e`, `d82e3a08283c`) are a separate
  landing intake, as on 2026-11-20 (answer 7 of that round); its questions are asked there.
