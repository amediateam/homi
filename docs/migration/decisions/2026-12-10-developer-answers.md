# Developer's answers of 2026-12-10

Conventions: [`../README.md`](../README.md). This is the record of the question asked on 2026-12-10 for the intake of
legacy release `index-BUU2_cHg.js`, the release after the pin `index-BWBs2Kjq.js`
([`../wave-1/baseline.md`](../wave-1/baseline.md)). The release adds the step «Уточним радар» before a radar of 15 or
more listings a day (`03` BR-APP-129 … BR-APP-131). The intake left six open points in the specification of the
catch-up package [`../wave-1/WP-65-catch-up-noisy-radar.md`](../wave-1/WP-65-catch-up-noisy-radar.md), each with options
and a recommended one. They were put to the developer in one question that listed the six recommendations, and the
developer accepted all six. The answer is quoted in Russian as the option chosen. They are **decisions of the
developer**, registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-129 … DEC-134.

## The question and the answer

Question (asked in Russian): accept the six recommendations of WP-65's open points — 1 WP-65 right after the intake, as
WP-90 was placed; 2 the threshold of 15 listings a day as a constant of the Mini App; 3 Telegram's Back on a sheet
opened directly on the step closes the whole sheet, as legacy; 4 `narrow_step_skipped` is sent on the tap, before the
create, as legacy; 5 the follow nudge decides with the flow it read when it was shown; 6 the noisy check comes first,
then the check for an existing radar, as legacy — or answer them one by one?

Answer: «Принять все (Рекомендуется)».

## Answers

| # | Open point of WP-65 | Answer | Recorded as | Consequence |
| - | ------------------- | ------ | ----------- | ----------- |
| 1 | Where WP-65 goes in the queue: right after the intake (as WP-90, DEC-120), after WP-55, or only before WP-57 | Right after the intake | DEC-129 | WP-65 is the next package after the intake row of `index-BUU2_cHg`, before WP-55; WP-57 then switches radars on with the Mini App at the pin |
| 2 | Where the noisy threshold lives: a constant of the Mini App, a limit served by `GET /reference`, or a `noisy` flag of `GET /listings/flow` | A constant of the Mini App | DEC-130 | `NOISY_RADAR_PER_DAY = 15` in the Mini App: noisy is `days > 0` and `week / days ≥ 15`; no contract change. Legacy's own question about the server (`02` Q-API-093) stays legacy's |
| 3 | Telegram's Back on a sheet opened directly on the step (`03` LB-APP-092): close the whole sheet as legacy, or return to the full sheet | As legacy | DEC-131 | Back closes the whole sheet and returns to where the user tapped; the header arrow still opens the full sheet; on a step opened by a tap Back returns to the full sheet |
| 4 | When `narrow_step_skipped` is sent (`03` LB-APP-093): on the tap before the create as legacy, or only after a create that succeeded | As legacy | DEC-132 | Sent on the tap of «Включить как есть» with the filters untouched, before `POST /radars`, also when the create then fails or finds the radar on; a create after a chip or rooms sends no event of its own |
| 5 | Which flow the follow nudge uses: the one it read when shown, or a new read on «Включить» | The flow read when shown | DEC-133 | No new request on the nudge's «Включить»; the feed's radar card and the return banner still read the flow before the create |
| 6 | The step before the check for an existing radar (`03` LB-APP-094): the flow first as legacy, or the existing radar first | As legacy | DEC-134 | The flow is checked first, so the step can be offered for a search whose radar is already on; «Включить как есть» then gives HOMI's «уже включён» answer (`kind: existing`) |

## What was not asked

- The two journal events go into the action log's catalogue (`config/analytics.php`) with WP-65: they are the
  release's own events, and a name outside the catalogue would store nothing (WP-47).
- The small UX of the step (the wide button with «≈N в день», the count above it, the chips without the price fields)
  is taken as legacy has it, as DEC-93 ported the motion of `index-YX9bFVws.js`.
- While radars are off (DEC-51) nothing of the step shows and no flow read or event is sent; WP-57's switch-on runs its
  pass inside Telegram.
